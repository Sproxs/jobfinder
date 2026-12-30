<?php

declare(strict_types=1);

namespace App\Service\Anschreiben;

use App\Entity\Anschreiben;
use App\Entity\KiFunktion;
use App\Entity\Sichtung;
use App\Message\AnschreibenEntwerfen;
use App\Message\AnschreibenUeberarbeiten;
use App\Repository\AnschreibenRepository;
use App\Repository\AutomatischeBewerbungRepository;
use App\Repository\KandidatenprofilRepository;
use App\Service\Llm\ApiKeyNichtEntschluesselbar;
use App\Service\Llm\ApiKeyVerschluesselung;
use App\Service\Llm\ApiKeyZustand;
use App\Service\Llm\Llm;
use App\Service\Llm\ServerSchluesselFehlt;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Anschreiben an Treffern (Konzept § 4.11, #215, #216): anzeigen, von Hand speichern, einen KI-Entwurf oder eine
 * Überarbeitung per Anweisung beim Worker anfordern und die vorige Fassung wiederherstellen („Rückgängig“). Entwurf und
 * Überarbeitung selbst schreibt Anschreibenentwurf im Worker.
 *
 * Der Text steht nur verschlüsselt in der Datenbank, mit Verfahren und Server-Schlüssel wie Lebenslauf und
 * Ansprechpartner (`sodium_crypto_secretbox` mit LLM_KEY_SCHLUESSEL, ADR 0006, ADR 0010 B3). Ohne den Schlüssel lässt
 * sich nichts speichern und nichts entwerfen. Ob der Treffer dem Jobsuchenden gehört, prüft der Aufrufer.
 *
 * „Anschreiben entwerfen“ ist aus, solange einer dieser Gründe gilt (sperrgrund()): kein Server-Schlüssel, ein Entwurf
 * läuft schon, eine automatische Bewerbung wird vorbereitet (§ 4.12, #302), wartendes Konto oder Konto in der Löschfrist, kein Kandidatenprofil mit Lebenslauf, weder ein gültiger
 * eigener API-Key noch eine aktive KI-Freigabe für Anschreiben (#288), Tageslimit für Anschreiben des Wegs erreicht. Aufgebrauchtes Guthaben sperrt nicht: Der
 * Entwurf fragt immer neu bei Anthropic an, wer gerade aufgeladen hat, merkt es sofort (#285). Ein POST am Knopf
 * vorbei schickt dann nichts an den Worker. Dieselben Gründe sperren „Überarbeiten“ (#216); dafür braucht es außerdem
 * einen Text. Steht „Anschreiben schreiben über“ auf einem Abo-Wert (#306), sperren API-Key, KI-Freigabe und
 * Tageslimit nicht: Der Schritt wartet dann auf die geplante Aufgabe im Claude-Abo.
 */
final readonly class Anschreibenverwaltung
{
    public const string OHNE_SERVER_SCHLUESSEL = 'Auf diesem Server fehlt LLM_KEY_SCHLUESSEL, deshalb lässt sich kein Anschreiben speichern.';
    public const string OHNE_TEXT = 'Es gibt noch kein Anschreiben, also kein Text zum Überarbeiten.';
    public const string OHNE_KANDIDATENPROFIL = 'Für einen Entwurf braucht es ein Kandidatenprofil mit Lebenslauf.';
    public const string ENTWURF_LAEUFT = 'Die KI schreibt gerade am Anschreiben (Entwurf oder Überarbeitung).';
    /** #306: Der Schritt wartet auf die geplante Aufgabe im Claude-Abo */
    public const string WARTET_AUF_ABO = 'Das Anschreiben wartet auf die geplante Aufgabe in deinem Claude-Abo; der Text kommt mit ihrem nächsten Lauf, meist innerhalb einer Stunde.';
    /** Konzept § 4.12 (#302): Solange die Vorbereitung läuft, schreibt sie den Text; bis dahin bleibt er, wie er ist */
    public const string VORBEREITUNG_LAEUFT = 'Die Bewerbung wird gerade vorbereitet; bis sie fertig ist, lässt sich das Anschreiben nicht ändern.';
    public const string KONTO_WARTET = 'Dein Konto wartet auf die Zulassung; bis dahin finden keine LLM-Calls statt.';
    public const string KONTO_IN_LOESCHFRIST = 'Dein Konto ist in der Löschfrist; es finden keine LLM-Calls statt.';
    public const string OHNE_API_KEY = 'Anschreiben brauchen einen eigenen API-Key. Hinterlege ihn in den Einstellungen.';
    public const string NICHT_FREIGEGEBEN = Llm::ANSCHREIBEN_NICHT_FREIGEGEBEN;
    public const string GUTHABEN_AUFGEBRAUCHT = 'Anthropic meldet, dass das Guthaben deines Kontos aufgebraucht ist; der Text ist unverändert. Lade Guthaben in der Claude Console auf und versuch es danach gleich noch einmal.';
    /** Über die KI-Freigabe (#288): Der Jobsuchende kann nichts aufladen, nur später erneut versuchen */
    public const string GUTHABEN_BETREIBER = 'Anthropic meldet, dass das Guthaben des Betreibers aufgebraucht ist; der Text ist unverändert. Du musst nichts tun; versuch es später noch einmal.';

    public function __construct(
        private AnschreibenRepository $anschreiben,
        private AutomatischeBewerbungRepository $bewerbungen,
        private KandidatenprofilRepository $kandidatenprofile,
        private ApiKeyVerschluesselung $verschluesselung,
        private Llm $llm,
        private EntityManagerInterface $entityManager,
        private MessageBusInterface $bus,
        private ClockInterface $uhr,
    ) {
    }

    /**
     * Ob ein gültiger LLM_KEY_SCHLUESSEL gesetzt ist; ohne ihn lässt sich kein Anschreiben speichern.
     */
    public function istEingerichtet(): bool
    {
        return $this->verschluesselung->istEingerichtet();
    }

    public function stand(Sichtung $sichtung): Anschreibenstand
    {
        $anschreiben = $this->anschreiben->vonSichtung($sichtung);
        $text = null;
        $entschluesselbar = true;
        if (null !== $anschreiben?->getText()) {
            try {
                $text = $this->verschluesselung->entschluesseln($anschreiben->getText());
            } catch (ApiKeyNichtEntschluesselbar) {
                $entschluesselbar = false;
            }
        }
        $vorigeFassung = false;
        if (null !== $anschreiben?->getVorigeFassung()) {
            try {
                $this->verschluesselung->entschluesseln($anschreiben->getVorigeFassung());
                $vorigeFassung = true;
            } catch (ApiKeyNichtEntschluesselbar) {
                // Eine nicht entschlüsselbare vorige Fassung lässt sich nicht wiederherstellen
            }
        }
        $jobsuchender = $sichtung->getJobsuchender();
        [$sperrgrund, $inEinstellungen] = $this->sperre($sichtung, $anschreiben);

        return new Anschreibenstand(
            $text,
            $entschluesselbar,
            $anschreiben?->entwurfLaeuft($this->uhr->now()) ?? false,
            $anschreiben?->getEntwurfFehler(),
            $anschreiben?->getModell(),
            $anschreiben?->getEntworfenAm(),
            null === $anschreiben?->getText() ? null : $anschreiben->getGeaendertAm(),
            $sperrgrund,
            $inEinstellungen,
            $this->istEingerichtet() && $entschluesselbar,
            $this->llm->restAnschreibenHeute($jobsuchender),
            $this->llm->tageslimitAnschreiben($jobsuchender),
            $vorigeFassung,
            $this->llm->zustand($jobsuchender, KiFunktion::Anschreiben)->istUeberFreigabe(),
            $this->vorbereitungLaeuft($sichtung),
            true === $anschreiben?->wartetAufAbo(),
            $jobsuchender->wirksamAnschreibenUeber()->ueberAbo(),
        );
    }

    /**
     * Warum der Jobsuchende für diesen Treffer gerade keinen Entwurf anfordern kann; null, wenn es geht.
     */
    public function sperrgrund(Sichtung $sichtung): ?string
    {
        return $this->sperre($sichtung, $this->anschreiben->vonSichtung($sichtung))[0];
    }

    /**
     * Speichert den Text von Hand; legt das Anschreiben an, wenn es noch keins gibt. Ein leerer Text bleibt leer und verwirft auch die vorige Fassung.
     *
     * @throws ServerSchluesselFehlt ohne gültigen LLM_KEY_SCHLUESSEL; nichts gespeichert
     */
    public function speichern(Sichtung $sichtung, string $text): void
    {
        $normalisiert = self::normalisiert($text);
        $verschluesselt = $this->verschluesselung->verschluesseln($normalisiert);
        $jetzt = $this->uhr->now();
        $anschreiben = $this->anschreiben->vonSichtung($sichtung);
        if (null === $anschreiben) {
            $anschreiben = new Anschreiben($sichtung, $jetzt);
            $this->entityManager->persist($anschreiben);
        }
        $anschreiben->textAendern($verschluesselt, $jetzt);
        if ('' === $normalisiert) {
            // Leer heißt leer: auch die vorige Fassung ist weg (Datenschutzerklärung, #anschreiben)
            $anschreiben->vorigeFassungVerwerfen();
        }
        $this->entityManager->flush();
    }

    /**
     * Fordert einen Entwurf beim Worker an. Der Aufrufer prüft vorher sperrgrund().
     */
    public function entwurfAnfordern(Sichtung $sichtung): void
    {
        $angefordertAm = $this->anfordern($sichtung, null);

        $this->bus->dispatch(new AnschreibenEntwerfen(
            $sichtung->getId() ?? throw new \LogicException('Nur gespeicherte Sichtungen haben ein Anschreiben.'),
            $angefordertAm,
        ));
    }

    /**
     * Vermerkt am Anschreiben, dass ein KI-Schritt im Worker läuft; legt es an, wenn es noch keins gibt. Mit Anweisung
     * (verschlüsselt) ist es eine Überarbeitung, die Anweisung bleibt bis zur Verarbeitung am Anschreiben.
     *
     * @return \DateTimeImmutable Zeitpunkt der Anforderung, auf ganze Sekunden
     */
    private function anfordern(Sichtung $sichtung, ?string $anweisungVerschluesselt): \DateTimeImmutable
    {
        $jetzt = $this->uhr->now();
        // Auf ganze Sekunden, wie der Zeitpunkt in der Datenbank steht; sonst passte die Message nie
        $angefordertAm = $jetzt->setTime((int) $jetzt->format('G'), (int) $jetzt->format('i'), (int) $jetzt->format('s'));
        $anschreiben = $this->anschreiben->vonSichtung($sichtung);
        if (null === $anschreiben) {
            $anschreiben = new Anschreiben($sichtung, $angefordertAm);
            $this->entityManager->persist($anschreiben);
        }
        if (null === $anweisungVerschluesselt) {
            $anschreiben->entwurfAnfordern($angefordertAm);
        } else {
            $anschreiben->ueberarbeitungAnfordern($anweisungVerschluesselt, $angefordertAm);
        }
        $this->entityManager->flush();

        return $angefordertAm;
    }

    /**
     * Fordert eine Überarbeitung per Anweisung beim Worker an (#216). Der Aufrufer prüft vorher sperrgrund(), ob es einen
     * Text gibt und ob die Anweisung passt. Ist ein Text mitgegeben (der Inhalt des Textfelds, auch ungespeichert) und
     * weicht er vom gespeicherten ab, wird er zuerst gespeichert; überarbeitet wird dann er.
     *
     * @throws ServerSchluesselFehlt ohne gültigen LLM_KEY_SCHLUESSEL; nichts gespeichert, nichts angefordert
     */
    public function ueberarbeitenAnfordern(Sichtung $sichtung, ?string $text, string $anweisung): void
    {
        $anweisungVerschluesselt = $this->verschluesselung->verschluesseln(self::normalisiert($anweisung));
        if (null !== $text && self::normalisiert($text) !== $this->stand($sichtung)->text) {
            $this->speichern($sichtung, $text);
        }
        $angefordertAm = $this->anfordern($sichtung, $anweisungVerschluesselt);

        // Die Message trägt nur IDs; die Anweisung liegt verschlüsselt am Anschreiben (Entscheidung des PO vom 17.12.2026)
        $this->bus->dispatch(new AnschreibenUeberarbeiten(
            $sichtung->getId() ?? throw new \LogicException('Nur gespeicherte Sichtungen haben ein Anschreiben.'),
            $angefordertAm,
        ));
    }

    /**
     * „Rückgängig“ (#216): stellt die vorige Fassung wieder her; der bisherige Text wird zur vorigen Fassung.
     *
     * @return bool ob es eine vorige Fassung gab
     */
    public function rueckgaengig(Sichtung $sichtung): bool
    {
        $anschreiben = $this->anschreiben->vonSichtung($sichtung);
        if (null === $anschreiben || !$anschreiben->rueckgaengig($this->uhr->now())) {
            return false;
        }
        $this->entityManager->flush();

        return true;
    }

    /**
     * Zeilenenden vereinheitlicht, außen ohne Leerraum.
     */
    public static function normalisiert(string $text): string
    {
        return trim(str_replace(["\r\n", "\r"], "\n", $text));
    }

    /**
     * Ob für den Treffer gerade eine automatische Bewerbung vorbereitet wird (Konzept § 4.12, #302). Solange ist das
     * Anschreiben gesperrt: kein Speichern, Entwerfen, Überarbeiten und Rückgängig. Eine vom Tageslimit angehaltene oder
     * hängengebliebene Vorbereitung läuft nicht; ein Text, den der Jobsuchende dann ändert, gilt ihr als eigenes
     * Anschreiben und wird nur noch geprüft.
     */
    private function vorbereitungLaeuft(Sichtung $sichtung): bool
    {
        return true === $this->bewerbungen->vonSichtung($sichtung)?->laeuft($this->uhr->now());
    }

    /**
     * @return array{?string, bool} Sperrgrund und ob er sich in den Einstellungen beheben lässt
     */
    private function sperre(Sichtung $sichtung, ?Anschreiben $anschreiben): array
    {
        $jobsuchender = $sichtung->getJobsuchender();
        if (!$this->istEingerichtet()) {
            return [self::OHNE_SERVER_SCHLUESSEL, false];
        }
        if (true === $anschreiben?->entwurfLaeuft($this->uhr->now())) {
            return [$anschreiben->wartetAufAbo() ? self::WARTET_AUF_ABO : self::ENTWURF_LAEUFT, false];
        }
        if ($this->vorbereitungLaeuft($sichtung)) {
            return [self::VORBEREITUNG_LAEUFT, false];
        }
        if ($jobsuchender->istInLoeschfrist()) {
            return [self::KONTO_IN_LOESCHFRIST, false];
        }
        if ($jobsuchender->istWartend()) {
            return [self::KONTO_WARTET, false];
        }
        $profil = $this->kandidatenprofile->vonJobsuchendem($jobsuchender);
        if (null === $profil || '' === trim($profil->getLebenslauf())) {
            return [self::OHNE_KANDIDATENPROFIL, false];
        }
        if ($jobsuchender->wirksamAnschreibenUeber()->ueberAbo()) {
            // Über das Claude-Abo braucht es weder API-Key noch KI-Freigabe, und das Tageslimit gilt nicht (#306)
            return [null, false];
        }
        $weg = $this->llm->zustand($jobsuchender, KiFunktion::Anschreiben);
        if (!$weg->istBereit()) {
            return [ApiKeyZustand::Fehlt === $weg->eigenerKey && null === $weg->freigabe ? self::OHNE_API_KEY : $weg->hinweis(), true];
        }
        if ($this->llm->restAnschreibenHeute($jobsuchender) <= 0) {
            return [$weg->istUeberFreigabe()
                ? \sprintf('Das Tageslimit für Anschreiben über den Betreiber (%d pro Tag) ist heute erreicht. Morgen geht es wieder.', $this->llm->tageslimitAnschreiben($jobsuchender))
                : \sprintf('Das Tageslimit für Anschreiben (%d pro Tag) ist heute erreicht. Morgen geht es wieder, oder du erhöhst es in den Einstellungen.', $this->llm->tageslimitAnschreiben($jobsuchender)), true];
        }

        return [null, false];
    }
}
