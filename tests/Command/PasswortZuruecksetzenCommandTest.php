<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Repository\JobsuchenderRepository;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class PasswortZuruecksetzenCommandTest extends KernelTestCase
{
    use JobsuchendeAnlegen;
    use TestzustandZuruecksetzen;

    private const string NEUES_PASSWORT = 'das-neue-passwort';

    private function tester(): CommandTester
    {
        $application = new Application(self::bootKernel());

        return new CommandTester($application->find('jobfinder:passwort-zuruecksetzen'));
    }

    private function passwortGilt(string $email, string $passwort): bool
    {
        $container = self::getContainer();
        $container->get('doctrine')->getManager()->clear();
        $jobsuchender = $container->get(JobsuchenderRepository::class)->findeMitEmail($email);
        self::assertNotNull($jobsuchender);

        return $container->get(UserPasswordHasherInterface::class)->isPasswordValid($jobsuchender, $passwort);
    }

    public function testSetztEinNeuesPasswort(): void
    {
        $this->jobsuchendenAnlegen('nutzer@example.org');
        $tester = $this->tester();
        $tester->setInputs([self::NEUES_PASSWORT, self::NEUES_PASSWORT]);

        $code = $tester->execute(['email' => 'Nutzer@Example.org']);

        self::assertSame(Command::SUCCESS, $code, $tester->getDisplay());
        self::assertTrue($this->passwortGilt('nutzer@example.org', self::NEUES_PASSWORT));
        self::assertFalse($this->passwortGilt('nutzer@example.org', self::TEST_PASSWORT));
    }

    public function testUnbekannteEmailIstEinFehler(): void
    {
        $tester = $this->tester();

        $code = $tester->execute(['email' => 'niemand@example.org']);

        self::assertSame(Command::FAILURE, $code);
        self::assertStringContainsString('Kein Jobsuchender mit der E-Mail niemand@example.org', $tester->getDisplay());
    }

    public function testZuKurzesPasswortWirdNichtGesetzt(): void
    {
        $this->jobsuchendenAnlegen('nutzer@example.org');
        $tester = $this->tester();
        $tester->setInputs(['zu-kurz', 'zu-kurz']);

        $code = $tester->execute(['email' => 'nutzer@example.org']);

        self::assertSame(Command::FAILURE, $code);
        self::assertStringContainsString('mindestens 12 Zeichen', $tester->getDisplay());
        self::assertTrue($this->passwortGilt('nutzer@example.org', self::TEST_PASSWORT));
    }

    public function testAbweichendeWiederholungWirdNichtGesetzt(): void
    {
        $this->jobsuchendenAnlegen('nutzer@example.org');
        $tester = $this->tester();
        $tester->setInputs([self::NEUES_PASSWORT, 'etwas-ganz-anderes']);

        $code = $tester->execute(['email' => 'nutzer@example.org']);

        self::assertSame(Command::FAILURE, $code);
        self::assertStringContainsString('stimmen nicht überein', $tester->getDisplay());
        self::assertTrue($this->passwortGilt('nutzer@example.org', self::TEST_PASSWORT));
    }
}
