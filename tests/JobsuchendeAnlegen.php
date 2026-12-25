<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Entity\Suchprofil;
use App\Service\Sichtung\Sichtungsergebnis;
use App\Service\Suchprofil\SuchprofilAngaben;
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

    /**
     * Legt ein Suchprofil direkt in der Datenbank an, ohne neues Sichten; Standard aktiv und mit Häkchen „Treffer in
     * die Tagesmail“ (#268).
     */
    protected function suchprofilDirektAnlegen(Jobsuchender $jobsuchender, string $name = 'PHP', bool $aktiv = true, bool $inTagesmail = true): Suchprofil
    {
        $angaben = new SuchprofilAngaben();
        $angaben->name = $name;
        $angaben->aktiv = $aktiv;
        $angaben->inTagesmail = $inTagesmail;
        $angaben->keywords = ['PHP'];
        $angaben->umkreisKm = 30;
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        // Nach einer Anfrage im Test kann der EntityManager den Jobsuchenden nicht mehr kennen.
        $jobsuchender = $entityManager->contains($jobsuchender) ? $jobsuchender : $entityManager->find(Jobsuchender::class, $jobsuchender->getId()) ?? $jobsuchender;
        $suchprofil = new Suchprofil($jobsuchender, new \DateTimeImmutable());
        $suchprofil->aendern($angaben, new \DateTimeImmutable());

        $entityManager->persist($suchprofil);
        $entityManager->flush();

        return $suchprofil;
    }

    /**
     * ID des Suchprofils „Standard“ des Jobsuchenden (aktiv, mit Häkchen „Treffer in die Tagesmail“), bei Bedarf
     * angelegt: für Treffer, die in Tests ein Suchprofil bestanden haben sollen.
     */
    protected function standardSuchprofilId(Jobsuchender $jobsuchender): int
    {
        $vorhanden = self::getContainer()->get(EntityManagerInterface::class)->getRepository(Suchprofil::class)
            ->findOneBy(['jobsuchender' => $jobsuchender, 'name' => 'Standard']);

        return (int) ($vorhanden ?? $this->suchprofilDirektAnlegen($jobsuchender, 'Standard'))->getId();
    }

    /**
     * Lässt den Treffer nur noch ein Suchprofil bestehen, das von der Tagesmail ausgenommen ist (#268).
     */
    protected function nurAusgenommenesSuchprofil(Sichtung $sichtung): void
    {
        $ausgenommen = $this->suchprofilDirektAnlegen($sichtung->getJobsuchender(), 'Ausgenommen '.bin2hex(random_bytes(3)), inTagesmail: false);
        $sichtung->ergebnisUebernehmen(new Sichtungsergebnis([(int) $ausgenommen->getId()], [], $sichtung->getEntfernungKm()), $sichtung->getGesichtetAm());
        self::getContainer()->get(EntityManagerInterface::class)->flush();
    }
}
