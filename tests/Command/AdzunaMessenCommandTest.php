<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\AdzunaMessenCommand;
use App\Entity\Suchprofil;
use App\Repository\StelleRepository;
use App\Repository\SuchprofilRepository;
use App\Service\Adzuna\AdzunaMessung;
use App\Service\Adzuna\AdzunaZugangMaskierer;
use App\Service\Suchprofil\SuchprofilAngaben;
use App\Tests\AdzunaSucheAttrappe;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class AdzunaMessenCommandTest extends KernelTestCase
{
    use JobsuchendeAnlegen;
    use TestzustandZuruecksetzen;

    private const string APP_ID = '1a2b3c4d';
    private const string APP_KEY = '0123456789abcdef0123456789abcdef';

    public function testGibtJeAbfrageUndGesamtDieZahlenAus(): void
    {
        $this->suchprofilAnlegen(['PHP', 'Symfony', 'Laravel']);
        $suche = new AdzunaSucheAttrappe(['php' => AdzunaSucheAttrappe::fixture('suche-php-muenchen.json')]);

        $tester = $this->tester($suche);
        $status = $tester->execute(['--max-calls' => '2']);

        self::assertSame(Command::SUCCESS, $status);
        $ausgabe = preg_replace('/\s+/', ' ', $tester->getDisplay()) ?? '';
        foreach (['Treffer laut Adzuna', 'Gelesen', 'Vorhanden', 'Neu', 'Gehalt geschätzt', 'Calls'] as $spalte) {
            self::assertStringContainsString($spalte, $ausgabe);
        }
        self::assertStringContainsString('„PHP“ in München (40 km) 137 3 0 3 1 1 „Symfony“', $ausgabe);
        self::assertStringContainsString('„Symfony“ in München (40 km) 0 0 0 0 0 1 ---', $ausgabe);
        self::assertStringContainsString('Gesamt 137 3 0 3 1 2 ---', $ausgabe);
        self::assertStringContainsString('Calls verbraucht: 2 von höchstens 2', $ausgabe);
        self::assertStringContainsString('1 von 3 Abfragen nicht gestellt', $ausgabe);
    }

    public function testGescheiterteAbfrageVerbrauchtEinenCallUndZeigtKeineZugangsdaten(): void
    {
        $this->suchprofilAnlegen(['PHP']);
        $suche = new AdzunaSucheAttrappe(
            nichtErreichbar: ['php'],
            netzwerkfehler: 'Operation timed out for "https://api.adzuna.com/v1/api/jobs/de/search/1?app_id='.self::APP_ID.'&app_key='.self::APP_KEY.'&what=PHP".',
        );

        $tester = $this->tester($suche);
        $status = $tester->execute([]);

        self::assertSame(Command::FAILURE, $status);
        $ausgabe = preg_replace('/\s+/', ' ', $tester->getDisplay()) ?? '';
        self::assertStringNotContainsString(self::APP_ID, $ausgabe);
        self::assertStringNotContainsString(self::APP_KEY, $ausgabe);
        self::assertStringContainsString('app_key=***', $ausgabe);
        self::assertStringContainsString('&what=PHP". 1 ---', $ausgabe);
        self::assertStringContainsString('Gesamt 0 0 0 0 0 1 ---', $ausgabe);
    }

    public function testDieKonsoleKenntDenBefehl(): void
    {
        $application = new Application(self::bootKernel());

        self::assertTrue($application->has('app:adzuna:messen'));
        self::assertSame('25', $application->find('app:adzuna:messen')->getDefinition()->getOption('max-calls')->getDefault());
    }

    public function testOhneZugangFragtErNichtsAbUndNenntDenWizard(): void
    {
        $this->suchprofilAnlegen(['PHP']);
        $suche = new AdzunaSucheAttrappe(eingerichtet: false);

        $tester = $this->tester($suche);
        $status = $tester->execute([]);

        self::assertSame(Command::FAILURE, $status);
        self::assertSame([], $suche->abfragen);
        self::assertStringContainsString('ADZUNA_APP_ID', $tester->getDisplay());
        self::assertStringContainsString('bin/wizard-server.sh', $tester->getDisplay());
    }

    public function testUngueltigeMaxCallsWerdenAbgelehnt(): void
    {
        $suche = new AdzunaSucheAttrappe();

        $status = $this->tester($suche)->execute(['--max-calls' => '0']);

        self::assertSame(Command::INVALID, $status);
        self::assertSame([], $suche->abfragen);
    }

    public function testAbgelehnterZugangIstEinFehlschlag(): void
    {
        $this->suchprofilAnlegen(['PHP']);
        $suche = new AdzunaSucheAttrappe(['php' => AdzunaSucheAttrappe::fixture('fehler-auth.json', 401)]);

        $tester = $this->tester($suche);
        $status = $tester->execute([]);

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('HTTP 401', $tester->getDisplay());
    }

    private function tester(AdzunaSucheAttrappe $suche): CommandTester
    {
        $container = self::getContainer();
        $messung = new AdzunaMessung(
            $suche,
            $container->get(SuchprofilRepository::class),
            $container->get(StelleRepository::class),
            new MockClock('2026-12-19 10:00:00'),
            new AdzunaZugangMaskierer(self::APP_ID, self::APP_KEY),
        );

        return new CommandTester(new AdzunaMessenCommand($messung, $suche));
    }

    /**
     * @param list<string> $keywords
     */
    private function suchprofilAnlegen(array $keywords): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('anna@example.org');
        $this->wohnortSetzen($jobsuchender, 'München', 48.137, 11.575);
        $am = new \DateTimeImmutable('2026-11-25 10:00:00');
        $angaben = new SuchprofilAngaben();
        $angaben->name = 'Profil';
        $angaben->aktiv = true;
        $angaben->keywords = $keywords;
        $angaben->umkreisKm = 40;

        $suchprofil = new Suchprofil($jobsuchender, $am);
        $suchprofil->aendern($angaben, $am);

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist($suchprofil);
        $em->flush();
    }
}
