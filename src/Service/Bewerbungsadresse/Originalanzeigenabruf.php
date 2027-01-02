<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

use App\Entity\Anzeige;
use App\Entity\Sichtung;
use App\Service\StelleHinzufuegen\HttpUrl;
use App\Service\StelleHinzufuegen\Seitenabruf;
use App\Service\StelleHinzufuegen\SeitenabrufFehlgeschlagen;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Sucht die Bewerbungsadresse in der verlinkten Originalanzeige der Firma (#300, Konzept § 4.12, Ablauf 2), wenn der
 * Anzeigentext keine nennt:
 *
 * - vorher liest die KI den Anzeigentext (Textlesungen, #326, F1), auch für Treffer, deren Originalanzeige schon
 *   abgerufen ist; abgerufen wird erst, wenn sie fertig ist und nichts gefunden hat; hier beginnt nur das Lesen für die
 *   Adresse, eine Lesung nur wegen der Ansprechpartner (#331) erst im Schritt „Ansprechpartner“ nach der Auswahl (F13);
 * - nur der Link der Anzeige selbst oder ein Link in ihrem eigenen Text, nur aus Anzeigen, die der Jobsuchende sehen
 *   darf, nie LinkedIn, StepStone, Indeed, Arbeitnow oder die Jobbörse der BA (Originalanzeigenlink), auch nicht als
 *   Ziel einer Weiterleitung; das Ergebnis steht an dieser Anzeige;
 * - das Ergebnis steht an der Anzeige, auch wenn der Abruf scheiterte oder die robots.txt ihn verbot; wiederholt wird
 *   er nur, solange der Treffer keine Bewerbungsadresse hat (#366): einmal nach dem Deployment, wenn er vor #366
 *   abgeschlossen war (nie nach einem Verbot durch die robots.txt), nach einem vorübergehenden Ausfall nach etwa einer
 *   Stunde und nach einem Tag (K6), und nach „Erneut suchen“;
 * - mit den Schutzregeln von „Stelle per URL“ (Seitenabruf: http/https, keine internen Adressen, 2 MB, 10 s),
 *   gedrosselt (Hostdrossel) und nur, wenn die robots.txt es erlaubt (RobotsPruefung), beides auch für jedes Ziel
 *   einer Weiterleitung;
 * - durchsucht nach den Regeln aus #299 (Bewerbungsadresssuche), und zwar die ganze Seite samt Linkzielen und
 *   Spamschutz (Adresstext, #363); enthält die Seite ein Formular zum Bewerben, wird ihr
 *   Link Bewerbungslink; führt der Link zu einem Jobportal (Firmenwebseite::JOBPORTALE), zählen Adressen der Domain
 *   des Portals nie, Adressen der Firma dort weiter (#365, K7);
 * - unter den gefundenen Adressen wählt per LLM-Call die KI die Bewerbungsadresse (Adresswahl, Korrektur zu #300), über
 *   den Weg des Anschreibens für das Konto dieses Treffers; über das Claude-Abo steht die Auswahl danach offen, bis die
 *   geplante Aufgabe sie abholt (AboAuftraege). Schließt die Anzeige laut KI Mail aus, wird nur noch wegen des
 *   Bewerbungslinks abgerufen, ohne Auswahl;
 * - nennt danach weder die Anzeige noch die Originalanzeige eine Bewerbungsadresse, sucht der Jobfinder sie auf der
 *   Webseite der Firma (Webseitensuchen, #327, F1).
 *
 * Ob der Treffer in Frage kommt (PassenderTreffer), prüft der Aufrufer. Speichert an der Anzeige, flusht nicht. Ins Log
 * kommt vom Link nur der Host.
 */
final readonly class Originalanzeigenabruf
{
    public function __construct(
        private Seitenabruf $seitenabruf,
        private RobotsPruefung $robots,
        private Hostdrossel $drossel,
        private Bewerbungsadresssuche $suche,
        private Bewerbungsadressenablage $textablage,
        private Originalanzeigenablage $ablage,
        private Adresswahl $wahl,
        private Textlesungen $textlesungen,
        private ClockInterface $uhr,
        private LoggerInterface $logger,
        private ?Webseitensuchen $webseiten = null,
        private ?Bewerbungsadressen $adressen = null,
    ) {
    }

    public function fuerTreffer(Sichtung $sichtung): Abrufausgang
    {
        $ausgang = $this->originalanzeige($sichtung);
        // Zuletzt die Webseite der Firma (#327, F1): nicht, solange die KI den Text liest oder der Text eine Adresse nennt
        if (!\in_array($ausgang, [Abrufausgang::OhneSchluessel, Abrufausgang::KiLiestText, Abrufausgang::AdresseImText], true)) {
            $this->webseiten?->fuerTreffer($sichtung);
        }

        return $ausgang;
    }

    private function originalanzeige(Sichtung $sichtung): Abrufausgang
    {
        if (!$this->ablage->istEingerichtet()) {
            return Abrufausgang::OhneSchluessel;
        }
        $ansicht = $sichtung->getStellenansicht();
        // Erst liest die KI den Anzeigentext (F1); solange sie liest oder wenn sie eine Adresse fand, wird nicht abgerufen
        // Nur das Lesen für die Adresse (#326); nur wegen der Ansprechpartner liest die KI erst nach der Auswahl (F13)
        $textlesung = $this->textlesungen->fuerTreffer($sichtung, auchNurWegenAnsprechpartnern: false);
        if (Textlesestand::Aussteht === $textlesung) {
            return Abrufausgang::KiLiestText;
        }
        if (Textlesestand::AdresseGefunden === $textlesung) {
            return Abrufausgang::AdresseImText;
        }
        if ($this->ablage->istAbgerufen($ansicht)) {
            return $this->wiederholen($sichtung, $textlesung, false) ?? Abrufausgang::SchonAbgerufen;
        }
        if (Adressstand::Bewerbungsadresse === $this->textablage->fuerAnsicht($ansicht)->stand()) {
            return Abrufausgang::AdresseImText;
        }
        $link = Originalanzeigenlink::fuer($ansicht);
        if (null === $link) {
            return Abrufausgang::KeinLink;
        }

        return $this->abrufen($sichtung, $link->anzeige, $link->url, $textlesung, new Abrufwiederholung(), null);
    }

    /**
     * „Erneut suchen“ (#366, Regel 4): ruft die schon abgerufene Originalanzeige noch einmal ab, auch nach einem Verbot
     * durch die robots.txt (die prüft der Abruf ohnehin), wenn der Treffer noch keine Bewerbungsadresse hat. Danach, wie
     * sonst, die Webseite der Firma (Webseitensuchen::fuerTreffer(), mit neuer Websuche).
     */
    public function erneut(Sichtung $sichtung): Abrufausgang
    {
        if (!$this->ablage->istEingerichtet()) {
            return Abrufausgang::OhneSchluessel;
        }
        $textlesung = $this->textlesungen->fuerTreffer($sichtung, auchNurWegenAnsprechpartnern: false);
        if (Textlesestand::Aussteht === $textlesung) {
            return Abrufausgang::KiLiestText;
        }
        if (Textlesestand::AdresseGefunden === $textlesung) {
            return Abrufausgang::AdresseImText;
        }
        $ausgang = $this->wiederholen($sichtung, $textlesung, true) ?? Abrufausgang::SchonAbgerufen;
        $this->webseiten?->fuerTreffer($sichtung);

        return $ausgang;
    }

    /**
     * Ruft die schon abgerufene Originalanzeige noch einmal ab (#366), wenn der Treffer noch keine Bewerbungsadresse hat
     * (Stelle ausgeschrieben, keine eigene Angabe, Mail nicht ausgeschlossen, keine Auswahl offen):
     *
     * - einmal nach dem Deployment, wenn die Suche vor #366 abgeschlossen war, also auch die auf der Webseite der Firma
     *   abgeschlossen oder nicht nötig ist (Webseitensuchen::vorDemDeploymentAbgeschlossen()), nie nach einem Verbot durch
     *   die robots.txt (Regel 1);
     * - nach einem vorübergehenden Ausfall, wenn der nächste Versuch fällig ist (K6);
     * - nach „Erneut suchen“ ($knopf oder an der Originalanzeige vorgemerkt, Regel 4).
     *
     * Ist nichts mehr zu suchen, entfällt ein vorgemerktes „Erneut suchen“.
     *
     * @return ?Abrufausgang null = nicht wiederholt
     */
    private function wiederholen(Sichtung $sichtung, Textlesestand $textlesung, bool $knopf): ?Abrufausgang
    {
        $ansicht = $sichtung->getStellenansicht();
        $gespeichert = $this->ablage->mitAnzeige($ansicht);
        if (null === $gespeichert) {
            return null;
        }
        [$anzeige, $bisher] = $gespeichert;
        $ausgeschlossen = Textlesestand::MailAusgeschlossen === $textlesung || !$ansicht->istAusgeschrieben() || null !== $sichtung->getBewerbungsadresseGeaendertAm();
        $wiederholung = $ausgeschlossen ? null : match (true) {
            $bisher->auswahl->istOffen() => null,
            $knopf || $bisher->erneutGewuenscht => new Abrufwiederholung(),
            $bisher->wiederholung->istFaelligAm($this->uhr->now()) => $bisher->wiederholung->versucht(),
            $bisher->einmalWiederholen && $bisher->istWiederholbar() && (null === $this->webseiten || $this->webseiten->vorDemDeploymentAbgeschlossen($sichtung)) => new Abrufwiederholung(),
            default => null,
        };
        if (null === $wiederholung || null !== $this->adressen?->erkannt($sichtung)->bewerbungsadresse()) {
            if ($bisher->erneutGewuenscht && ($ausgeschlossen || null !== $wiederholung)) {
                // Nichts mehr zu suchen: „Erneut suchen“ entfällt, statt dauerhaft als laufend zu gelten
                $this->ablage->aktualisieren($anzeige, $bisher->ohneErneutWunsch());
            }

            return null;
        }
        if (!Originalanzeigenlink::istErlaubt($bisher->link)) {
            // Inzwischen gesperrter Host: nicht noch einmal abrufen, aber auch nicht mehr als offen vormerken
            $this->ablage->aktualisieren($anzeige, $bisher->ohneErneutWunsch()->mitWiederholung($bisher->wiederholung->ohneAusfall()));

            return null;
        }

        return $this->abrufen($sichtung, $anzeige, $bisher->link, $textlesung, $wiederholung, $bisher);
    }

    /**
     * Ruft $url ab, durchsucht die Seite und speichert das Ergebnis an $anzeige. Scheitert ein weiterer Abruf, obwohl
     * der bisherige gelesen war, bleibt das bisherige Ergebnis bestehen (#366, Regel 6); nach einem vorübergehenden
     * Ausfall ist der nächste Versuch vorgemerkt (K6).
     */
    private function abrufen(Sichtung $sichtung, Anzeige $anzeige, string $url, Textlesestand $textlesung, Abrufwiederholung $wiederholung, ?Originalanzeige $bisher): Abrufausgang
    {
        if (!$this->robots->erlaubt($url)) {
            $this->speichern($anzeige, $bisher, new Originalanzeige($url, $this->uhr->now(), Abrufergebnis::RobotsVerboten, new Adressergebnis([], false), wiederholung: $wiederholung->ohneAusfall()));

            return Abrufausgang::RobotsVerboten;
        }

        try {
            $seite = $this->seitenabruf->abrufen($url, $this->zielPruefen(...));
        } catch (SeitenabrufFehlgeschlagen $e) {
            $this->logger->info('Originalanzeige auf {host} nicht abgerufen: {fehler}', ['host' => HttpUrl::host($url), 'fehler' => $e->getMessage()]);
            $jetzt = $this->uhr->now();
            $this->speichern($anzeige, $bisher, new Originalanzeige(
                $url, $jetzt, Abrufergebnis::Fehlgeschlagen, new Adressergebnis([], false),
                voruebergehend: $e->voruebergehend,
                wiederholung: $e->voruebergehend ? $wiederholung->nachAusfall($jetzt) : $wiederholung->ohneAusfall(),
            ));

            return Abrufausgang::Fehlgeschlagen;
        }

        $formular = 'text/plain' !== $seite->inhaltstyp && Bewerbungsformular::inHtml($seite->inhalt, $seite->zeichensatz);
        $adressen = $this->suche->imAdresstext(Adresstext::aus($seite))->ausOriginalanzeige($formular ? $url : null);
        // Auf einem Jobportal zählen Adressen des Portals nie (#365, K7): Die KI sieht sie nicht, gespeichert werden sie nicht
        $portal = Firmenwebseite::jobportal($url);
        $originalanzeige = new Originalanzeige($url, $this->uhr->now(), Abrufergebnis::Gelesen, null === $portal ? $adressen : $adressen->ohneDomain($portal), wiederholung: $wiederholung->ohneAusfall());
        // Schließt die Anzeige Mail aus, gilt aus der Originalanzeige ohnehin keine Adresse: keine Auswahl, kein LLM-Call
        if (Textlesestand::MailAusgeschlossen !== $textlesung) {
            $originalanzeige = $originalanzeige->mitAuswahl($this->wahl->waehlen($sichtung, $originalanzeige));
        }
        $this->speichern($anzeige, $bisher, $originalanzeige);

        return Abrufausgang::Gelesen;
    }

    /**
     * Vor jeder Anfrage, auch vor jedem Ziel einer Weiterleitung: Host nicht gesperrt, robots.txt erlaubt (holt sie bei
     * Bedarf, gedrosselt), dann die Drossel für diesen Host. Die Wartezeit zählt nicht zu den 10 s des Abrufs.
     */
    private function zielPruefen(string $ziel): bool
    {
        if (!Originalanzeigenlink::istErlaubt($ziel) || !$this->robots->erlaubt($ziel)) {
            return false;
        }
        $this->drossel->warten(HttpUrl::host($ziel));

        return true;
    }

    /**
     * Speichert das Ergebnis. Nach einem weiteren Abruf (#366, Regel 6): Scheiterte er, obwohl der bisherige gelesen war,
     * bleibt das bisherige mit den weiteren Versuchen. Steht die Auswahl der KI noch aus, bleibt das bisherige sichtbar,
     * bis sie da ist; scheitert sie, bleibt es bestehen (Originalanzeige::wiederholtVon(), mitAuswahl()).
     */
    private function speichern(Anzeige $anzeige, ?Originalanzeige $bisher, Originalanzeige $neu): void
    {
        if (null === $bisher) {
            $this->ablage->speichern($anzeige, $neu);

            return;
        }
        if (Abrufergebnis::Gelesen === $bisher->ergebnis && Abrufergebnis::Gelesen !== $neu->ergebnis) {
            $this->ablage->aktualisieren($anzeige, $bisher->ohneErneutWunsch()->mitWiederholung($neu->wiederholung));

            return;
        }
        $this->ablage->aktualisieren($anzeige, $neu->wiederholtVon($bisher));
    }
}
