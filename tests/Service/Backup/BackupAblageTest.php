<?php

declare(strict_types=1);

namespace App\Tests\Service\Backup;

use App\Service\Backup\BackupAblage;
use PHPUnit\Framework\TestCase;

final class BackupAblageTest extends TestCase
{
    private string $verzeichnis;

    protected function setUp(): void
    {
        $this->verzeichnis = sys_get_temp_dir().'/jobfinder-backup-test-'.bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->verzeichnis)) {
            return;
        }

        foreach (scandir($this->verzeichnis) ?: [] as $datei) {
            if (!\in_array($datei, ['.', '..'], true)) {
                unlink($this->verzeichnis.'/'.$datei);
            }
        }
        rmdir($this->verzeichnis);
    }

    private function ablage(): BackupAblage
    {
        return new BackupAblage($this->verzeichnis);
    }

    private function dateiAnlegen(string $name): void
    {
        if (!is_dir($this->verzeichnis)) {
            mkdir($this->verzeichnis, 0o777, true);
        }
        file_put_contents($this->verzeichnis.'/'.$name, 'inhalt');
    }

    /**
     * @return list<string>
     */
    private function vorhandeneDateien(): array
    {
        $dateien = array_values(array_diff(scandir($this->verzeichnis) ?: [], ['.', '..']));
        sort($dateien);

        return $dateien;
    }

    public function testDateinameEnthaeltDatumUndUhrzeit(): void
    {
        $pfad = $this->ablage()->neueDatei(new \DateTimeImmutable('2026-11-29 03:00:07', new \DateTimeZone('Europe/Berlin')));

        self::assertSame($this->verzeichnis.'/jobfinder-2026-11-29-030007.dump', $pfad);
    }

    public function testNeueDateiLegtDasVerzeichnisAn(): void
    {
        $this->ablage()->neueDatei(new \DateTimeImmutable('2026-11-29 03:00:00'));

        self::assertDirectoryExists($this->verzeichnis);
    }

    public function testListeZeigtNurBackupsNeuesteZuerst(): void
    {
        $this->dateiAnlegen('jobfinder-2026-11-15-030000.dump');
        $this->dateiAnlegen('jobfinder-2026-11-29-030000.dump');
        $this->dateiAnlegen('jobfinder-2026-11-22-030000.dump');
        $this->dateiAnlegen('notiz.txt');
        $this->dateiAnlegen('jobfinder-2026-11-22-030000.dump.alt');

        self::assertSame([
            'jobfinder-2026-11-29-030000.dump',
            'jobfinder-2026-11-22-030000.dump',
            'jobfinder-2026-11-15-030000.dump',
        ], $this->ablage()->backups());
    }

    public function testOhneVerzeichnisGibtEsKeineBackups(): void
    {
        self::assertSame([], $this->ablage()->backups());
    }

    public function testAufraeumenBehaeltDieLetztenVier(): void
    {
        foreach (['01', '08', '15', '22', '29'] as $tag) {
            $this->dateiAnlegen("jobfinder-2026-11-$tag-030000.dump");
        }
        $this->dateiAnlegen('jobfinder-2026-10-25-030000.dump');

        $geloescht = $this->ablage()->aufraeumen(4);

        self::assertSame(['jobfinder-2026-11-01-030000.dump', 'jobfinder-2026-10-25-030000.dump'], $geloescht);
        self::assertSame([
            'jobfinder-2026-11-08-030000.dump',
            'jobfinder-2026-11-15-030000.dump',
            'jobfinder-2026-11-22-030000.dump',
            'jobfinder-2026-11-29-030000.dump',
        ], $this->vorhandeneDateien());
    }

    public function testAufraeumenLaesstFremdeDateienInRuhe(): void
    {
        foreach (['01', '08', '15', '22', '29'] as $tag) {
            $this->dateiAnlegen("jobfinder-2026-11-$tag-030000.dump");
        }
        $this->dateiAnlegen('notiz.txt');
        $this->dateiAnlegen('jobfinder-2020-01-01-030000.dump.kopie');

        $this->ablage()->aufraeumen(4);

        self::assertContains('notiz.txt', $this->vorhandeneDateien());
        self::assertContains('jobfinder-2020-01-01-030000.dump.kopie', $this->vorhandeneDateien());
    }

    public function testAufraeumenMitHoechstensVierBackupsLoeschtNichts(): void
    {
        foreach (['08', '15', '22', '29'] as $tag) {
            $this->dateiAnlegen("jobfinder-2026-11-$tag-030000.dump");
        }

        self::assertSame([], $this->ablage()->aufraeumen(4));
        self::assertCount(4, $this->vorhandeneDateien());
    }

    public function testPfadFindetEinBackupUeberSeinenNamen(): void
    {
        $this->dateiAnlegen('jobfinder-2026-11-29-030000.dump');

        self::assertSame(
            $this->verzeichnis.'/jobfinder-2026-11-29-030000.dump',
            $this->ablage()->pfad('jobfinder-2026-11-29-030000.dump'),
        );
    }

    public function testPfadNimmtAuchEinenVollstaendigenPfad(): void
    {
        $this->dateiAnlegen('eigene-sicherung.dump');

        self::assertSame(
            $this->verzeichnis.'/eigene-sicherung.dump',
            $this->ablage()->pfad($this->verzeichnis.'/eigene-sicherung.dump'),
        );
    }

    public function testPfadOhneDateiIstNull(): void
    {
        self::assertNull($this->ablage()->pfad('jobfinder-2026-11-29-030000.dump'));
        self::assertNull($this->ablage()->pfad($this->verzeichnis));
    }
}
