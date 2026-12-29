<?php

declare(strict_types=1);

namespace App\Service\Zuordnung;

use App\Entity\Anzeige;
use App\Entity\Arbeitsmodell;
use App\Entity\Stelle;
use App\Repository\AnzeigeRepository;
use App\Repository\StelleRepository;
use App\Service\Bewerbungsadresse\Bewerbungsadressenablage;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Ordnet eine normalisierte Anzeige einer Stelle zu oder legt eine neue an (Konzept § 4.4,
 * Punkte 1, 2 und 4). Unabhängig von der Quelle. Speichert sofort, damit die nächste Anzeige
 * derselben Stelle im selben Lauf die Stelle schon findet.
 *
 * Eine private Anzeige (manuell oder aus einer Mail, NormalisierteAnzeige::$hinzugefuegtVon) wird genauso über den Fingerprint zugeordnet, ist
 * aber privat (ADR 0007, E6): Ihre Angaben bleiben an der Anzeige und ihre Orte hängen an ihr, statt die Stelle für
 * alle zu füllen, und sie macht die Stelle für andere nicht (wieder) ausgeschrieben (§ 4.4 Punkt 4, B2).
 */
final readonly class Zuordnung
{
    /** Bis zu so vielen Tagen nach dem letzten Sehen gilt eine Stelle mit gleichem Fingerprint als dieselbe */
    public const int TAGE_WIEDERVEROEFFENTLICHUNG = 90;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private AnzeigeRepository $anzeigen,
        private StelleRepository $stellen,
        private ClockInterface $uhr,
        private Bewerbungsadressenablage $bewerbungsadressen,
    ) {
    }

    public function zuordnen(NormalisierteAnzeige $neu): Zuordnungsergebnis
    {
        $jetzt = $this->uhr->now();

        // Punkt 1: gleiche Quelle + externe ID → bestehende Anzeige aktualisieren
        $anzeige = $this->anzeigen->findOneBy(['quelle' => $neu->quelle, 'externeId' => $neu->externeId]);
        if ($anzeige instanceof Anzeige) {
            $this->anzeigeAktualisieren($anzeige, $neu, $jetzt);
            $stelleGeaendert = $anzeige->istPrivat()
                ? $this->privateAnzeigeUebernehmen($anzeige, $neu)
                : $this->stelleAktualisieren($anzeige->getStelle(), $neu, $jetzt);
            $this->entityManager->flush();

            return new Zuordnungsergebnis($anzeige, ZuordnungsArt::AnzeigeAktualisiert, $stelleGeaendert);
        }

        // Punkt 2: gleicher Fingerprint, zuletzt vor höchstens 90 Tagen gesehen → zuordnen, sonst neue Stelle.
        // Ein abgeschnittener Titel aus einer Mail sucht stattdessen nach dem Titelanfang (#252).
        // „Zuletzt gesehen“ zählt nur für Anzeigen anderer Quellen; für eine manuelle Anzeige zählen zusätzlich
        // die eigenen manuellen Anzeigen ihres Jobsuchenden, nie die anderer.
        $seit = $jetzt->modify(\sprintf('-%d days', self::TAGE_WIEDERVEROEFFENTLICHUNG));
        $stelle = self::istAbgeschnitten($neu)
            ? $this->einzigeMitTitelanfang($neu, $seit)
            : $this->stellen->zuletztGeseheneMitFingerprint((new Normalisierung())->fingerprint($neu->firma, $neu->titel), $seit, $neu->hinzugefuegtVon);
        $art = ZuordnungsArt::StelleZugeordnet;
        $privat = null !== $neu->hinzugefuegtVon;
        if (!$stelle instanceof Stelle) {
            $stelle = new Stelle($neu->firma, $neu->titel, $jetzt);
            if ($privat) {
                // Nur eine private Anzeige: Für alle anderen ist die Stelle nicht ausgeschrieben (B2, B4).
                $stelle->alsNichtMehrAusgeschriebenMarkieren($jetzt);
            }
            $this->entityManager->persist($stelle);
            $art = ZuordnungsArt::NeueStelle;
        } elseif (!$privat && !$stelle->hatAnzeigeAndererQuelle()) {
            // Bisher nur private Anzeigen: Firma und Titel kommen für alle von der ersten Anzeige einer anderen
            // Quelle. Der Fingerprint bleibt derselbe, über ihn wurde die Stelle gefunden.
            $stelle->firmaUndTitelSetzen($neu->firma, $neu->titel);
        }

        $anzeige = new Anzeige($stelle, $neu->quelle, $neu->externeId, $jetzt, $neu->hinzugefuegtVon);
        $this->anzeigeAktualisieren($anzeige, $neu, $jetzt);
        $this->entityManager->persist($anzeige);
        if ($privat) {
            $this->privateAnzeigeUebernehmen($anzeige, $neu);
        } else {
            $this->stelleAktualisieren($stelle, $neu, $jetzt);
        }
        $this->entityManager->flush();

        // Neue Stelle oder neue Anzeige an einer bestehenden: Die Stelle hat sich in jedem Fall geändert.
        return new Zuordnungsergebnis($anzeige, $art, true);
    }

    /**
     * Ob der Titel einer Anzeige aus einer Mail abgeschnitten ist („...“ oder „…“ am Ende; StepStone kürzt Titel im
     * Textteil, #252). Für andere Quellen gilt die Regel nicht.
     */
    private static function istAbgeschnitten(NormalisierteAnzeige $neu): bool
    {
        return \in_array($neu->quelle, Anzeige::QUELLEN_AUS_MAILS, true) && 1 === preg_match('/(?:\.{3}|…)\s*$/u', $neu->titel);
    }

    /**
     * Abgeschnittener Titel (§ 4.4 Punkt 2, vom PO am 24.12.2026 entschieden): die Stelle derselben Firma, deren
     * Titel genauso beginnt, mit demselben 90-Tage-Fenster wie beim Fingerprint, wenn es genau eine gibt; sonst null
     * (eine eigene Stelle entsteht). Verglichen wird normalisiert; „...“ und eine abgeschnittene offene Klammer am Ende
     * fallen dabei weg.
     */
    private function einzigeMitTitelanfang(NormalisierteAnzeige $neu, \DateTimeImmutable $seit): ?Stelle
    {
        $normalisierung = new Normalisierung();
        $kandidaten = $this->stellen->mitTitelanfang($normalisierung->firma($neu->firma), $normalisierung->titel($neu->titel), $seit, $neu->hinzugefuegtVon);

        return 1 === \count($kandidaten) ? $kandidaten[0] : null;
    }

    private function anzeigeAktualisieren(Anzeige $anzeige, NormalisierteAnzeige $neu, \DateTimeImmutable $jetzt): void
    {
        $anzeige->setUrl($neu->url ?? $anzeige->getUrl());
        if (null !== $neu->originalLinkVerschluesselt) {
            // Vor dem Speichern, im selben flush wie die Anzeige: Sie steht nie ohne ihren Link in der Datenbank.
            $anzeige->originalLinkSetzen($neu->originalLinkVerschluesselt);
        }
        $anzeige->setVeroeffentlichtAm($neu->veroeffentlichtAm ?? $anzeige->getVeroeffentlichtAm());
        // Oberste Ebene ersetzen: Was die neue Antwort nicht enthält (z. B. die BA-Details), bleibt
        $anzeige->setRohdaten(array_replace($anzeige->getRohdaten(), $neu->rohdaten));
        $anzeige->gesehen($jetzt);
        // Bewerbungsadressen im Text der Anzeige (#299): Eine private Anzeige liefert ihren Text jedes Mal (null = keiner);
        // eine öffentliche ohne Text (bei der BA eine bekannte Anzeige ohne neue Details) behält die gespeicherten.
        if ($anzeige->istPrivat() || null !== $neu->beschreibung) {
            $this->bewerbungsadressen->anAnzeige($anzeige, $neu->beschreibung);
        }
    }

    /**
     * Die Angaben einer privaten Anzeige (manuell oder aus einer Mail) gelten nur für ihren Jobsuchenden (§ 4.4): Firma, Titel,
     * Beschreibung und Arbeitsmodell (#293) stehen an der Anzeige, ihre Orte hängen an ihr. An der Stelle ändert sich für alle anderen nichts,
     * weder „nicht mehr ausgeschrieben“ noch `zuletzt_gesehen`: Sonst hielte eine private Anzeige die Stelle im
     * 90-Tage-Fenster der Zuordnung für alle frisch (Punkt 2).
     *
     * @return bool ob sich für ihren Jobsuchenden etwas geändert hat, das fürs Sichten zählt
     */
    private function privateAnzeigeUebernehmen(Anzeige $anzeige, NormalisierteAnzeige $neu): bool
    {
        $stelle = $anzeige->getStelle();
        $geaendert = [$anzeige->getFirma(), $anzeige->getTitel(), $anzeige->getBeschreibung()] !== [$neu->firma, $neu->titel, $neu->beschreibung];
        $anzeige->eigeneAngabenSetzen($neu->firma, $neu->titel, $neu->beschreibung);
        // Ein unbekanntes Arbeitsmodell lässt das bekannte stehen: LinkedIn nennt es nicht in jeder Mail (#293).
        if (Arbeitsmodell::Unbekannt !== $neu->arbeitsmodell && $anzeige->getArbeitsmodell() !== $neu->arbeitsmodell) {
            $anzeige->arbeitsmodellSetzen($neu->arbeitsmodell);
            $geaendert = true;
        }

        foreach ($neu->orte as $ort) {
            $geaendert = $stelle->ortErgaenzen($ort->label, $ort->plz, $ort->lat, $ort->lon, $anzeige) || $geaendert;
        }

        return $geaendert;
    }

    /**
     * Orte ergänzen, unbekannte Angaben der Stelle aus der Anzeige füllen; bekannte bleiben.
     * Ausnahme: Ist eine Anzeige laut Quelle eine Vermittlerstelle, ist es die Stelle auch.
     *
     * @return bool ob sich an der Stelle etwas geändert hat, das fürs Sichten zählt: wieder ausgeschrieben,
     *              Ort ergänzt oder Angabe ergänzt (`zuletzt_gesehen` allein zählt nicht)
     */
    private function stelleAktualisieren(Stelle $stelle, NormalisierteAnzeige $neu, \DateTimeImmutable $jetzt): bool
    {
        $geaendert = null !== $stelle->getNichtMehrAusgeschriebenSeit();
        $stelle->gesehen($jetzt);

        return AngabenErgaenzen::aus($stelle, $neu, $jetzt) || $geaendert;
    }
}
