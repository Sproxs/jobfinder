<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Jobsuchender;
use App\Entity\Kandidatenprofil;
use App\Repository\KandidatenprofilRepository;
use App\Service\Geocoding\Geocoder;
use App\Service\Geocoding\Geocodierung;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Lädt und speichert das Kandidatenprofil eines Jobsuchenden samt Wohnort.
 * Der Wohnort wird bei jedem Speichern über den Geocoder aufgelöst (dank Ortscache meist ohne Anfrage).
 */
final readonly class KandidatenprofilBearbeitung
{
    public function __construct(
        private KandidatenprofilRepository $kandidatenprofile,
        private Geocoder $geocoder,
        private EntityManagerInterface $entityManager,
        private ClockInterface $uhr,
    ) {
    }

    /**
     * Null, solange der Jobsuchende noch kein Kandidatenprofil gespeichert hat.
     */
    public function laden(Jobsuchender $jobsuchender): ?Kandidatenprofil
    {
        return $this->kandidatenprofile->vonJobsuchendem($jobsuchender);
    }

    /**
     * @return Geocodierung|null Ergebnis für den Wohnort; null, wenn kein Wohnort angegeben ist
     */
    public function speichern(Jobsuchender $jobsuchender, string $lebenslauf, string $prioritaeten, string $wohnort): ?Geocodierung
    {
        $jetzt = $this->uhr->now();

        $profil = $this->laden($jobsuchender);
        if (null === $profil) {
            $this->entityManager->persist(new Kandidatenprofil($jobsuchender, $lebenslauf, $prioritaeten, $jetzt));
        } else {
            $profil->aendern($lebenslauf, $prioritaeten, $jetzt);
        }

        $ergebnis = $this->wohnortSetzen($jobsuchender, $wohnort);
        $this->entityManager->flush();

        return $ergebnis;
    }

    /**
     * Ersetzt nur den Lebenslauf, z. B. durch den Text aus einem PDF. Prioritäten und Wohnort bleiben.
     */
    public function lebenslaufErsetzen(Jobsuchender $jobsuchender, string $lebenslauf): void
    {
        $jetzt = $this->uhr->now();

        $profil = $this->laden($jobsuchender);
        if (null === $profil) {
            $this->entityManager->persist(new Kandidatenprofil($jobsuchender, $lebenslauf, '', $jetzt));
        } else {
            $profil->aendern($lebenslauf, $profil->getPrioritaeten(), $jetzt);
        }

        $this->entityManager->flush();
    }

    private function wohnortSetzen(Jobsuchender $jobsuchender, string $wohnort): ?Geocodierung
    {
        $label = trim((string) preg_replace('/\s+/u', ' ', $wohnort));
        if ('' === $label) {
            $jobsuchender->setWohnort(null, null, null);

            return null;
        }

        $ergebnis = $this->geocoder->geocode($label);
        $jobsuchender->setWohnort($label, $ergebnis->lat, $ergebnis->lon);

        return $ergebnis;
    }
}
