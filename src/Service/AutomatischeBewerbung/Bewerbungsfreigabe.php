<?php

declare(strict_types=1);

namespace App\Service\AutomatischeBewerbung;

use App\Entity\AutomatischeBewerbung;
use App\Entity\AutomatischeBewerbungZustand;
use App\Entity\Bewerbungsstand;
use App\Entity\Wartegrund;
use App\Repository\AnschreibenRepository;
use App\Service\Anschreiben\Anschreibenverwaltung;
use App\Service\Bewerbungsadresse\Bewerbungsadressen;
use App\Service\Llm\ApiKeyNichtEntschluesselbar;
use App\Service\Llm\ApiKeyVerschluesselung;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * „Abschicken“ an einer wartenden Bewerbung (Konzept § 4.12, „Abschicken von Hand“, #304; Entscheidung 2 aus #298, vom PO
 * am 30.12.2026 bestätigt): eine Freigabe im Einzelfall.
 *
 * - Den Knopf gibt es nur an einer wartenden Bewerbung, deren Empfänger die erkannte Bewerbungsadresse aus der Anzeige
 *   ist, nicht an einer geänderten oder selbst eingetragenen; nur, wenn der Versand eingeschaltet ist, das Konto nicht
 *   ruht, der Treffer auf „Neu“ oder „Gemerkt“ steht, die Bewerbung nicht gestoppt ist (#344) und die Stelle ausgeschrieben ist.
 * - Die Freigabe ersetzt nur Gründe, die den Text betreffen: Prüfung nicht bestanden, eine verlangte Angabe fehlt,
 *   eigenes Anschreiben vorhanden. Wartet sie (auch) aus einem anderen Grund, gibt es den Knopf nicht.
 * - Danach ist sie versandfertig und geht den Weg einer automatischen Bewerbung: Versandzeiten, Reihenfolge, Tagesgrenze,
 *   Anhang, „nie doppelt“, Pause und letzte Prüfung gelten unverändert (AutomatischeBewerbungVersand). Mailtext ist der
 *   Text, der bei der Rückfrage im Anschreiben stand; hat er sich seitdem geändert, geht nichts raus.
 */
final readonly class Bewerbungsfreigabe
{
    /** Gründe, die den Text betreffen; nur sie ersetzt die Freigabe */
    public const array TEXTGRUENDE = [
        Wartegrund::PruefungNichtBestanden,
        Wartegrund::GehaltswunschFehlt,
        Wartegrund::StartdatumFehlt,
        Wartegrund::EigenesAnschreiben,
    ];

    public function __construct(
        private AnschreibenRepository $anschreiben,
        private Bewerbungsadressen $adressen,
        private ApiKeyVerschluesselung $verschluesselung,
        private EntityManagerInterface $entityManager,
        private ClockInterface $uhr,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Warum es an dieser Bewerbung keinen Knopf „Abschicken“ gibt; null, wenn es ihn gibt.
     */
    public function sperrgrund(AutomatischeBewerbung $bewerbung): ?string
    {
        $sichtung = $bewerbung->getSichtung();
        $jobsuchender = $sichtung->getJobsuchender();
        if (!$jobsuchender->istAutomatischBewerbenFreigegeben() || $jobsuchender->ruht() || !$jobsuchender->getVersand()->istEingeschaltet()) {
            return 'Abschicken geht nur bei eingeschaltetem Versand.';
        }
        if (AutomatischeBewerbungZustand::Wartet !== $bewerbung->getZustand()) {
            return 'Abschicken gibt es nur an einer wartenden Bewerbung.';
        }
        if (!\in_array($sichtung->getBewerbungsstand(), [Bewerbungsstand::Neu, Bewerbungsstand::Interessant], true) || !$sichtung->getStellenansicht()->istAusgeschrieben()) {
            return 'Der Treffer steht nicht mehr auf „Neu“ oder „Gemerkt“, oder die Stelle ist nicht mehr ausgeschrieben.';
        }
        if ($sichtung->istBewerbungGestoppt()) {
            return 'Die Bewerbung ist gestoppt. Tippe „Bewerben“, damit es weitergeht.';
        }
        $gruende = $bewerbung->getGruende();
        if ([] === $gruende || [] !== array_filter($gruende, static fn (Wartegrund $grund): bool => !\in_array($grund, self::TEXTGRUENDE, true))) {
            return 'Die Bewerbung wartet aus einem Grund, den Abschicken nicht ersetzt.';
        }
        // Solange die KI den Anzeigentext noch lesen wird oder liest, gibt es hier keine erkannte Bewerbungsadresse
        // (Bewerbungsadressen::geltend(), #326, F1); dann greift schon diese Prüfung.
        $adresse = $this->adressen->amTreffer($sichtung);
        if ($adresse->eigeneAngabe || null === $adresse->erkannt->bewerbungsadresse()) {
            return 'Abschicken gibt es nur an der Bewerbungsadresse aus der Anzeige.';
        }
        if (null === $this->text($bewerbung)) {
            return 'Das Anschreiben ist leer oder lässt sich nicht lesen.';
        }

        return null;
    }

    /**
     * Die erkannte Bewerbungsadresse, an die sie nach der Freigabe ginge (für die Rückfrage); null ohne, und solange die KI
     * den Anzeigentext noch lesen wird oder liest (#326, F1).
     */
    public function empfaenger(AutomatischeBewerbung $bewerbung): ?string
    {
        $sichtung = $bewerbung->getSichtung();
        if ($this->adressen->textlesungStehtAus($sichtung)) {
            return null;
        }

        return $this->adressen->amTreffer($sichtung)->erkannt->bewerbungsadresse()?->adresse;
    }

    /**
     * Der Text im Anschreiben, wie er verschickt würde; null, wenn leer oder nicht lesbar.
     */
    public function text(AutomatischeBewerbung $bewerbung): ?string
    {
        $verschluesselt = $this->anschreiben->vonSichtung($bewerbung->getSichtung())?->getText();
        if (null === $verschluesselt) {
            return null;
        }
        try {
            $text = Anschreibenverwaltung::normalisiert($this->verschluesselung->entschluesseln($verschluesselt));
        } catch (ApiKeyNichtEntschluesselbar) {
            return null;
        }

        return '' === $text ? null : $text;
    }

    /**
     * Gibt die Bewerbung frei, wenn es den Knopf gibt und der Text noch der ist, den die Rückfrage gezeigt hat.
     *
     * @param string $pruefsumme Prüfsumme des Texts aus der Rückfrage
     */
    public function freigeben(AutomatischeBewerbung $bewerbung, string $pruefsumme): bool
    {
        if (null !== $this->sperrgrund($bewerbung)) {
            return false;
        }
        $text = $this->text($bewerbung);
        if (null === $text || !hash_equals(Bewerbungsvorbereitung::pruefsumme($text), $pruefsumme)) {
            return false;
        }
        $bewerbung->freigeben($pruefsumme, $this->uhr->now());
        $this->entityManager->flush();
        $this->logger->info('Automatische Bewerbung {bewerbung}: vom Jobsuchenden freigegeben (Abschicken)', ['bewerbung' => $bewerbung->getId()]);

        return true;
    }
}
