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
            $stelleGeaendert = $this->stelleAktualisieren($anzeige->getStelle(), $neu, $jetzt);
            $this->entityManager->flush();

            return new Zuordnungsergebnis($anzeige, ZuordnungsArt::AnzeigeAktualisiert, $stelleGeaendert);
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
            $stelle->setBeschreibung($neu->beschreibung);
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
