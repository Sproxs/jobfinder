<?php

declare(strict_types=1);

namespace App\Service\Suchprofil;

use App\Entity\Jobsuchender;
use App\Entity\Suchprofil;
use App\Service\Geocoding\Geocoder;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Legt Suchprofile an, ändert, (de)aktiviert und löscht sie. Jede Änderung setzt `geaendertAm`.
 * Erwartet gültige Angaben (siehe SuchprofilAngaben) und Suchprofile, die dem Jobsuchenden gehören.
 */
final readonly class SuchprofilBearbeitung
{
    public function __construct(
        private Geocoder $geocoder,
        private EntityManagerInterface $entityManager,
        private ClockInterface $uhr,
    ) {
    }

    public function anlegen(Jobsuchender $jobsuchender, SuchprofilAngaben $angaben): SuchprofilGespeichert
    {
        $suchprofil = new Suchprofil($jobsuchender, $this->uhr->now());
        $this->entityManager->persist($suchprofil);

        return $this->aendern($suchprofil, $angaben);
    }

    public function aendern(Suchprofil $suchprofil, SuchprofilAngaben $angaben): SuchprofilGespeichert
    {
        $ortLabel = $angaben->ortLabel();
        $lat = null;
        $lon = null;
        $ortFehler = false;

        if (null !== $ortLabel && $ortLabel === $suchprofil->getOrtLabel() && $suchprofil->istOrtBekannt()) {
            // Unveränderter, bekannter Ort: keine Anfrage, damit ein Ausfall die Koordinaten nicht löscht.
            $lat = $suchprofil->getOrtLat();
            $lon = $suchprofil->getOrtLon();
        } elseif (null !== $ortLabel) {
            $ergebnis = $this->geocoder->geocode($ortLabel);
            $lat = $ergebnis->lat;
            $lon = $ergebnis->lon;
            $ortFehler = $ergebnis->istFehler;
        }

        $suchprofil->aendern($angaben, $lat, $lon, $this->uhr->now());
        $this->entityManager->flush();

        return new SuchprofilGespeichert($suchprofil, $ortFehler);
    }

    public function umschalten(Suchprofil $suchprofil): void
    {
        $suchprofil->aktivSetzen(!$suchprofil->istAktiv(), $this->uhr->now());
        $this->entityManager->flush();
    }

    public function loeschen(Suchprofil $suchprofil): void
    {
        $this->entityManager->remove($suchprofil);
        $this->entityManager->flush();
    }
}
