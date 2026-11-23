<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Einstellung;
use App\Entity\Jobsuchender;
use App\Repository\EinstellungRepository;
use App\Repository\JobsuchenderRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Registrierung neuer Jobsuchender und der Admin-Schalter „Registrierung offen/zu“
 * (Konzept § 4.1).
 *
 * Der erste registrierte Jobsuchende wird Admin, danach schließt sich die Registrierung.
 * Fehlt die Einstellung noch, ist die Registrierung offen, damit sich der erste Nutzer
 * überhaupt registrieren kann.
 */
final readonly class Registrierung
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private JobsuchenderRepository $jobsuchenderRepository,
        private EinstellungRepository $einstellungRepository,
        private UserPasswordHasherInterface $passwordHasher,
        private ClockInterface $clock,
    ) {
    }

    public function istOffen(): bool
    {
        return '0' !== $this->einstellungRepository->wert(Einstellung::REGISTRIERUNG_OFFEN);
    }

    public function oeffnen(): void
    {
        $this->einstellungRepository->setzen(Einstellung::REGISTRIERUNG_OFFEN, '1');
        $this->entityManager->flush();
    }

    public function schliessen(): void
    {
        $this->einstellungRepository->setzen(Einstellung::REGISTRIERUNG_OFFEN, '0');
        $this->entityManager->flush();
    }

    /**
     * Das Passwort muss vorher gegen PasswortRegeln geprüft sein.
     *
     * @throws RegistrierungGeschlossen
     * @throws EmailBereitsRegistriert
     */
    public function registrieren(string $email, string $klartextPasswort): Jobsuchender
    {
        return $this->entityManager->wrapInTransaction(function () use ($email, $klartextPasswort): Jobsuchender {
            // Sperre bis zum Ende der Transaktion: Zwei gleichzeitige erste Registrierungen
            // dürfen nicht beide Admin werden, und ein Schließen der Registrierung gilt sofort.
            $this->entityManager->getConnection()->executeStatement('LOCK TABLE jobsuchender IN SHARE ROW EXCLUSIVE MODE');

            if (!$this->istOffen()) {
                throw new RegistrierungGeschlossen();
            }

            if (null !== $this->jobsuchenderRepository->findeMitEmail($email)) {
                throw new EmailBereitsRegistriert();
            }

            $jobsuchender = new Jobsuchender($email, $this->clock->now());
            $jobsuchender->setPasswort($this->passwordHasher->hashPassword($jobsuchender, $klartextPasswort));

            if (0 === $this->jobsuchenderRepository->count()) {
                $jobsuchender->setIstAdmin(true);
                $this->einstellungRepository->setzen(Einstellung::REGISTRIERUNG_OFFEN, '0');
            }

            $this->entityManager->persist($jobsuchender);

            return $jobsuchender;
        });
    }
}
