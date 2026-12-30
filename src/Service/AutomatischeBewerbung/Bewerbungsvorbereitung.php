<?php

declare(strict_types=1);

namespace App\Service\AutomatischeBewerbung;

use App\Entity\Anschreiben;
use App\Entity\AutomatischeBewerbung;
use App\Entity\AutomatischeBewerbungZustand;
use App\Entity\Bewerbungsstand;
use App\Entity\DokumentArt;
use App\Entity\Kandidatenprofil;
use App\Entity\KiFunktion;
use App\Entity\LlmZweck;
use App\Entity\Sichtung;
use App\Entity\Versandmodus;
use App\Entity\VerschickteMail;
use App\Entity\Wartegrund;
use App\Message\AutomatischeBewerbungVorbereiten;
use App\Repository\AnschreibenRepository;
use App\Repository\AutomatischeBewerbungRepository;
use App\Repository\KandidatenprofilRepository;
use App\Service\Anschreiben\Anschreibenverwaltung;
use App\Service\Ansprechpartner\Ansprechpartnerverwaltung;
use App\Service\Llm\ApiKeyNichtEntschluesselbar;
use App\Service\Llm\ApiKeyVerschluesselung;
use App\Service\Llm\GuthabenAufgebraucht;
use App\Service\Llm\Llm;
use App\Service\Llm\LlmAnfrage;
use App\Service\Llm\LlmAntwort;
use App\Service\Llm\LlmFehler;
use App\Service\Llm\LlmFehlergrund;
use App\Service\Llm\Prompt;
use App\Service\Llm\Prompts;
use App\Service\Llm\ServerSchluesselFehlt;
use App\Service\Llm\TageslimitErreicht;
use App\Service\Mappe\FestgehaltenesDokument;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Bereitet auf Knopfdruck eine automatische Bewerbung vor (Konzept § 4.12, Ablauf 3 und 4, #302): Die KI schreibt den
 * Mailtext ins Anschreiben des Treffers (`prompts/bewerbung-mail.md`, Zweck `bewerbung_schreiben`), eine zweite KI prüft
 * ihn gegen Lebenslauf, Angaben und Anzeige (`prompts/bewerbung-pruefen.md`, Zweck `bewerbung_pruefen`). Findet sie
 * Mängel, schreibt die KI genau einmal neu, mit den Mängeln, und die zweite KI prüft erneut. Danach ist die Bewerbung
 * bereit oder wartet, mit den Gründen und den Mängeln im Klartext.
 *
 * - **Eigenes Anschreiben:** Hat der Treffer schon einen Text, den nicht diese Vorbereitung geschrieben hat
 *   (Prüfsumme weicht ab), wird er nicht überschrieben, sondern nur geprüft; die Bewerbung wartet dann mit dem Grund
 *   „eigenes Anschreiben vorhanden“ und gegebenenfalls den Mängeln (Konzept § 4.12, „Vorhandenes Anschreiben“).
 *   Ausnahme (#303): Hat der Jobsuchende einen Text der Vorbereitung im Probelauf bearbeitet und besteht er die
 *   Prüfung, gilt er als geprüft, und die Bewerbung ist versandfertig (imProbelaufBearbeitet()); überschrieben wird er
 *   auch danach nie, ein weiteres „Erneut vorbereiten“ prüft ihn nur (AutomatischeBewerbung::istMailtextUebernommen()).
 * - **Gehaltswunsch und Startdatum** gehen immer an die schreibende KI; sie entscheidet, ob die Anzeige danach fragt,
 *   nimmt sie nur dann in die Mail und meldet es (VerlangteAngaben, Korrektur zu #302). Die Meldung steht an der
 *   Bewerbung; nur bei gemeldeter Nachfrage gehen die Angaben an die Prüfung, und fehlt dann eine, wartet die
 *   Bewerbung mit diesem Grund.
 * - **Ansprechpartner** des Treffers gehen mit Name und Rolle als eigenes Feld an die schreibende KI, nicht an die
 *   Prüfung (Korrektur zu #302).
 * - **Modell, Weg und Tageslimit:** LLM_MODELL_ANSCHREIBEN, nur über den eigenen API-Key (nie über die KI-Freigabe), im
 *   Tageslimit für Anschreiben. Ist es erreicht, hält die Vorbereitung an und geht am nächsten Tag dort weiter
 *   (AutomatischeBewerbungenFortsetzen); der Verbrauch steht je Zweck getrennt in den Einstellungen.
 * - **Fehler** (KI nicht erreichbar, Antwort unbrauchbar …): Die Vorbereitung scheitert mit Hinweis; erneut angestoßen,
 *   geht sie dort weiter, wo sie aufgehört hat. Nichts wird von selbst wiederholt.
 *
 * Verschickt wird hier nichts, das macht AutomatischeBewerbungVersand (#303); eine verschickte Bewerbung oder eine, bei der
 * unklar ist, ob sie ankam, lässt sich nicht erneut vorbereiten (nie doppelt). Ins Log kommen nur IDs und Gründe, nie Texte, Angaben oder Mängel.
 */
final readonly class Bewerbungsvorbereitung
{
    public const string PROMPT_SCHREIBEN = 'bewerbung-mail';
    public const string PROMPT_PRUEFEN = 'bewerbung-pruefen';

    /** Obergrenze für eine Antwort */
    public const int MAX_TOKENS = 4096;

    /** Längster Mailtext, der als brauchbar gilt (wie beim Anschreiben) */
    public const int MAX_ZEICHEN = 20000;

    /** So viele Mängel werden höchstens festgehalten, je höchstens MANGEL_HOECHSTLAENGE Zeichen */
    public const int HOECHSTENS_MAENGEL = 20;
    public const int MANGEL_HOECHSTLAENGE = 1000;

    public const array SCHEMA_SCHREIBEN = [
        'type' => 'object',
        'properties' => [
            'anschreiben' => ['type' => 'string'],
            'referenznummer' => ['type' => 'string'],
            'fragt_gehaltswunsch' => ['type' => 'boolean'],
            'fragt_startdatum' => ['type' => 'boolean'],
        ],
        'required' => ['anschreiben', 'referenznummer', 'fragt_gehaltswunsch', 'fragt_startdatum'],
        'additionalProperties' => false,
    ];

    /** Arten von Mängeln, wie sie die zweite KI nennt, mit ihrer Bezeichnung */
    public const array MANGELARTEN = [
        'nicht_belegt' => 'Nicht belegt',
        'falsche_firma' => 'Falsche Firma',
        'falsche_stelle' => 'Falsche Stelle',
        'falsche_anrede' => 'Falsche Anrede',
        'verlangtes_fehlt' => 'Verlangtes fehlt',
        'sonstiges' => 'Sonstiges',
    ];

    public const string OHNE_EIGENEN_KEY = 'Automatische Bewerbungen schreibt die KI nur über deinen eigenen API-Key. Hinterlege in den Einstellungen einen gültigen.';
    public const string LAEUFT = 'Die Bewerbung wird gerade vorbereitet.';
    public const string VERSCHICKT = 'Die Bewerbung ist verschickt oder es ist unklar, ob sie ankam; der Jobfinder bereitet sie nicht noch einmal vor, damit nichts doppelt rausgeht.';
    public const string ANSCHREIBEN_LAEUFT = 'Die KI schreibt gerade am Anschreiben (Entwurf oder Überarbeitung). Warte, bis es fertig ist.';
    public const string UNBRAUCHBAR = 'Die Antwort von Anthropic war unbrauchbar. Stoß die Vorbereitung noch einmal an.';

    public function __construct(
        private Llm $llm,
        private Prompts $prompts,
        private KandidatenprofilRepository $kandidatenprofile,
        private AnschreibenRepository $anschreiben,
        private AutomatischeBewerbungRepository $bewerbungen,
        private Bewerbungseingabe $eingabe,
        private Bewerbungsangaben $angaben,
        private Ansprechpartnerverwaltung $ansprechpartner,
        private ApiKeyVerschluesselung $verschluesselung,
        private EntityManagerInterface $entityManager,
        private MessageBusInterface $bus,
        private ClockInterface $uhr,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Warum sich gerade keine Vorbereitung anstoßen lässt; null, wenn es geht. Ob das Konto freigegeben ist, prüft der
     * Controller vorher (sonst 404).
     */
    public function sperrgrund(Sichtung $sichtung): ?string
    {
        $jobsuchender = $sichtung->getJobsuchender();
        $jetzt = $this->uhr->now();
        $bewerbung = $this->bewerbungen->vonSichtung($sichtung);
        if (true === $bewerbung?->istVersandAbgeschlossenOderUnklar()) {
            return self::VERSCHICKT;
        }
        if ($jobsuchender->istInLoeschfrist()) {
            return Anschreibenverwaltung::KONTO_IN_LOESCHFRIST;
        }
        if ($jobsuchender->istWartend()) {
            return Anschreibenverwaltung::KONTO_WARTET;
        }
        if (!$this->verschluesselung->istEingerichtet()) {
            return Anschreibenverwaltung::OHNE_SERVER_SCHLUESSEL;
        }
        $profil = $this->kandidatenprofile->vonJobsuchendem($jobsuchender);
        if (null === $profil || '' === trim($profil->getLebenslauf())) {
            return Anschreibenverwaltung::OHNE_KANDIDATENPROFIL;
        }
        if (!$this->llm->zustand($jobsuchender, KiFunktion::Anschreiben)->eigenerKey->istBereit()) {
            return self::OHNE_EIGENEN_KEY;
        }
        if (true === $bewerbung?->laeuft($jetzt)) {
            return self::LAEUFT;
        }
        if (true === $this->anschreiben->vonSichtung($sichtung)?->entwurfLaeuft($jetzt)) {
            return self::ANSCHREIBEN_LAEUFT;
        }
        if ($this->llm->restAnschreibenHeute($jobsuchender) <= 0) {
            return \sprintf('Das Tageslimit für Anschreiben (%d pro Tag) ist heute erreicht.', $this->llm->tageslimitAnschreiben($jobsuchender));
        }

        return null;
    }

    public function ansicht(Sichtung $sichtung): AutomatischeBewerbungAnsicht
    {
        $bewerbung = $this->bewerbungen->vonSichtung($sichtung);
        $geaendert = false;
        $vorbereitetAm = $bewerbung?->getVorbereitetAm();
        if (null !== $bewerbung && null !== $vorbereitetAm && \in_array($bewerbung->getZustand(), [AutomatischeBewerbungZustand::Bereit, AutomatischeBewerbungZustand::Wartet, AutomatischeBewerbungZustand::ProbelaufVerschickt], true)) {
            $anschreibenGeaendertAm = $this->anschreiben->vonSichtung($sichtung)?->getGeaendertAm();
            $geaendert = null !== $anschreibenGeaendertAm && $anschreibenGeaendertAm->format('Y-m-d H:i:s') > $vorbereitetAm->format('Y-m-d H:i:s');
        }

        return new AutomatischeBewerbungAnsicht(
            $bewerbung,
            true === $bewerbung?->laeuft($this->uhr->now()),
            null === $bewerbung ? [] : $this->maengel($bewerbung),
            $this->sperrgrund($sichtung),
            $geaendert,
            null === $bewerbung ? [] : $this->verschickteMails($bewerbung),
            null !== $bewerbung
                && \in_array($bewerbung->getZustand(), [AutomatischeBewerbungZustand::Bereit, AutomatischeBewerbungZustand::Wartet, AutomatischeBewerbungZustand::ProbelaufVerschickt], true)
                && \in_array($sichtung->getBewerbungsstand(), [Bewerbungsstand::Neu, Bewerbungsstand::Interessant], true),
        );
    }

    /**
     * Jede verschickte Mail, neueste zuerst, entschlüsselt zur Anzeige.
     *
     * @return list<VerschickteBewerbung>
     */
    private function verschickteMails(AutomatischeBewerbung $bewerbung): array
    {
        return array_reverse(array_map(fn (VerschickteMail $mail): VerschickteBewerbung => new VerschickteBewerbung(
            $mail->istProbelauf(),
            $mail->getVerschicktAm(),
            $this->entschluesseltOderNull($mail->getEmpfaenger()),
            $mail->istFreemail(),
            $this->entschluesseltOderNull($mail->getText()),
            array_map(fn (array $eintrag): FestgehaltenesDokument => new FestgehaltenesDokument(
                DokumentArt::tryFrom($eintrag['art']) ?? DokumentArt::Sonstiges,
                $this->entschluesseltOderNull($eintrag['name']),
                $eintrag['pruefsumme'],
                null === $eintrag['dokument_id'],
            ), $mail->getDokumente()),
        ), $bewerbung->getVerschickteMails()));
    }

    private function entschluesseltOderNull(?string $verschluesselt): ?string
    {
        if (null === $verschluesselt) {
            return null;
        }
        try {
            return $this->verschluesselung->entschluesseln($verschluesselt);
        } catch (ApiKeyNichtEntschluesselbar) {
            return null;
        }
    }

    /**
     * Stößt die Vorbereitung an und schickt sie an den Worker. Eine gescheiterte oder vom Tageslimit angehaltene geht
     * dort weiter, wo sie aufgehört hat; eine fertige (bereit oder wartet) beginnt von vorn. Ein Text, den eine frühere
     * Vorbereitung geschrieben hat und der seitdem unverändert ist, wird dabei neu geschrieben; einen geänderten prüft
     * sie nur.
     */
    public function anstossen(Sichtung $sichtung): AutomatischeBewerbung
    {
        $jetzt = $this->uhr->now();
        $bewerbung = $this->bewerbungen->vonSichtung($sichtung);
        if (null === $bewerbung) {
            $bewerbung = new AutomatischeBewerbung($sichtung, $jetzt);
            $this->entityManager->persist($bewerbung);
        } elseif (AutomatischeBewerbungZustand::Gescheitert === $bewerbung->getZustand()
            || (AutomatischeBewerbungZustand::WirdVorbereitet === $bewerbung->getZustand() && !$bewerbung->laeuft($jetzt))) {
            $bewerbung->fortsetzen($jetzt);
        } else {
            $bewerbung->neuAnstossen($jetzt);
        }
        $this->entityManager->flush();
        $this->schicken($bewerbung);

        return $bewerbung;
    }

    public function schicken(AutomatischeBewerbung $bewerbung): void
    {
        $this->bus->dispatch(new AutomatischeBewerbungVorbereiten((int) $bewerbung->getSichtung()->getId(), $bewerbung->getAngestossenAm()));
    }

    /**
     * Führt die Schritte aus, bis die Bewerbung bereit ist, wartet, scheitert oder das Tageslimit erreicht ist.
     */
    public function weiter(AutomatischeBewerbung $bewerbung): void
    {
        $sichtung = $bewerbung->getSichtung();
        $jobsuchender = $sichtung->getJobsuchender();
        if (!$jobsuchender->istAutomatischBewerbenFreigegeben()) {
            $this->scheitern($bewerbung, 'Das automatische Bewerben ist für dein Konto nicht freigegeben.');

            return;
        }
        $profil = $this->kandidatenprofile->vonJobsuchendem($jobsuchender);
        if (null === $profil || '' === trim($profil->getLebenslauf())) {
            $this->scheitern($bewerbung, Anschreibenverwaltung::OHNE_KANDIDATENPROFIL);

            return;
        }
        if (!$this->verschluesselung->istEingerichtet()) {
            $this->scheitern($bewerbung, Anschreibenverwaltung::OHNE_SERVER_SCHLUESSEL);

            return;
        }
        $anzeigentext = $sichtung->getStelle()->fuer($jobsuchender)->getBeschreibung();
        $angaben = $this->angaben->von($jobsuchender);

        // Höchstens zweimal schreiben und zweimal prüfen; die Schranke schützt nur vor einer Endlosschleife
        for ($schritt = 0; $schritt < 2 * AutomatischeBewerbung::HOECHSTENS_SCHREIBVERSUCHE + 1; ++$schritt) {
            $anschreiben = $this->anschreiben->vonSichtung($sichtung);
            try {
                $mailtext = null === $anschreiben?->getText() ? '' : $this->verschluesselung->entschluesseln($anschreiben->getText());
            } catch (ApiKeyNichtEntschluesselbar) {
                $this->scheitern($bewerbung, 'Das gespeicherte Anschreiben lässt sich nicht entschlüsseln. Lösche den Text oder schreib ihn neu und stoß die Vorbereitung erneut an.');

                return;
            }
            $mailtext = Anschreibenverwaltung::normalisiert($mailtext);
            $eigenes = '' !== $mailtext && !self::vonDerVorbereitungGeschrieben($bewerbung, $mailtext);

            if (AutomatischeBewerbung::SCHRITT_SCHREIBEN === $bewerbung->getNaechsterSchritt()) {
                if ($eigenes) {
                    $bewerbung->ohneSchreibenPruefen(Betreff::aus($sichtung->getStelle()->fuer($jobsuchender)->getTitel(), null, $anzeigentext), $this->uhr->now());
                    $this->entityManager->flush();
                    continue;
                }
                if (!$this->schreiben($bewerbung, $anschreiben, $profil, $angaben, $mailtext, $anzeigentext)) {
                    return;
                }
                continue;
            }

            if ('' === $mailtext) {
                $this->scheitern($bewerbung, 'Das Anschreiben ist inzwischen leer. Stoß die Vorbereitung erneut an.');

                return;
            }
            $maengel = $this->pruefen($bewerbung, $profil, $angaben, $mailtext);
            if (null === $maengel) {
                return;
            }
            if ([] !== $maengel && !$eigenes && $bewerbung->getSchreibversuche() < AutomatischeBewerbung::HOECHSTENS_SCHREIBVERSUCHE) {
                $bewerbung->neuSchreiben($this->maengelVerschluesseln($maengel), $this->uhr->now());
                $this->entityManager->flush();
                continue;
            }
            $this->abschliessen($bewerbung, $eigenes, $mailtext, $maengel, $angaben);

            return;
        }
        $this->scheitern($bewerbung, 'Die Vorbereitung ist nicht zu Ende gekommen. Stoß sie erneut an.');
    }

    /**
     * Mängel aus der Prüfung entschlüsselt, für die Detailansicht; null, wenn sie sich nicht entschlüsseln lassen.
     *
     * @return list<string>|null
     */
    public function maengel(AutomatischeBewerbung $bewerbung): ?array
    {
        $verschluesselt = $bewerbung->getMaengel();
        if (null === $verschluesselt) {
            return [];
        }
        try {
            $liste = json_decode($this->verschluesselung->entschluesseln($verschluesselt), true);
        } catch (ApiKeyNichtEntschluesselbar) {
            return null;
        }

        return \is_array($liste) ? array_values(array_filter($liste, \is_string(...))) : null;
    }

    /**
     * Was die schreibende KI für diesen Anstoß gemeldet hat; null, wenn noch nichts gemeldet ist (noch nicht geschrieben
     * oder eigenes Anschreiben, das nur geprüft wird).
     */
    public static function verlangt(AutomatischeBewerbung $bewerbung): ?VerlangteAngaben
    {
        $gehalt = $bewerbung->getAnzeigeFragtGehaltswunsch();
        $start = $bewerbung->getAnzeigeFragtStartdatum();

        return null === $gehalt || null === $start ? null : new VerlangteAngaben($gehalt, $start);
    }

    public static function pruefsumme(string $text): string
    {
        return hash('sha256', Anschreibenverwaltung::normalisiert($text));
    }

    /**
     * @return bool ob geschrieben wurde; false, wenn die Vorbereitung angehalten hat oder gescheitert ist
     */
    private function schreiben(AutomatischeBewerbung $bewerbung, ?Anschreiben $anschreiben, Kandidatenprofil $profil, Bewerbungsangabenstand $angaben, string $bisherigerText, ?string $anzeigentext): bool
    {
        $sichtung = $bewerbung->getSichtung();
        $maengel = $bewerbung->getSchreibversuche() > 0 ? ($this->maengel($bewerbung) ?? []) : [];
        $prompt = $this->prompts->laden(self::PROMPT_SCHREIBEN);
        $antwort = $this->anfragen($bewerbung, $prompt, LlmZweck::BewerbungSchreiben, self::SCHEMA_SCHREIBEN, $this->eingabe->zumSchreiben(
            $profil,
            $sichtung->getStelle(),
            $angaben,
            $this->ansprechpartner->liste($sichtung),
            $maengel,
            [] === $maengel ? null : $bisherigerText,
        ));
        if (null === $antwort) {
            return false;
        }

        $text = $antwort->daten['anschreiben'] ?? null;
        $text = \is_string($text) ? Anschreibenverwaltung::normalisiert($text) : '';
        if ('' === $text || mb_strlen($text) > self::MAX_ZEICHEN) {
            $this->unbrauchbar($bewerbung, $prompt, '' === $text ? 'kein Text' : 'zu lang');

            return false;
        }
        $verlangt = VerlangteAngaben::ausAntwort($antwort->daten);
        if (null === $verlangt) {
            $this->unbrauchbar($bewerbung, $prompt, 'ohne Meldung zu Gehaltswunsch und Startdatum');

            return false;
        }
        $referenz = $antwort->daten['referenznummer'] ?? null;
        $betreff = Betreff::aus($sichtung->getStelle()->fuer($sichtung->getJobsuchender())->getTitel(), \is_string($referenz) ? $referenz : null, $anzeigentext);

        try {
            $verschluesselt = $this->verschluesselung->verschluesseln($text);
        } catch (ServerSchluesselFehlt) {
            $this->scheitern($bewerbung, Anschreibenverwaltung::OHNE_SERVER_SCHLUESSEL);

            return false;
        }
        $jetzt = $this->uhr->now();
        if (null === $anschreiben) {
            $anschreiben = new Anschreiben($sichtung, $jetzt);
            $this->entityManager->persist($anschreiben);
        }
        $anschreiben->entwurfUebernehmen($verschluesselt, $antwort->verbrauch->modell, $prompt->version, $jetzt);
        $bewerbung->geschrieben(self::pruefsumme($text), $betreff, $verlangt->gehaltswunsch, $verlangt->startdatum, $jetzt);
        $this->entityManager->flush();

        return true;
    }

    /**
     * @return list<string>|null die Mängel (leer = bestanden); null, wenn die Vorbereitung angehalten hat oder gescheitert ist
     */
    private function pruefen(AutomatischeBewerbung $bewerbung, Kandidatenprofil $profil, Bewerbungsangabenstand $angaben, string $mailtext): ?array
    {
        $prompt = $this->prompts->laden(self::PROMPT_PRUEFEN);
        $antwort = $this->anfragen($bewerbung, $prompt, LlmZweck::BewerbungPruefen, self::schemaPruefen(), $this->eingabe->zumPruefen(
            $profil,
            $bewerbung->getSichtung()->getStelle(),
            self::verlangt($bewerbung),
            $angaben,
            $mailtext,
        ));
        if (null === $antwort) {
            return null;
        }
        $maengel = self::maengelAusAntwort($antwort->daten);
        if (null === $maengel) {
            $this->unbrauchbar($bewerbung, $prompt, 'Prüfergebnis ohne gültige Mängel');

            return null;
        }

        return $maengel;
    }

    /**
     * Die Mängel aus der Antwort der zweiten KI als Klartext („Art: Beschreibung“); null, wenn die Antwort nicht zum
     * Schema passt oder „nicht bestanden“ ohne einen Mangel meldet. Meldet sie „bestanden“ und trotzdem Mängel, zählen
     * die Mängel.
     *
     * @param array<string, mixed> $daten
     *
     * @return list<string>|null
     */
    public static function maengelAusAntwort(array $daten): ?array
    {
        $bestanden = $daten['bestanden'] ?? null;
        $eintraege = $daten['maengel'] ?? null;
        if (!\is_bool($bestanden) || !\is_array($eintraege)) {
            return null;
        }
        $maengel = [];
        foreach ($eintraege as $eintrag) {
            $art = \is_array($eintrag) ? ($eintrag['art'] ?? null) : null;
            $beschreibung = \is_array($eintrag) ? ($eintrag['beschreibung'] ?? null) : null;
            if (!\is_string($art) || !isset(self::MANGELARTEN[$art]) || !\is_string($beschreibung) || '' === trim($beschreibung)) {
                return null;
            }
            $maengel[] = self::MANGELARTEN[$art].': '.mb_substr(trim((string) preg_replace('/\s+/u', ' ', $beschreibung)), 0, self::MANGEL_HOECHSTLAENGE);
        }
        if (!$bestanden && [] === $maengel) {
            return null;
        }

        return \array_slice($maengel, 0, self::HOECHSTENS_MAENGEL);
    }

    /**
     * @return array<string, mixed>
     */
    public static function schemaPruefen(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'bestanden' => ['type' => 'boolean'],
                'maengel' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'art' => ['type' => 'string', 'enum' => array_keys(self::MANGELARTEN)],
                            'beschreibung' => ['type' => 'string'],
                        ],
                        'required' => ['art', 'beschreibung'],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            'required' => ['bestanden', 'maengel'],
            'additionalProperties' => false,
        ];
    }

    /**
     * @param array<string, mixed> $schema
     */
    private function anfragen(AutomatischeBewerbung $bewerbung, Prompt $prompt, LlmZweck $zweck, array $schema, string $eingabe): ?LlmAntwort
    {
        $jobsuchender = $bewerbung->getSichtung()->getJobsuchender();
        try {
            return $this->llm->anfragen(new LlmAnfrage($prompt->text, $eingabe, $schema, $zweck, $jobsuchender, self::MAX_TOKENS, $this->llm->modellAnschreiben()));
        } catch (TageslimitErreicht $e) {
            $bewerbung->tageslimitErreicht(\sprintf('Das Tageslimit für Anschreiben (%d pro Tag) ist heute erreicht; die Vorbereitung geht morgen von selbst weiter.', $e->tageslimit), $this->uhr->now());
            $this->entityManager->flush();
            $this->logger->info('Automatische Bewerbung für Sichtung {sichtung} angehalten: Tageslimit erreicht.', ['sichtung' => $bewerbung->getSichtung()->getId()]);
        } catch (GuthabenAufgebraucht) {
            $this->scheitern($bewerbung, 'Anthropic meldet, dass das Guthaben deines Kontos aufgebraucht ist. Lade Guthaben in der Claude Console auf und stoß die Vorbereitung danach erneut an.');
        } catch (LlmFehler $fehler) {
            // Llm hat den Fehler schon geloggt
            $this->scheitern($bewerbung, match ($fehler->grund) {
                LlmFehlergrund::NichtEingerichtet => $fehler->getMessage(),
                LlmFehlergrund::Zugang => 'Anthropic hat deinen API-Key abgewiesen. Hinterlege in den Einstellungen einen neuen und stoß die Vorbereitung erneut an.',
                LlmFehlergrund::Netz, LlmFehlergrund::Ratenlimit, LlmFehlergrund::Serverfehler => 'Anthropic war gerade nicht erreichbar oder überlastet. Stoß die Vorbereitung später erneut an.',
                default => 'Anthropic hat keine brauchbare Antwort geliefert ('.$fehler->grund->bezeichnung().'). Stoß die Vorbereitung erneut an.',
            });
        }

        return null;
    }

    /**
     * @param list<string> $maengel
     */
    private function abschliessen(AutomatischeBewerbung $bewerbung, bool $eigenes, string $mailtext, array $maengel, Bewerbungsangabenstand $angaben): void
    {
        $verlangt = self::verlangt($bewerbung);
        if ($eigenes && [] === $maengel && self::imProbelaufBearbeitet($bewerbung)) {
            // Besteht ein im Probelauf bearbeiteter Text die Prüfung, ist er der geprüfte Mailtext (§ 4.12, #303); er
            // bleibt trotzdem sein Text und wird beim nächsten „Erneut vorbereiten“ nur wieder geprüft
            $bewerbung->geprueftenTextUebernehmen(self::pruefsumme($mailtext));
            $eigenes = false;
        }
        $gruende = [];
        if ($eigenes) {
            $gruende[] = Wartegrund::EigenesAnschreiben;
        }
        if ([] !== $maengel) {
            $gruende[] = Wartegrund::PruefungNichtBestanden;
        }
        if (true === $verlangt?->gehaltswunsch && null === $angaben->gehaltswunsch) {
            $gruende[] = Wartegrund::GehaltswunschFehlt;
        }
        if (true === $verlangt?->startdatum && null === $angaben->startdatum) {
            $gruende[] = Wartegrund::StartdatumFehlt;
        }
        $bewerbung->abschliessen($gruende, [] === $maengel ? null : $this->maengelVerschluesseln($maengel), $this->uhr->now());
        $this->entityManager->flush();
        $this->logger->info('Automatische Bewerbung für Sichtung {sichtung} vorbereitet: {zustand}.', [
            'sichtung' => $bewerbung->getSichtung()->getId(),
            'zustand' => $bewerbung->getZustand()->value,
            'gruende' => array_map(static fn (Wartegrund $grund): string => $grund->value, $gruende),
        ]);
    }

    /**
     * Ob der Text im Anschreiben der ist, den diese Vorbereitung zuletzt geschrieben hat (erkannt an der Prüfsumme,
     * auch wenn er seitdem unverändert gespeichert wurde). Nur dann darf die KI ihn neu schreiben; jeder andere Text ist
     * ein eigenes Anschreiben und wird nur geprüft. Ein im Probelauf bearbeiteter Text, der die Prüfung bestanden hat,
     * trägt danach zwar die Prüfsumme (geprueftenTextUebernehmen), bleibt aber der Text des Jobsuchenden.
     */
    private static function vonDerVorbereitungGeschrieben(AutomatischeBewerbung $bewerbung, string $mailtext): bool
    {
        return self::pruefsumme($mailtext) === $bewerbung->getMailtextPruefsumme() && !$bewerbung->istMailtextUebernommen();
    }

    /**
     * Ob ein eigenes Anschreiben ein im Probelauf bearbeiteter Text der Vorbereitung ist: Die Vorbereitung hat schon
     * einmal einen Text geschrieben (sonst war es ein Anschreiben von vorher, das nie automatisch rausgeht), und die
     * Bewerbung ging im Probelauf an die eigene Adresse oder der Versand steht auf „Probelauf“.
     */
    private static function imProbelaufBearbeitet(AutomatischeBewerbung $bewerbung): bool
    {
        return null !== $bewerbung->getMailtextPruefsumme()
            && ($bewerbung->hatteProbelaufMail() || Versandmodus::Probelauf === $bewerbung->getSichtung()->getJobsuchender()->getVersand());
    }

    /**
     * @param list<string> $maengel
     */
    private function maengelVerschluesseln(array $maengel): string
    {
        return $this->verschluesselung->verschluesseln(json_encode($maengel, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE));
    }

    private function unbrauchbar(AutomatischeBewerbung $bewerbung, Prompt $prompt, string $fehler): void
    {
        // Ohne die Antwort selbst: Sie kann Angaben aus dem Lebenslauf wiedergeben
        $this->logger->warning('Automatische Bewerbung ({prompt}) für Sichtung {sichtung} unbrauchbar: {fehler}', [
            'prompt' => $prompt->name,
            'prompt_version' => $prompt->version,
            'sichtung' => $bewerbung->getSichtung()->getId(),
            'fehler' => $fehler,
        ]);
        $this->scheitern($bewerbung, self::UNBRAUCHBAR);
    }

    private function scheitern(AutomatischeBewerbung $bewerbung, string $hinweis): void
    {
        $bewerbung->scheitern($hinweis, $this->uhr->now());
        $this->entityManager->flush();
        $this->logger->info('Automatische Bewerbung für Sichtung {sichtung} gescheitert: {hinweis}', ['sichtung' => $bewerbung->getSichtung()->getId(), 'hinweis' => $hinweis]);
    }
}
