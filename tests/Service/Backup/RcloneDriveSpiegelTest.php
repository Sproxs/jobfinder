<?php

declare(strict_types=1);

namespace App\Tests\Service\Backup;

use App\Service\Backup\BackupAblage;
use App\Service\Backup\DriveSpiegelFehlgeschlagen;
use App\Service\Backup\RcloneDriveSpiegel;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Spielt das Spiegeln mit dem echten rclone durch, aber gegen ein crypt-Remote über einem lokalen
 * Verzeichnis statt Google Drive. Kein Test spricht Google Drive an.
 *
 * Braucht rclone (im Image enthalten, in der CI auch auf dem Runner); ohne rclone übersprungen.
 */
final class RcloneDriveSpiegelTest extends TestCase
{
    private const string PASSWORT = 'test-passwort-ohne-bedeutung';
    private const string SALT = 'test-salt-ohne-bedeutung';

    private string $basis;
    private string $ablageVerzeichnis;
    private string $driveVerzeichnis;
    private string $rclone;

    protected function setUp(): void
    {
        $rclone = (new ExecutableFinder())->find('rclone');
        if (null === $rclone) {
            self::markTestSkipped('rclone ist nicht installiert (im Docker-Image und in der CI vorhanden).');
        }
        $this->rclone = $rclone;

        $this->basis = sys_get_temp_dir().'/jobfinder-drive-test-'.bin2hex(random_bytes(6));
        $this->ablageVerzeichnis = $this->basis.'/backups';
        $this->driveVerzeichnis = $this->basis.'/drive';
        mkdir($this->ablageVerzeichnis, 0o775, true);
        mkdir($this->driveVerzeichnis, 0o775, true);
    }

    protected function tearDown(): void
    {
        if (isset($this->basis) && is_dir($this->basis)) {
            (new Process(['rm', '-rf', $this->basis]))->mustRun();
        }
    }

    private function spiegel(string $ordner = '', string $token = '', ?string $passwort = self::PASSWORT, ?string $salt = self::SALT): RcloneDriveSpiegel
    {
        return new RcloneDriveSpiegel(
            new BackupAblage($this->ablageVerzeichnis),
            '' === $ordner ? $this->driveVerzeichnis.'/jobfinder-backups' : $ordner,
            $token,
            $passwort ?? '',
            $salt ?? '',
            $this->rclone,
        );
    }

    private function backupAnlegen(string $datei, string $inhalt = 'PGDMP geheimer Lebenslauf'): void
    {
        file_put_contents($this->ablageVerzeichnis.'/'.$datei, $inhalt.' '.$datei);
    }

    /**
     * Dateien im Drive-Verzeichnis, wie Google Drive sie sähe (relativ, sortiert).
     *
     * @return list<string>
     */
    private function rohdateien(): array
    {
        $dateien = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->driveVerzeichnis, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $datei) {
            \assert($datei instanceof \SplFileInfo);
            $dateien[] = substr($datei->getPathname(), \strlen($this->driveVerzeichnis) + 1);
        }
        sort($dateien);

        return $dateien;
    }

    public function testOhneWerteIstNichtsEingerichtet(): void
    {
        $spiegel = new RcloneDriveSpiegel(new BackupAblage($this->ablageVerzeichnis), '', ' ', '', '', $this->rclone);

        self::assertFalse($spiegel->istEingerichtet());
    }

    public function testEinzelneWerteGeltenAlsEingerichtetUndFehlendeWerdenGenannt(): void
    {
        $spiegel = $this->spiegel(salt: null);

        self::assertTrue($spiegel->istEingerichtet());
        $this->expectException(DriveSpiegelFehlgeschlagen::class);
        $this->expectExceptionMessage('in .env.local fehlt BACKUP_DRIVE_SALT');
        $spiegel->spiegeln(4);
    }

    public function testGoogleDriveOhneTokenWirdGenannt(): void
    {
        $this->expectException(DriveSpiegelFehlgeschlagen::class);
        $this->expectExceptionMessage('BACKUP_DRIVE_TOKEN');

        $this->spiegel('gdrive:jobfinder-backups')->spiegeln(4);
    }

    public function testInhaltUndDateinamenSindVerschluesselt(): void
    {
        $this->backupAnlegen('jobfinder-2026-11-29-030000.dump');

        $this->spiegel()->spiegeln(4);

        $roh = $this->rohdateien();
        self::assertCount(1, $roh);
        self::assertStringStartsWith('jobfinder-backups/', $roh[0], 'der Ordner selbst heißt wie konfiguriert');
        self::assertStringNotContainsString('jobfinder-2026', $roh[0]);
        self::assertStringNotContainsString('.dump', $roh[0]);
        $inhalt = (string) file_get_contents($this->driveVerzeichnis.'/'.$roh[0]);
        self::assertStringNotContainsString('PGDMP', $inhalt);
        self::assertStringNotContainsString('Lebenslauf', $inhalt);
        self::assertStringStartsWith('RCLONE', $inhalt, 'Kopf einer mit rclone crypt verschlüsselten Datei');

        self::assertSame(['jobfinder-2026-11-29-030000.dump'], $this->spiegel()->backups());
    }

    public function testOhneDasRichtigeSaltSindDieBackupsNichtLesbar(): void
    {
        $this->backupAnlegen('jobfinder-2026-11-29-030000.dump');
        $this->spiegel()->spiegeln(4);

        self::assertSame([], $this->spiegel(salt: 'anderes-salt')->backups());
    }

    public function testNurWoechentlicheBackupsWerdenHochgeladenUndInDriveBleibenDieLetztenVier(): void
    {
        foreach (['2026-11-01', '2026-11-08', '2026-11-15'] as $tag) {
            $this->backupAnlegen('jobfinder-'.$tag.'-030000.dump');
        }
        $this->backupAnlegen('jobfinder-vor-deploy-2026-11-10-120000.dump');
        $this->backupAnlegen('notiz.txt');
        $this->spiegel()->spiegeln(4);

        // eine Woche später: lokal ist das älteste schon aufgeräumt, zwei neue sind dazugekommen
        unlink($this->ablageVerzeichnis.'/jobfinder-2026-11-01-030000.dump');
        $this->backupAnlegen('jobfinder-2026-11-22-030000.dump');
        $this->backupAnlegen('jobfinder-2026-11-29-030000.dump');
        $this->spiegel()->spiegeln(4);

        self::assertSame([
            'jobfinder-2026-11-29-030000.dump',
            'jobfinder-2026-11-22-030000.dump',
            'jobfinder-2026-11-15-030000.dump',
            'jobfinder-2026-11-08-030000.dump',
        ], $this->spiegel()->backups());
        self::assertCount(4, $this->rohdateien(), 'weder der Dump vor dem Deploy noch andere Dateien liegen in Drive');
    }

    public function testEinLeeresBackupVerzeichnisRaeumtDriveNichtLeer(): void
    {
        $this->backupAnlegen('jobfinder-2026-11-22-030000.dump');
        $this->backupAnlegen('jobfinder-2026-11-29-030000.dump');
        $this->spiegel()->spiegeln(4);

        // neuer Server: lokal nur das erste neue Backup
        array_map(unlink(...), glob($this->ablageVerzeichnis.'/*') ?: []);
        $this->backupAnlegen('jobfinder-2026-12-06-030000.dump');
        $this->spiegel()->spiegeln(4);

        self::assertSame([
            'jobfinder-2026-12-06-030000.dump',
            'jobfinder-2026-11-29-030000.dump',
            'jobfinder-2026-11-22-030000.dump',
        ], $this->spiegel()->backups());
    }

    public function testAndereDateienImDriveOrdnerBleibenUnberuehrt(): void
    {
        foreach (['2026-11-01', '2026-11-08', '2026-11-15', '2026-11-22', '2026-11-29'] as $tag) {
            $this->backupAnlegen('jobfinder-'.$tag.'-030000.dump');
        }
        mkdir($this->driveVerzeichnis.'/jobfinder-backups', 0o775, true);
        file_put_contents($this->driveVerzeichnis.'/jobfinder-backups/fremd.txt', 'nicht von rclone');

        $this->spiegel()->spiegeln(4);

        self::assertCount(4, $this->spiegel()->backups());
        self::assertFileExists($this->driveVerzeichnis.'/jobfinder-backups/fremd.txt');
    }

    public function testVorDemErstenUploadGibtEsKeineBackups(): void
    {
        self::assertSame([], $this->spiegel()->backups());
    }

    public function testHoltEinBackupEntschluesseltInDieAblage(): void
    {
        $this->backupAnlegen('jobfinder-2026-11-29-030000.dump', 'PGDMP Inhalt');
        $this->spiegel()->spiegeln(4);
        unlink($this->ablageVerzeichnis.'/jobfinder-2026-11-29-030000.dump');

        $pfad = $this->spiegel()->holen('jobfinder-2026-11-29-030000.dump');

        self::assertSame($this->ablageVerzeichnis.'/jobfinder-2026-11-29-030000.dump', $pfad);
        self::assertSame('PGDMP Inhalt jobfinder-2026-11-29-030000.dump', file_get_contents($pfad));
    }

    public function testHolenOhneDiesesBackupInDriveScheitert(): void
    {
        $this->backupAnlegen('jobfinder-2026-11-29-030000.dump');
        $this->spiegel()->spiegeln(4);

        $this->expectException(DriveSpiegelFehlgeschlagen::class);
        $this->spiegel()->holen('jobfinder-2026-01-01-030000.dump');
    }

    public function testHolenNimmtNurNamenVonBackups(): void
    {
        $this->expectException(DriveSpiegelFehlgeschlagen::class);
        $this->expectExceptionMessage('kein Name eines Backups');

        $this->spiegel()->holen('../../etc/passwd');
    }

    public function testEinFehlerVonRcloneKommtAlsMeldung(): void
    {
        $this->backupAnlegen('jobfinder-2026-11-29-030000.dump');
        // Ein Remote, das es nicht gibt
        $spiegel = $this->spiegel('gibtesnicht:jobfinder-backups');

        try {
            $spiegel->spiegeln(4);
            self::fail('erwartet: DriveSpiegelFehlgeschlagen');
        } catch (DriveSpiegelFehlgeschlagen $e) {
            self::assertStringContainsString('gibtesnicht', $e->getMessage());
        }
        self::assertFileExists($this->ablageVerzeichnis.'/jobfinder-2026-11-29-030000.dump', 'lokal bleibt alles');
    }
}
