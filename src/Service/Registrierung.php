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
 * überhaupt registrieren kann. Ist ein Setup-Token konfiguriert, verlangt die erste
 * Registrierung dieses Token; ab dem zweiten Nutzer spielt es keine Rolle mehr.
 */
final readonly class Registrierung
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private JobsuchenderRepository $jobsuchenderRepository,
        private EinstellungRepository $einstellungRepository,
        private UserPasswordHasherInterface $passwordHasher,
        private ClockInterface $clock,
        private SetupToken $setupToken,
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
     * Ob die Registrierung jetzt das Setup-Token verlangt: Es ist konfiguriert und es gibt
     * noch keinen Jobsuchenden.
     */
    public function verlangtSetupToken(): bool
    {
        return $this->setupToken->istGesetzt() && 0 === $this->jobsuchenderRepository->count();
    }

    /**
     * Das Passwort muss vorher gegen PasswortRegeln geprüft sein.
     *
     * @throws RegistrierungGeschlossen
     * @throws SetupTokenFalsch
     * @throws EmailBereitsRegistriert
     */
    public function registrieren(string $email, string $klartextPasswort, ?string $setupToken = null): Jobsuchender
    {
        return $this->entityManager->wrapInTransaction(function () use ($email, $klartextPasswort, $setupToken): Jobsuchender {
            // Sperre bis zum Ende der Transaktion: Zwei gleichzeitige erste Registrierungen
            // dürfen nicht beide Admin werden, und ein Schließen der Registrierung gilt sofort.
            $this->entityManager->getConnection()->executeStatement('LOCK TABLE jobsuchender IN SHARE ROW EXCLUSIVE MODE');

            if (!$this->istOffen()) {
                throw new RegistrierungGeschlossen();
            }

            $istErster = 0 === $this->jobsuchenderRepository->count();

            if ($istErster && $this->setupToken->istGesetzt() && !$this->setupToken->passt($setupToken)) {
                throw new SetupTokenFalsch();
            }

            if (null !== $this->jobsuchenderRepository->findeMitEmail($email)) {
                throw new EmailBereitsRegistriert();
            }

            $jobsuchender = new Jobsuchender($email, $this->clock->now());
            $jobsuchender->setPasswort($this->passwordHasher->hashPassword($jobsuchender, $klartextPasswort));

            if ($istErster) {
                $jobsuchender->setIstAdmin(true);
                $this->einstellungRepository->setzen(Einstellung::REGISTRIERUNG_OFFEN, '0');
            }

            $this->entityManager->persist($jobsuchender);

            return $jobsuchender;
        });
    }
}
