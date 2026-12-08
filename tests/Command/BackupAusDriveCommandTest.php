<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\BackupAusDriveCommand;
use App\Service\Backup\BackupAblage;
use App\Tests\DriveSpiegelAttrappe;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class BackupAusDriveCommandTest extends TestCase
{
    private string $verzeichnis;

    protected function setUp(): void
    {
        $this->verzeichnis = sys_get_temp_dir().'/jobfinder-aus-drive-'.bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->verzeichnis.'/*') ?: []);
        if (is_dir($this->verzeichnis)) {
            rmdir($this->verzeichnis);
        }
    }

    private function anzeige(CommandTester $tester): string
    {
        return (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
    }

    public function testOhneEingerichtetesDriveGibtEsEinenFehler(): void
    {
        $tester = new CommandTester(new BackupAusDriveCommand(new DriveSpiegelAttrappe(eingerichtet: false)));

        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString('Google Drive ist nicht eingerichtet', $this->anzeige($tester));
    }

    public function testOhneDateiListetEsDieBackupsInDrive(): void
    {
        $tester = new CommandTester(new BackupAusDriveCommand(new DriveSpiegelAttrappe(backupsInDrive: [
            'jobfinder-2026-11-29-030000.dump',
            'jobfinder-2026-11-22-030000.dump',
        ])));

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringContainsString('jobfinder-2026-11-29-030000.dump', $tester->getDisplay());
        self::assertStringContainsString('jobfinder-2026-11-22-030000.dump', $tester->getDisplay());
    }

    public function testOhneBackupsInDriveSagtEsDas(): void
    {
        $tester = new CommandTester(new BackupAusDriveCommand(new DriveSpiegelAttrappe()));

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringContainsString('Keine Backups in Google Drive', $tester->getDisplay());
    }

    public function testHoltEinBackupInsBackupVerzeichnisUndNenntDenNaechstenSchritt(): void
    {
        $drive = new DriveSpiegelAttrappe(ablage: new BackupAblage($this->verzeichnis), backupsInDrive: ['jobfinder-2026-11-29-030000.dump']);
        $tester = new CommandTester(new BackupAusDriveCommand($drive));

        self::assertSame(Command::SUCCESS, $tester->execute(['datei' => 'jobfinder-2026-11-29-030000.dump']));
        self::assertSame(['jobfinder-2026-11-29-030000.dump'], $drive->geholt);
        self::assertFileExists($this->verzeichnis.'/jobfinder-2026-11-29-030000.dump');
        self::assertStringContainsString('app:backup:wiederherstellen jobfinder-2026-11-29-030000.dump', $this->anzeige($tester));
    }

    public function testEinFehlerBeimHolenWirdGemeldet(): void
    {
        $drive = new DriveSpiegelAttrappe(ablage: new BackupAblage($this->verzeichnis));
        $tester = new CommandTester(new BackupAusDriveCommand($drive));

        self::assertSame(Command::FAILURE, $tester->execute(['datei' => 'jobfinder-2026-01-01-030000.dump']));
        self::assertStringContainsString('nicht in Google Drive gefunden', $this->anzeige($tester));
    }
}
