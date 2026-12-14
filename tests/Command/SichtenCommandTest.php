<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Entity\Suchprofil;
use App\Service\Suchprofil\SuchprofilAngaben;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class SichtenCommandTest extends KernelTestCase
{
    use JobsuchendeAnlegen;
    use TestzustandZuruecksetzen;

    public function testSichtetAlleJobsuchendenUndZeigtDieZaehler(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $bert = $this->jobsuchendenAnlegen('bert@example.org');
        $this->suchprofilAnlegen($anna, ['PHP']);
        $this->suchprofilAnlegen($bert, ['Java']);
        $this->stelleAnlegen('PHP-Entwickler');
        $this->stelleAnlegen('Java-Entwickler');
        $this->stelleAnlegen('Fullstack PHP und Java');
        $befehl = $this->befehl();

        self::assertSame(Command::SUCCESS, $befehl->execute([]));

        $ausgabe = $befehl->getDisplay();
        self::assertMatchesRegularExpression('/anna@example\.org\s+3\s+2\s+0/u', $ausgabe);
        self::assertMatchesRegularExpression('/bert@example\.org\s+3\s+2\s+0/u', $ausgabe);
        self::assertStringContainsString('Sichtungen: 6, neue Treffer: 4, zurückgefallene Treffer: 0', $ausgabe);
        self::assertSame(6, $this->em()->getRepository(Sichtung::class)->count([]));
    }

    public function testZeigtZurueckgefalleneTreffer(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $suchprofil = $this->suchprofilAnlegen($anna, ['PHP']);
        $this->stelleAnlegen('PHP-Entwickler');
        $this->befehl()->execute([]);
        $geladen = $this->em()->find(Suchprofil::class, $suchprofil->getId());
        self::assertInstanceOf(Suchprofil::class, $geladen);
        $geladen->aktivSetzen(false, new \DateTimeImmutable());
        $this->em()->flush();
        $befehl = $this->befehl();

        self::assertSame(Command::SUCCESS, $befehl->execute([]));

        self::assertMatchesRegularExpression('/anna@example\.org\s+1\s+0\s+1/u', $befehl->getDisplay());
        self::assertStringContainsString('Sichtungen: 1, neue Treffer: 0, zurückgefallene Treffer: 1', $befehl->getDisplay());
    }

    public function testMitEmailNurDiesenJobsuchenden(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $bert = $this->jobsuchendenAnlegen('bert@example.org');
        $this->suchprofilAnlegen($anna, ['PHP']);
        $this->suchprofilAnlegen($bert, ['PHP']);
        $this->stelleAnlegen('PHP-Entwickler');
        $befehl = $this->befehl();

        self::assertSame(Command::SUCCESS, $befehl->execute(['--email' => 'Anna@Example.org']));

        self::assertStringContainsString('anna@example.org', $befehl->getDisplay());
        self::assertStringNotContainsString('bert@example.org', $befehl->getDisplay());
        self::assertSame(1, $this->em()->getRepository(Sichtung::class)->count([]));
    }

    public function testUnbekannteEmailIstEinFehler(): void
    {
        $befehl = $this->befehl();

        self::assertSame(Command::FAILURE, $befehl->execute(['--email' => 'niemand@example.org']));

        self::assertStringContainsString('Keinen Jobsuchenden mit der E-Mail niemand@example.org', $befehl->getDisplay());
    }

    public function testOhneJobsuchendeGibtEsNichtsZuSichten(): void
    {
        $this->stelleAnlegen('PHP-Entwickler');
        $befehl = $this->befehl();

        self::assertSame(Command::SUCCESS, $befehl->execute([]));

        self::assertStringContainsString('Keine Jobsuchenden', $befehl->getDisplay());
    }

    /** Für ein Konto in der Löschfrist wird nicht gesichtet (Konzept § 4.5, #139), auch nicht von Hand. */
    public function testKontenInDerLoeschfristWerdenNichtGesichtet(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $bert = $this->jobsuchendenAnlegen('bert@example.org');
        $this->suchprofilAnlegen($anna, ['PHP']);
        $this->suchprofilAnlegen($bert, ['PHP']);
        $this->stelleAnlegen('PHP-Entwickler');
        $anna->loeschungBeantragen(new \DateTimeImmutable());
        $this->em()->flush();
        $befehl = $this->befehl();

        self::assertSame(Command::SUCCESS, $befehl->execute([]));

        $ausgabe = $befehl->getDisplay();
        self::assertMatchesRegularExpression('/anna@example\.org \(in der Löschfrist, nicht gesichtet\)\s+0\s+0\s+0/u', $ausgabe);
        self::assertMatchesRegularExpression('/bert@example\.org\s+1\s+1\s+0/u', $ausgabe);
        self::assertSame(1, $this->em()->getRepository(Sichtung::class)->count([]));
    }

    public function testWartendeKontenWerdenNichtGesichtet(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org', zugelassen: false);
        $bert = $this->jobsuchendenAnlegen('bert@example.org');
        $this->suchprofilAnlegen($anna, ['PHP']);
        $this->suchprofilAnlegen($bert, ['PHP']);
        $this->stelleAnlegen('PHP-Entwickler');
        $befehl = $this->befehl();

        self::assertSame(Command::SUCCESS, $befehl->execute([]));

        $ausgabe = $befehl->getDisplay();
        self::assertMatchesRegularExpression('/anna@example\.org \(wartet auf die Zulassung, nicht gesichtet\)\s+0\s+0\s+0/u', $ausgabe);
        self::assertMatchesRegularExpression('/bert@example\.org\s+1\s+1\s+0/u', $ausgabe);
        self::assertSame(1, $this->em()->getRepository(Sichtung::class)->count([]));
    }

    private function befehl(): CommandTester
    {
        $application = new Application(self::bootKernel());

        return new CommandTester($application->find('app:sichten'));
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    /**
     * @param list<string> $keywords
     */
    private function suchprofilAnlegen(Jobsuchender $jobsuchender, array $keywords): Suchprofil
    {
        $angaben = new SuchprofilAngaben();
        $angaben->name = implode(', ', $keywords);
        $angaben->keywords = $keywords;
        $angaben->umkreisKm = 30;
        $suchprofil = new Suchprofil($jobsuchender, new \DateTimeImmutable());
        $suchprofil->aendern($angaben, new \DateTimeImmutable());
        $this->em()->persist($suchprofil);
        $this->em()->flush();

        return $suchprofil;
    }

    private function stelleAnlegen(string $titel): void
    {
        $this->em()->persist(new Stelle('Beispiel GmbH', $titel, new \DateTimeImmutable()));
        $this->em()->flush();
    }
}
