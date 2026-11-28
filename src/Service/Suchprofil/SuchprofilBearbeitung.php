<?php

declare(strict_types=1);

namespace App\Service\Suchprofil;

use App\Entity\Jobsuchender;
use App\Entity\Suchprofil;
use App\Message\NeuesSichten;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Legt Suchprofile an, ändert, (de)aktiviert und löscht sie. Jede Änderung setzt `geaendertAm` und schickt nach
 * dem Speichern ein neues Sichten für den Jobsuchenden an den Worker (Konzept § 3).
 * Erwartet gültige Angaben (siehe SuchprofilAngaben) und Suchprofile, die dem Jobsuchenden gehören.
 */
final readonly class SuchprofilBearbeitung
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ClockInterface $uhr,
        private MessageBusInterface $bus,
    ) {
    }

    public function anlegen(Jobsuchender $jobsuchender, SuchprofilAngaben $angaben): Suchprofil
    {
        $suchprofil = new Suchprofil($jobsuchender, $this->uhr->now());
        $this->entityManager->persist($suchprofil);

        return $this->aendern($suchprofil, $angaben);
    }

    public function aendern(Suchprofil $suchprofil, SuchprofilAngaben $angaben): Suchprofil
    {
        $suchprofil->aendern($angaben, $this->uhr->now());
        $this->entityManager->flush();
        $this->neuSichten($suchprofil->getJobsuchender());

        return $suchprofil;
    }

    public function umschalten(Suchprofil $suchprofil): void
    {
        $suchprofil->aktivSetzen(!$suchprofil->istAktiv(), $this->uhr->now());
        $this->entityManager->flush();
        $this->neuSichten($suchprofil->getJobsuchender());
    }

    public function loeschen(Suchprofil $suchprofil): void
    {
        $jobsuchender = $suchprofil->getJobsuchender();
        $this->entityManager->remove($suchprofil);
        $this->entityManager->flush();
        $this->neuSichten($jobsuchender);
    }

    private function neuSichten(Jobsuchender $jobsuchender): void
    {
        $this->bus->dispatch(new NeuesSichten($jobsuchender->getId() ?? throw new \LogicException('Nur gespeicherte Jobsuchende können sichten.')));
    }
}
