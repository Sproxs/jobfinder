<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\BackupCommand;
use App\Service\Backup\BackupAblage;
use App\Service\Backup\Sicherung;
use App\Tests\DatenbankdumpAttrappe;
use App\Tests\DriveSpiegelAttrappe;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class BackupCommandTest extends KernelTestCase
{
    use TestzustandZuruecksetzen;

    private string $verzeichnis;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->verzeichnis = sys_get_temp_dir().'/jobfinder-backup-command-'.bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->verzeichnis.'/*') ?: []);
        if (is_dir($this->verzeichnis)) {
            rmdir($this->verzeichnis);
        }
        parent::tearDown();
    }

    private function tester(DatenbankdumpAttrappe $dump, ?DriveSpiegelAttrappe $drive = null): CommandTester
    {
        return new CommandTester(new BackupCommand(new Sicherung(
            $dump,
            new BackupAblage($this->verzeichnis),
            $drive ?? new DriveSpiegelAttrappe(eingerichtet: false),
            self::getContainer()->get(EntityManagerInterface::class),
            new MockClock('2026-11-25 14:05:09'),
            new NullLogger(),
        )));
    }

    public function testSichertSofortUndNenntDateiUndGroesse(): void
    {
        $tester = $this->tester(new DatenbankdumpAttrappe(str_repeat('x', 2048)));

        $status = $tester->execute([]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertFileExists($this->verzeichnis.'/jobfinder-2026-11-25-140509.dump');
        self::assertStringContainsString('jobfinder-2026-11-25-140509.dump', $tester->getDisplay());
        self::assertStringContainsString('2,0 KB', $tester->getDisplay());
    }

    public function testMeldetEinenFehlschlag(): void
    {
        $tester = $this->tester(new DatenbankdumpAttrappe('', 'pg_dump: error: connection refused'));

        $status = $tester->execute([]);

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('pg_dump: error: connection refused', $tester->getDisplay());
    }

    public function testOhneEingerichtetesDriveErwaehntEsGoogleDriveNicht(): void
    {
        $tester = $this->tester(new DatenbankdumpAttrappe());

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringNotContainsString('Google Drive', $tester->getDisplay());
    }

    public function testMeldetDenUploadNachGoogleDrive(): void
    {
        $drive = new DriveSpiegelAttrappe();
        $tester = $this->tester(new DatenbankdumpAttrappe(), $drive);

        $status = $tester->execute([]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertCount(1, $drive->gespiegelt);
        self::assertStringContainsString('nach Google Drive hochgeladen', (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
    }

    public function testEinFehlgeschlagenerUploadEndetMitFehlercodeUndBehaeltDasBackup(): void
    {
        $tester = $this->tester(new DatenbankdumpAttrappe(), new DriveSpiegelAttrappe(fehler: "didn't find section in config file"));

        $status = $tester->execute([]);

        self::assertSame(Command::FAILURE, $status);
        self::assertFileExists($this->verzeichnis.'/jobfinder-2026-11-25-140509.dump');
        // Zeilenumbrüche der Ausgabe ignorieren
        $anzeige = (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertStringContainsString('Upload nach Google Drive ist fehlgeschlagen', $anzeige);
        self::assertStringContainsString("didn't find section in config file", $anzeige);
    }
}
