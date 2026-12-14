<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\Jobsuchender;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Legt Jobsuchende direkt in der Datenbank an, ohne den Weg über die Registrierung, mit bestätigtem und (außer mit
 * `zugelassen: false`, dann wartend, #198) zugelassenem Konto.
 */
trait JobsuchendeAnlegen
{
    protected const string TEST_PASSWORT = 'ein-langes-passwort';

    protected function jobsuchendenAnlegen(string $email, bool $istAdmin = false, string $passwort = self::TEST_PASSWORT, bool $zugelassen = true): Jobsuchender
    {
        $container = self::getContainer();
        $jobsuchender = new Jobsuchender($email, new \DateTimeImmutable());
        $jobsuchender->setIstAdmin($istAdmin);
        $jobsuchender->bestaetigen($jobsuchender->getRegistriertAm());
        if ($zugelassen) {
            $jobsuchender->zulassen($jobsuchender->getRegistriertAm());
        }
        $jobsuchender->setPasswort($container->get(UserPasswordHasherInterface::class)->hashPassword($jobsuchender, $passwort));

        $entityManager = $container->get(EntityManagerInterface::class);
        $entityManager->persist($jobsuchender);
        $entityManager->flush();

        return $jobsuchender;
    }

    /**
     * Setzt den Wohnort wie nach dem Speichern des Kandidatenprofils; ohne Koordinaten gilt er als nicht gefunden.
     */
    protected function wohnortSetzen(Jobsuchender $jobsuchender, ?string $label, ?float $lat = null, ?float $lon = null): void
    {
        $jobsuchender->setWohnort($label, $lat, $lon);
        self::getContainer()->get(EntityManagerInterface::class)->flush();
    }
}
