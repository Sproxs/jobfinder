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
            $this->stelleAktualisieren($anzeige->getStelle(), $neu, $jetzt);
            $this->entityManager->flush();

            return new Zuordnungsergebnis($anzeige, ZuordnungsArt::AnzeigeAktualisiert);
        }

        // Punkt 2: gleicher Fingerprint, zuletzt vor höchstens 90 Tagen gesehen → zuordnen, sonst neue Stelle
        $fingerprint = (new Normalisierung())->fingerprint($neu->firma, $neu->titel);
        $stelle = $this->stellen->zuletztGeseheneMitFingerprint(
            $fingerprint,
            $jetzt->modify(\sprintf('-%d days', self::TAGE_WIEDERVEROEFFENTLICHUNG)),
        );
        $art = ZuordnungsArt::StelleZugeordnet;
        if (!$stelle instanceof Stelle) {
            $stelle = new Stelle($neu->firma, $neu->titel, $jetzt);
            $this->entityManager->persist($stelle);
            $art = ZuordnungsArt::NeueStelle;
        }

        $anzeige = new Anzeige($stelle, $neu->quelle, $neu->externeId, $jetzt);
        $this->anzeigeAktualisieren($anzeige, $neu, $jetzt);
        $this->entityManager->persist($anzeige);
        $this->stelleAktualisieren($stelle, $neu, $jetzt);
        $this->entityManager->flush();

        return new Zuordnungsergebnis($anzeige, $art);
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
     * Orte ergänzen, unbekannte Angaben der Stelle aus der Anzeige füllen; bekannte bleiben.
     * Ausnahme: Ist eine Anzeige laut Quelle eine Vermittlerstelle, ist es die Stelle auch.
     */
    private function stelleAktualisieren(Stelle $stelle, NormalisierteAnzeige $neu, \DateTimeImmutable $jetzt): void
    {
        $stelle->gesehen($jetzt);

        foreach ($neu->orte as $ort) {
            $stelle->ortErgaenzen($ort->label, $ort->plz, $ort->lat, $ort->lon);
        }

        if (null === $stelle->getBeschreibung()) {
            $stelle->setBeschreibung($neu->beschreibung);
        }
        if (null === $stelle->getBranche()) {
            $stelle->setBranche($neu->branche);
        }
        if (Arbeitsmodell::Unbekannt === $stelle->getArbeitsmodell()) {
            $stelle->setArbeitsmodell($neu->arbeitsmodell);
        }
        if (null === $stelle->getGehaltMin() && null === $stelle->getGehaltMax()) {
            $stelle->setGehalt($neu->gehaltMin, $neu->gehaltMax, $neu->gehaltHochgerechnet);
        }
        if (null === $stelle->istVermittlerstelle() || true === $neu->istVermittlerstelle) {
            $stelle->setIstVermittlerstelle($neu->istVermittlerstelle ?? $stelle->istVermittlerstelle());
        }
    }
}
