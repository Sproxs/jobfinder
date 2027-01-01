<?php

declare(strict_types=1);

namespace App\Service\AutomatischeBewerbung;

use App\Entity\Anschreiben;
use App\Entity\AutomatischeBewerbung;
use App\Entity\AutomatischeBewerbungZustand;
use App\Entity\Bewerbungsstand;
use App\Entity\DokumentArt;
use App\Entity\Jobsuchender;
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
use App\Service\ClaudeAbo\AboAufgabeAnstossen;
use App\Service\ClaudeAbo\AboErgebnis;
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
 *   Bewerbung mit diesem Grund. Bei einem Text, den die KI nicht geschrieben hat (eigenes oder im Probelauf
 *   bearbeitetes Anschreiben), bekommt die Prüfung beide Angaben mit dem Marker „selbst beurteilen“, entscheidet selbst,
 *   ob die Anzeige fragt, und meldet es; diese Meldung gilt dann (Entscheidung des PO vom 30.12.2026, Option A).
 * - **Ansprechpartner** des Treffers gehen mit Name und Rolle als eigenes Feld an die schreibende KI, nicht an die
 *   Prüfung (Korrektur zu #302).
 * - **Modell, Weg und Tageslimit:** LLM_MODELL_ANSCHREIBEN, nur über den eigenen API-Key (nie über die KI-Freigabe), im
 *   Tageslimit für Anschreiben. Ist es erreicht, hält die Vorbereitung an und geht am nächsten Tag dort weiter
 *   (AutomatischeBewerbungenFortsetzen); der Verbrauch steht je Zweck getrennt in den Einstellungen.
 * - **Fehler** (KI nicht erreichbar, Antwort unbrauchbar …): Die Vorbereitung scheitert mit Hinweis; erneut angestoßen,
 *   geht sie dort weiter, wo sie aufgehört hat. Nichts wird von selbst wiederholt.
 *
 * - **Claude-Abo** (#306): Steht „Anschreiben schreiben über“ auf einem Abo-Wert, findet für einen Schritt kein Call
 *   statt; er wartet auf die geplante Aufgabe im Claude-Abo (AutomatischeBewerbung::aufAboWarten()), die die Anfrage
 *   über aboAnfrage() abholt und das Ergebnis zurückgibt. Mit dem Ergebnis geht es in weiter() mit denselben Prüfungen
 *   wie über den API-Key weiter, bis zum nächsten Schritt, der wieder auf das Abo wartet. Über das Abo gelten weder
 *   eigener API-Key noch Tageslimit für Anschreiben. Mit `ueberApiKey` (Ersatz nach 4 Stunden, Wechsel der
 *   Einstellung) gehen die übrigen Schritte über den eigenen API-Key; fehlt beim Ersatz ein gültiger eigener Key,
 *   wartet der Schritt weiter auf das Abo (Frage 3 des PO vom 30.12.2026).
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
    public const string UNBRAUCHBAR_ABO = 'Das Ergebnis aus dem Claude-Abo war unbrauchbar. Stoß die Vorbereitung noch einmal an.';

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
        private Bewerbungsfreigabe $freigabe,
        private AboAufgabeAnstossen $aboAufgabe,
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
        $kontoSperrgrund = $this->kontoSperrgrund($jobsuchender);
        if (null !== $kontoSperrgrund) {
            return $kontoSperrgrund;
        }
        $ueberAbo = $jobsuchender->wirksamAnschreibenUeber()->ueberAbo();
        if (true === $bewerbung?->laeuft($jetzt)) {
            return self::LAEUFT;
        }
        if (true === $this->anschreiben->vonSichtung($sichtung)?->entwurfLaeuft($jetzt)) {
            return self::ANSCHREIBEN_LAEUFT;
        }
        if (!$ueberAbo && $this->llm->restAnschreibenHeute($jobsuchender) <= 0) {
            return \sprintf('Das Tageslimit für Anschreiben (%d pro Tag) ist heute erreicht.', $this->llm->tageslimitAnschreiben($jobsuchender));
        }

        return null;
    }

    /**
     * Warum sich für das Konto gerade keine Bewerbung vorbereiten lässt, gleich für welchen Treffer; null, wenn es geht:
     * Löschfrist, wartendes Konto, ohne `LLM_KEY_SCHLUESSEL`, ohne Kandidatenprofil, ohne gültigen eigenen API-Key (außer
     * über das Claude-Abo). Das Tageslimit für Anschreiben gehört nicht dazu: Es hält eine Vorbereitung nur an (#304,
     * Bewerbungsauswahl stößt trotzdem an). Ob das Konto freigegeben ist, prüft der Aufrufer.
     */
    public function kontoSperrgrund(Jobsuchender $jobsuchender): ?string
    {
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
        if (!$jobsuchender->wirksamAnschreibenUeber()->ueberAbo() && !$this->llm->zustand($jobsuchender, KiFunktion::Anschreiben)->eigenerKey->istBereit()) {
            return self::OHNE_EIGENEN_KEY;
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
            true === $bewerbung?->wartetAufAbo(),
            null !== $bewerbung && null === $this->freigabe->sperrgrund($bewerbung),
            Bewerben::stoppbarMit($sichtung, $bewerbung),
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
     * Führt die Schritte aus, bis die Bewerbung bereit ist, wartet, scheitert, das Tageslimit erreicht ist oder ein
     * Schritt auf das Claude-Abo wartet.
     *
     * @param bool             $ueberApiKey auch bei einem Abo-Wert über den API-Key (Ersatz, #306)
     * @param AboErgebnis|null $abo         das Ergebnis aus dem Claude-Abo für den Schritt, der darauf gewartet hat
     * @param bool             $ohneCall    kein Call in diesem Prozess (die Abo-Schnittstelle): Soll ein Schritt über
     *                                      den API-Key gehen, geht die Vorbereitung an den Worker
     */
    public function weiter(AutomatischeBewerbung $bewerbung, bool $ueberApiKey = false, ?AboErgebnis $abo = null, bool $ohneCall = false): void
    {
        $weg = ['ueberApiKey' => $ueberApiKey, 'abo' => $abo, 'ohneCall' => $ohneCall];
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
                if (!$this->schreiben($bewerbung, $anschreiben, $profil, $angaben, $mailtext, $anzeigentext, $weg)) {
                    return;
                }
                continue;
            }

            if ('' === $mailtext) {
                $this->scheitern($bewerbung, 'Das Anschreiben ist inzwischen leer. Stoß die Vorbereitung erneut an.');

                return;
            }
            $maengel = $this->pruefen($bewerbung, $profil, $angaben, $mailtext, $eigenes, $weg);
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
     * Was die schreibende KI (oder bei einem eigenen Text die Prüfung) für diesen Anstoß gemeldet hat; null, wenn noch
     * nichts gemeldet ist.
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
    /**
     * @param array{ueberApiKey: bool, abo: ?AboErgebnis, ohneCall: bool} $weg
     */
    private function schreiben(AutomatischeBewerbung $bewerbung, ?Anschreiben $anschreiben, Kandidatenprofil $profil, Bewerbungsangabenstand $angaben, string $bisherigerText, ?string $anzeigentext, array &$weg): bool
    {
        $sichtung = $bewerbung->getSichtung();
        $prompt = $this->prompts->laden(self::PROMPT_SCHREIBEN);
        $antwort = $this->anfragen($bewerbung, $this->anfrageSchreiben($bewerbung, $prompt, $profil, $angaben, $bisherigerText), $weg);
        if (null === $antwort) {
            return false;
        }

        $text = $antwort->daten['anschreiben'] ?? null;
        $text = \is_string($text) ? Anschreibenverwaltung::normalisiert($text) : '';
        if ('' === $text || mb_strlen($text) > self::MAX_ZEICHEN) {
            $this->unbrauchbar($bewerbung, $prompt, '' === $text ? 'kein Text' : 'zu lang', AboErgebnis::MODELL === $antwort->verbrauch->modell);

            return false;
        }
        $verlangt = VerlangteAngaben::ausAntwort($antwort->daten);
        if (null === $verlangt) {
            $this->unbrauchbar($bewerbung, $prompt, 'ohne Meldung zu Gehaltswunsch und Startdatum', AboErgebnis::MODELL === $antwort->verbrauch->modell);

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
        $bewerbung->geschrieben(self::pruefsumme($text), $prompt->version, $betreff, $verlangt->gehaltswunsch, $verlangt->startdatum, $jetzt);
        $this->entityManager->flush();

        return true;
    }

    /**
     * Bei einem Text, den die KI nicht geschrieben hat (`$eigenes`), beurteilt die Prüfung selbst, ob die Anzeige nach
     * Gehaltswunsch und Startdatum fragt, und meldet es; die Meldung steht danach an der Bewerbung (Entscheidung des PO
     * vom 30.12.2026). Fehlt sie, ist das Prüfergebnis unbrauchbar.
     *
     * @param array{ueberApiKey: bool, abo: ?AboErgebnis, ohneCall: bool} $weg
     *
     * @return list<string>|null die Mängel (leer = bestanden); null, wenn die Vorbereitung angehalten hat, gescheitert ist oder auf das Abo wartet
     */
    private function pruefen(AutomatischeBewerbung $bewerbung, Kandidatenprofil $profil, Bewerbungsangabenstand $angaben, string $mailtext, bool $eigenes, array &$weg): ?array
    {
        $prompt = $this->prompts->laden(self::PROMPT_PRUEFEN);
        $antwort = $this->anfragen($bewerbung, $this->anfragePruefen($bewerbung, $prompt, $profil, $angaben, $mailtext, $eigenes), $weg);
        if (null === $antwort) {
            return null;
        }
        $maengel = self::maengelAusAntwort($antwort->daten);
        if (null === $maengel) {
            $this->unbrauchbar($bewerbung, $prompt, 'Prüfergebnis ohne gültige Mängel', AboErgebnis::MODELL === $antwort->verbrauch->modell);

            return null;
        }
        if ($eigenes) {
            $verlangt = VerlangteAngaben::ausAntwort($antwort->daten);
            if (null === $verlangt) {
                $this->unbrauchbar($bewerbung, $prompt, 'Prüfergebnis ohne Meldung zu Gehaltswunsch und Startdatum', AboErgebnis::MODELL === $antwort->verbrauch->modell);

                return null;
            }
            $bewerbung->nachfrageGeprueft($verlangt->gehaltswunsch, $verlangt->startdatum);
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
     * Das Schema des Prüfergebnisses; mit `$nachfrageSelbstBeurteilen` (Text nicht von der KI) meldet die Prüfung dazu,
     * ob die Anzeige nach Gehaltswunsch und Startdatum fragt.
     *
     * @return array<string, mixed>
     */
    public static function schemaPruefen(bool $nachfrageSelbstBeurteilen = false): array
    {
        $schema = [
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
        if ($nachfrageSelbstBeurteilen) {
            $schema['properties']['fragt_gehaltswunsch'] = ['type' => 'boolean'];
            $schema['properties']['fragt_startdatum'] = ['type' => 'boolean'];
            $schema['required'] = ['bestanden', 'maengel', 'fragt_gehaltswunsch', 'fragt_startdatum'];
        }

        return $schema;
    }

    /**
     * Die Anfrage für den Schritt, der auf das Claude-Abo wartet (#306); null, wenn sie sich nicht bauen lässt (dann
     * ist die Vorbereitung gescheitert und nennt den Grund) oder der Schritt keinen Call braucht.
     */
    public function aboAnfrage(AutomatischeBewerbung $bewerbung): ?LlmAnfrage
    {
        $sichtung = $bewerbung->getSichtung();
        $jobsuchender = $sichtung->getJobsuchender();
        $profil = $this->kandidatenprofile->vonJobsuchendem($jobsuchender);
        if (null === $profil || '' === trim($profil->getLebenslauf())) {
            $this->scheitern($bewerbung, Anschreibenverwaltung::OHNE_KANDIDATENPROFIL);

            return null;
        }
        if (!$this->verschluesselung->istEingerichtet()) {
            $this->scheitern($bewerbung, Anschreibenverwaltung::OHNE_SERVER_SCHLUESSEL);

            return null;
        }
        $angaben = $this->angaben->von($jobsuchender);
        $anschreiben = $this->anschreiben->vonSichtung($sichtung);
        try {
            $mailtext = Anschreibenverwaltung::normalisiert(null === $anschreiben?->getText() ? '' : $this->verschluesselung->entschluesseln($anschreiben->getText()));
        } catch (ApiKeyNichtEntschluesselbar) {
            $this->scheitern($bewerbung, 'Das gespeicherte Anschreiben lässt sich nicht entschlüsseln. Lösche den Text oder schreib ihn neu und stoß die Vorbereitung erneut an.');

            return null;
        }
        if (AutomatischeBewerbung::SCHRITT_SCHREIBEN === $bewerbung->getNaechsterSchritt()) {
            return $this->anfrageSchreiben($bewerbung, $this->prompts->laden(self::PROMPT_SCHREIBEN), $profil, $angaben, $mailtext);
        }
        if ('' === $mailtext) {
            $this->scheitern($bewerbung, 'Das Anschreiben ist inzwischen leer. Stoß die Vorbereitung erneut an.');

            return null;
        }

        return $this->anfragePruefen($bewerbung, $this->prompts->laden(self::PROMPT_PRUEFEN), $profil, $angaben, $mailtext, !self::vonDerVorbereitungGeschrieben($bewerbung, $mailtext));
    }

    private function anfrageSchreiben(AutomatischeBewerbung $bewerbung, Prompt $prompt, Kandidatenprofil $profil, Bewerbungsangabenstand $angaben, string $bisherigerText): LlmAnfrage
    {
        $maengel = $bewerbung->getSchreibversuche() > 0 ? ($this->maengel($bewerbung) ?? []) : [];

        return new LlmAnfrage($prompt->text, $this->eingabe->zumSchreiben(
            $profil,
            $bewerbung->getSichtung()->getStelle(),
            $angaben,
            $this->ansprechpartner->liste($bewerbung->getSichtung()),
            $maengel,
            [] === $maengel ? null : $bisherigerText,
        ), self::SCHEMA_SCHREIBEN, LlmZweck::BewerbungSchreiben, $bewerbung->getSichtung()->getJobsuchender(), self::MAX_TOKENS, $this->llm->modellAnschreiben());
    }

    /**
     * @param bool $eigenes der Text stammt nicht von der KI: Die Prüfung bekommt die Angaben und beurteilt die Nachfrage selbst
     */
    private function anfragePruefen(AutomatischeBewerbung $bewerbung, Prompt $prompt, Kandidatenprofil $profil, Bewerbungsangabenstand $angaben, string $mailtext, bool $eigenes): LlmAnfrage
    {
        return new LlmAnfrage($prompt->text, $this->eingabe->zumPruefen(
            $profil,
            $bewerbung->getSichtung()->getStelle(),
            self::verlangt($bewerbung),
            $angaben,
            $mailtext,
            $eigenes,
        ), self::schemaPruefen($eigenes), LlmZweck::BewerbungPruefen, $bewerbung->getSichtung()->getJobsuchender(), self::MAX_TOKENS, $this->llm->modellAnschreiben());
    }

    /**
     * Die Antwort für den Schritt: das Ergebnis aus dem Claude-Abo, wenn es für diesen Schritt vorliegt (einmal), sonst
     * ein Call über den API-Key; bei einem Abo-Wert ohne `ueberApiKey` wartet der Schritt stattdessen auf das Abo
     * (null, #306).
     *
     * @param array{ueberApiKey: bool, abo: ?AboErgebnis, ohneCall: bool} $weg
     */
    private function anfragen(AutomatischeBewerbung $bewerbung, LlmAnfrage $anfrage, array &$weg): ?LlmAntwort
    {
        $abo = $weg['abo'];
        $weg['abo'] = null;
        if (null !== $abo) {
            if ($abo->zweck === $anfrage->zweck) {
                return $abo->alsAntwort();
            }
            $this->scheitern($bewerbung, 'Das Ergebnis aus dem Claude-Abo passte nicht zum Schritt der Vorbereitung. Stoß sie erneut an.');

            return null;
        }
        $jobsuchender = $bewerbung->getSichtung()->getJobsuchender();
        // Der Ersatz nach 4 Stunden geht nur über den eigenen gültigen Key; fehlt er, wartet der Schritt weiter auf das Abo
        if ($jobsuchender->wirksamAnschreibenUeber()->ueberAbo()
            && (!$weg['ueberApiKey'] || !$this->llm->zustand($jobsuchender, KiFunktion::Anschreiben)->eigenerKey->istBereit())) {
            $bewerbung->aufAboWarten($this->uhr->now());
            $this->entityManager->flush();
            $this->aboAufgabe->anstossen($jobsuchender);
            $this->logger->info('Automatische Bewerbung für Sichtung {sichtung} wartet auf das Claude-Abo ({zweck}).', ['sichtung' => $bewerbung->getSichtung()->getId(), 'zweck' => $anfrage->zweck->value]);

            return null;
        }
        if ($weg['ohneCall']) {
            // Die Abo-Schnittstelle macht selbst keinen Call; der Worker übernimmt (#306)
            $this->schicken($bewerbung);

            return null;
        }
        try {
            return $this->llm->anfragen($anfrage);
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

    private function unbrauchbar(AutomatischeBewerbung $bewerbung, Prompt $prompt, string $fehler, bool $ausAbo = false): void
    {
        // Ohne die Antwort selbst: Sie kann Angaben aus dem Lebenslauf wiedergeben
        $this->logger->warning('Automatische Bewerbung ({prompt}) für Sichtung {sichtung} unbrauchbar: {fehler}', [
            'prompt' => $prompt->name,
            'prompt_version' => $prompt->version,
            'sichtung' => $bewerbung->getSichtung()->getId(),
            'fehler' => $fehler,
            'abo' => $ausAbo,
        ]);
        $this->scheitern($bewerbung, $ausAbo ? self::UNBRAUCHBAR_ABO : self::UNBRAUCHBAR);
    }

    private function scheitern(AutomatischeBewerbung $bewerbung, string $hinweis): void
    {
        $bewerbung->scheitern($hinweis, $this->uhr->now());
        $this->entityManager->flush();
        $this->logger->info('Automatische Bewerbung für Sichtung {sichtung} gescheitert: {hinweis}', ['sichtung' => $bewerbung->getSichtung()->getId(), 'hinweis' => $hinweis]);
    }
}
