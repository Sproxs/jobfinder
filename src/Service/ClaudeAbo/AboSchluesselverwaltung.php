<?php

declare(strict_types=1);

namespace App\Service\ClaudeAbo;

use App\Entity\AboSchluessel;
use App\Entity\Jobsuchender;
use App\Repository\AboSchluesselRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Abo-Schlüssel erzeugen, widerrufen und prüfen (#306, Konzept § 4.12). Ein Schlüssel hat 256 Bit Zufall; gespeichert
 * wird nur seine SHA-256, angezeigt wird er genau einmal beim Erzeugen. Je Konto gilt höchstens einer: ein neuer
 * widerruft den bisherigen.
 */
final readonly class AboSchluesselverwaltung
{
    public function __construct(
        private AboSchluesselRepository $schluessel,
        private EntityManagerInterface $entityManager,
        private ClockInterface $uhr,
    ) {
    }

    public function gueltigerVon(Jobsuchender $jobsuchender): ?AboSchluessel
    {
        return $this->schluessel->gueltigerVon($jobsuchender);
    }

    /**
     * Erzeugt einen neuen Schlüssel und widerruft einen bisherigen.
     *
     * @return string der Schlüssel im Klartext; nur jetzt zu sehen
     */
    public function erzeugen(Jobsuchender $jobsuchender): string
    {
        $jetzt = $this->uhr->now();
        $this->alleWiderrufen($jobsuchender, $jetzt);
        $klartext = AboSchluessel::PRAEFIX.rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $this->entityManager->persist(new AboSchluessel($jobsuchender, AboSchluessel::hashFuer($klartext), $jetzt));
        $this->entityManager->flush();

        return $klartext;
    }

    /**
     * @return bool ob es einen gültigen Schlüssel gab
     */
    public function widerrufen(Jobsuchender $jobsuchender): bool
    {
        $gab = $this->alleWiderrufen($jobsuchender, $this->uhr->now());
        $this->entityManager->flush();

        return $gab;
    }

    /**
     * Der gültige Schlüssel zu diesem Klartext, als genutzt vermerkt; null, wenn es keinen gibt.
     */
    public function anmelden(string $klartext): ?AboSchluessel
    {
        $schluessel = $this->schluessel->gueltigerMit(trim($klartext));
        if (null === $schluessel) {
            return null;
        }
        $schluessel->genutzt($this->uhr->now());
        $this->entityManager->flush();

        return $schluessel;
    }

    private function alleWiderrufen(Jobsuchender $jobsuchender, \DateTimeImmutable $am): bool
    {
        $gab = false;
        while (null !== ($bisher = $this->schluessel->gueltigerVon($jobsuchender))) {
            $bisher->widerrufen($am);
            $this->entityManager->flush();
            $gab = true;
        }

        return $gab;
    }
}
