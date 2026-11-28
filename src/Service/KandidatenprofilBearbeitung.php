<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Jobsuchender;
use App\Entity\Kandidatenprofil;
use App\Message\NeuesSichten;
use App\Repository\KandidatenprofilRepository;
use App\Service\Geocoding\Geocoder;
use App\Service\Geocoding\Geocodierung;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Lädt und speichert das Kandidatenprofil eines Jobsuchenden samt Wohnort.
 * Der Wohnort wird bei jedem Speichern über den Geocoder aufgelöst (dank Ortscache meist ohne Anfrage).
 * Ändert er sich (Label oder Koordinaten), geht nach dem Speichern ein neues Sichten an den Worker (Konzept § 3).
 */
final readonly class KandidatenprofilBearbeitung
{
    public function __construct(
        private KandidatenprofilRepository $kandidatenprofile,
        private Geocoder $geocoder,
        private EntityManagerInterface $entityManager,
        private ClockInterface $uhr,
        private MessageBusInterface $bus,
    ) {
    }

    /**
     * Null, solange der Jobsuchende noch kein Kandidatenprofil gespeichert hat.
     */
    public function laden(Jobsuchender $jobsuchender): ?Kandidatenprofil
    {
        return $this->kandidatenprofile->vonJobsuchendem($jobsuchender);
    }

    public function speichern(Jobsuchender $jobsuchender, string $lebenslauf, string $prioritaeten, string $wohnort): KandidatenprofilGespeichert
    {
        $jetzt = $this->uhr->now();

        $profil = $this->laden($jobsuchender);
        if (null === $profil) {
            $this->entityManager->persist(new Kandidatenprofil($jobsuchender, $lebenslauf, $prioritaeten, $jetzt));
        } else {
            $profil->aendern($lebenslauf, $prioritaeten, $jetzt);
        }

        $vorher = [$jobsuchender->getWohnortLabel(), $jobsuchender->getWohnortLat(), $jobsuchender->getWohnortLon()];
        $ergebnis = $this->wohnortSetzen($jobsuchender, $wohnort);
        $geaendert = $vorher !== [$jobsuchender->getWohnortLabel(), $jobsuchender->getWohnortLat(), $jobsuchender->getWohnortLon()];
        $this->entityManager->flush();

        if ($geaendert) {
            $this->bus->dispatch(new NeuesSichten($jobsuchender->getId() ?? throw new \LogicException('Nur gespeicherte Jobsuchende können sichten.')));
        }

        return new KandidatenprofilGespeichert($ergebnis, $geaendert);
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
