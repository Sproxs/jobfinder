<?php

declare(strict_types=1);

namespace App\Service\Zuordnung;

use App\Entity\Anzeige;
use App\Entity\Arbeitsmodell;
use App\Entity\Stelle;
use App\Repository\AnzeigeRepository;
use App\Repository\StelleRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Ordnet eine normalisierte Anzeige einer Stelle zu oder legt eine neue an (Konzept § 4.4,
 * Punkte 1, 2 und 4). Unabhängig von der Quelle. Speichert sofort, damit die nächste Anzeige
 * derselben Stelle im selben Lauf die Stelle schon findet.
 *
 * Eine manuelle Anzeige (NormalisierteAnzeige::$hinzugefuegtVon) wird genauso über den Fingerprint zugeordnet, ist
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
    ) {
    }

    public function zuordnen(NormalisierteAnzeige $neu): Zuordnungsergebnis
    {
        $jetzt = $this->uhr->now();

        // Punkt 1: gleiche Quelle + externe ID → bestehende Anzeige aktualisieren
        $anzeige = $this->anzeigen->findOneBy(['quelle' => $neu->quelle, 'externeId' => $neu->externeId]);
        if ($anzeige instanceof Anzeige) {
            $this->anzeigeAktualisieren($anzeige, $neu, $jetzt);
            $stelleGeaendert = $anzeige->istManuell()
                ? $this->manuelleAnzeigeUebernehmen($anzeige, $neu)
                : $this->stelleAktualisieren($anzeige->getStelle(), $neu, $jetzt);
            $this->entityManager->flush();

            return new Zuordnungsergebnis($anzeige, ZuordnungsArt::AnzeigeAktualisiert, $stelleGeaendert);
        }

        // Punkt 2: gleicher Fingerprint, zuletzt vor höchstens 90 Tagen gesehen → zuordnen, sonst neue Stelle.
        // „Zuletzt gesehen“ zählt nur für Anzeigen anderer Quellen; für eine manuelle Anzeige zählen zusätzlich
        // die eigenen manuellen Anzeigen ihres Jobsuchenden, nie die anderer.
        $fingerprint = (new Normalisierung())->fingerprint($neu->firma, $neu->titel);
        $stelle = $this->stellen->zuletztGeseheneMitFingerprint(
            $fingerprint,
            $jetzt->modify(\sprintf('-%d days', self::TAGE_WIEDERVEROEFFENTLICHUNG)),
            $neu->hinzugefuegtVon,
        );
        $art = ZuordnungsArt::StelleZugeordnet;
        $manuell = null !== $neu->hinzugefuegtVon;
        if (!$stelle instanceof Stelle) {
            $stelle = new Stelle($neu->firma, $neu->titel, $jetzt);
            if ($manuell) {
                // Nur eine manuelle Anzeige: Für alle anderen ist die Stelle nicht ausgeschrieben (B2, B4).
                $stelle->alsNichtMehrAusgeschriebenMarkieren($jetzt);
            }
            $this->entityManager->persist($stelle);
            $art = ZuordnungsArt::NeueStelle;
        } elseif (!$manuell && !$stelle->hatAnzeigeAndererQuelle()) {
            // Bisher nur manuelle Anzeigen: Firma und Titel kommen für alle von der ersten Anzeige einer anderen
            // Quelle. Der Fingerprint bleibt derselbe, über ihn wurde die Stelle gefunden.
            $stelle->firmaUndTitelSetzen($neu->firma, $neu->titel);
        }

        $anzeige = new Anzeige($stelle, $neu->quelle, $neu->externeId, $jetzt, $neu->hinzugefuegtVon);
        $this->anzeigeAktualisieren($anzeige, $neu, $jetzt);
        $this->entityManager->persist($anzeige);
        if ($manuell) {
            $this->manuelleAnzeigeUebernehmen($anzeige, $neu);
        } else {
            $this->stelleAktualisieren($stelle, $neu, $jetzt);
        }
        $this->entityManager->flush();

        // Neue Stelle oder neue Anzeige an einer bestehenden: Die Stelle hat sich in jedem Fall geändert.
        return new Zuordnungsergebnis($anzeige, $art, true);
    }

    private function anzeigeAktualisieren(Anzeige $anzeige, NormalisierteAnzeige $neu, \DateTimeImmutable $jetzt): void
    {
        $anzeige->setUrl($neu->url ?? $anzeige->getUrl());
        $anzeige->setVeroeffentlichtAm($neu->veroeffentlichtAm ?? $anzeige->getVeroeffentlichtAm());
        // Oberste Ebene ersetzen: Was die neue Antwort nicht enthält (z. B. die BA-Details), bleibt
        $anzeige->setRohdaten(array_replace($anzeige->getRohdaten(), $neu->rohdaten));
        $anzeige->gesehen($jetzt);
    }

    /**
     * Die Angaben einer manuellen Anzeige gelten nur für den, der sie hinzugefügt hat (§ 4.4): Firma, Titel und
     * Beschreibung stehen an der Anzeige, ihre Orte hängen an ihr. An der Stelle ändert sich für alle anderen nichts,
     * weder „nicht mehr ausgeschrieben“ noch `zuletzt_gesehen`: Sonst hielte eine private Anzeige die Stelle im
     * 90-Tage-Fenster der Zuordnung für alle frisch (Punkt 2).
     *
     * @return bool ob sich für ihren Jobsuchenden etwas geändert hat, das fürs Sichten zählt
     */
    private function manuelleAnzeigeUebernehmen(Anzeige $anzeige, NormalisierteAnzeige $neu): bool
    {
        $stelle = $anzeige->getStelle();
        $geaendert = [$anzeige->getFirma(), $anzeige->getTitel(), $anzeige->getBeschreibung()] !== [$neu->firma, $neu->titel, $neu->beschreibung];
        $anzeige->eigeneAngabenSetzen($neu->firma, $neu->titel, $neu->beschreibung);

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

        foreach ($neu->orte as $ort) {
            $geaendert = $stelle->ortErgaenzen($ort->label, $ort->plz, $ort->lat, $ort->lon) || $geaendert;
        }

        if (null === $stelle->getBeschreibung() && null !== $neu->beschreibung) {
            $stelle->setBeschreibung($neu->beschreibung, $jetzt);
            $geaendert = true;
        }
        if (null === $stelle->getBranche() && null !== $neu->branche) {
            $stelle->setBranche($neu->branche);
            $geaendert = true;
        }
        if (Arbeitsmodell::Unbekannt === $stelle->getArbeitsmodell() && Arbeitsmodell::Unbekannt !== $neu->arbeitsmodell) {
            $stelle->setArbeitsmodell($neu->arbeitsmodell);
            $geaendert = true;
        }
        if (null === $stelle->getGehaltMin() && null === $stelle->getGehaltMax() && (null !== $neu->gehaltMin || null !== $neu->gehaltMax)) {
            $stelle->setGehalt($neu->gehaltMin, $neu->gehaltMax, $neu->gehaltHochgerechnet);
            $geaendert = true;
        }
        $vermittlerstelle = true === $neu->istVermittlerstelle ? true : ($stelle->istVermittlerstelle() ?? $neu->istVermittlerstelle);
        if ($vermittlerstelle !== $stelle->istVermittlerstelle()) {
            $stelle->setIstVermittlerstelle($vermittlerstelle);
            $geaendert = true;
        }

        return $geaendert;
    }
}
