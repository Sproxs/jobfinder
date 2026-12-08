<?php

declare(strict_types=1);

namespace App\Tests\Service\Backup;

use App\Entity\BackupLauf;
use App\Repository\BackupLaufRepository;
use App\Service\Backup\BackupAblage;
use App\Service\Backup\Sicherung;
use App\Tests\DatenbankdumpAttrappe;
use App\Tests\DriveSpiegelAttrappe;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

final class SicherungTest extends KernelTestCase
{
    use TestzustandZuruecksetzen;

    private string $verzeichnis;
    private MockClock $uhr;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->verzeichnis = sys_get_temp_dir().'/jobfinder-sicherung-test-'.bin2hex(random_bytes(6));
        $this->uhr = new MockClock(new \DateTimeImmutable('2026-11-29 03:00:00', new \DateTimeZone('Europe/Berlin')));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->verzeichnis.'/*') ?: [] as $datei) {
            unlink($datei);
        }
        if (is_dir($this->verzeichnis)) {
            rmdir($this->verzeichnis);
        }
        parent::tearDown();
    }

    private function sicherung(DatenbankdumpAttrappe $dump, ?DriveSpiegelAttrappe $drive = null): Sicherung
    {
        return new Sicherung(
            $dump,
            new BackupAblage($this->verzeichnis),
            $drive ?? new DriveSpiegelAttrappe(eingerichtet: false),
            self::getContainer()->get(EntityManagerInterface::class),
            $this->uhr,
            new NullLogger(),
        );
    }

    /**
     * @return list<BackupLauf>
     */
    private function gespeicherteLaeufe(): array
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();

        return self::getContainer()->get(BackupLaufRepository::class)->findAll();
    }

    public function testErfolgreichesBackupWirdMitDateiUndGroesseProtokolliert(): void
    {
        $dump = new DatenbankdumpAttrappe('0123456789');

        $lauf = $this->sicherung($dump)->erstellen();

        self::assertSame([$this->verzeichnis.'/jobfinder-2026-11-29-030000.dump'], $dump->gesichert);
        self::assertFileExists($this->verzeichnis.'/jobfinder-2026-11-29-030000.dump');
        self::assertTrue($lauf->istErfolgreich());

        $laeufe = $this->gespeicherteLaeufe();
        self::assertCount(1, $laeufe);
        self::assertSame('jobfinder-2026-11-29-030000.dump', $laeufe[0]->getDatei());
        self::assertSame(10, $laeufe[0]->getGroesse());
        self::assertNull($laeufe[0]->getFehler());
        self::assertSame('2026-11-29 03:00:00', $laeufe[0]->getGestartet()->format('Y-m-d H:i:s'));
        self::assertNotNull($laeufe[0]->getBeendet());
        self::assertTrue($laeufe[0]->istErfolgreich());
    }

    public function testFehlschlagWirdMitFehlertextProtokolliertUndDieHalbeDateiEntfernt(): void
    {
        $dump = new DatenbankdumpAttrappe('halb', 'pg_dump: error: connection to server failed');

        $lauf = $this->sicherung($dump)->erstellen();

        self::assertFalse($lauf->istErfolgreich());
        self::assertFileDoesNotExist($this->verzeichnis.'/jobfinder-2026-11-29-030000.dump');

        $laeufe = $this->gespeicherteLaeufe();
        self::assertCount(1, $laeufe);
        self::assertSame('pg_dump: error: connection to server failed', $laeufe[0]->getFehler());
        self::assertNull($laeufe[0]->getGroesse());
        self::assertFalse($laeufe[0]->istErfolgreich());
    }

    public function testNachErfolgBleibenDieLetztenVierBackups(): void
    {
        $sicherung = $this->sicherung(new DatenbankdumpAttrappe());

        foreach (['2026-11-01', '2026-11-08', '2026-11-15', '2026-11-22', '2026-11-29'] as $tag) {
            $this->uhr->modify($tag.' 03:00:00');
            $sicherung->erstellen();
        }

        self::assertSame([
            'jobfinder-2026-11-29-030000.dump',
            'jobfinder-2026-11-22-030000.dump',
            'jobfinder-2026-11-15-030000.dump',
            'jobfinder-2026-11-08-030000.dump',
        ], (new BackupAblage($this->verzeichnis))->backups());
    }

    public function testEinFehlschlagLoeschtKeineAltenBackups(): void
    {
        $this->sicherung(new DatenbankdumpAttrappe())->erstellen();
        foreach (['2026-12-06', '2026-12-13', '2026-12-20', '2026-12-27'] as $tag) {
            $this->uhr->modify($tag.' 03:00:00');
            $this->sicherung(new DatenbankdumpAttrappe('', 'kaputt'))->erstellen();
        }

        self::assertSame(['jobfinder-2026-11-29-030000.dump'], (new BackupAblage($this->verzeichnis))->backups());
    }

    public function testOhneEingerichtetesDriveWirdNichtHochgeladen(): void
    {
        $drive = new DriveSpiegelAttrappe(eingerichtet: false);

        $lauf = $this->sicherung(new DatenbankdumpAttrappe(), $drive)->erstellen();

        self::assertSame([], $drive->gespiegelt);
        self::assertTrue($lauf->istErfolgreich());
        self::assertNull($this->gespeicherteLaeufe()[0]->getDriveHochgeladen());
        self::assertNull($this->gespeicherteLaeufe()[0]->getDriveFehler());
    }

    public function testNachJedemErfolgreichenBackupWerdenDieLetztenVierNachDriveGespiegelt(): void
    {
        $drive = new DriveSpiegelAttrappe(ablage: new BackupAblage($this->verzeichnis));
        $sicherung = $this->sicherung(new DatenbankdumpAttrappe(), $drive);

        foreach (['2026-11-01', '2026-11-08', '2026-11-15', '2026-11-22', '2026-11-29'] as $tag) {
            $this->uhr->modify($tag.' 03:00:00');
            $sicherung->erstellen();
        }

        self::assertCount(5, $drive->gespiegelt);
        // gespiegelt wird nach dem Aufräumen: in Drive bleiben wie lokal die letzten 4
        self::assertSame(['behalten' => 4, 'ablage' => [
            'jobfinder-2026-11-29-030000.dump',
            'jobfinder-2026-11-22-030000.dump',
            'jobfinder-2026-11-15-030000.dump',
            'jobfinder-2026-11-08-030000.dump',
        ]], $drive->gespiegelt[4]);

        $laeufe = $this->gespeicherteLaeufe();
        self::assertCount(5, $laeufe);
        foreach ($laeufe as $lauf) {
            self::assertNull($lauf->getDriveFehler());
            self::assertEquals($lauf->getGestartet(), $lauf->getDriveHochgeladen());
        }
    }

    public function testEinFehlgeschlagenerUploadWirdProtokolliertUndLoeschtLokalNichts(): void
    {
        $ablage = new BackupAblage($this->verzeichnis);
        $this->sicherung(new DatenbankdumpAttrappe())->erstellen();
        $this->uhr->modify('2026-12-06 03:00:00');
        $drive = new DriveSpiegelAttrappe(fehler: 'Failed to copy: googleapi: Error 403: rate limit exceeded', ablage: $ablage);

        $lauf = $this->sicherung(new DatenbankdumpAttrappe(), $drive)->erstellen();

        self::assertTrue($lauf->istErfolgreich(), 'das Backup selbst hat geklappt');
        self::assertSame(['jobfinder-2026-12-06-030000.dump', 'jobfinder-2026-11-29-030000.dump'], $ablage->backups());

        $laeufe = $this->gespeicherteLaeufe();
        self::assertCount(2, $laeufe);
        $neuer = 'jobfinder-2026-12-06-030000.dump' === $laeufe[0]->getDatei() ? $laeufe[0] : $laeufe[1];
        self::assertSame('Failed to copy: googleapi: Error 403: rate limit exceeded', $neuer->getDriveFehler());
        self::assertNull($neuer->getDriveHochgeladen());
        self::assertTrue($neuer->istErfolgreich());
    }

    public function testNachEinemFehlgeschlagenenBackupWirdNichtHochgeladen(): void
    {
        $drive = new DriveSpiegelAttrappe();

        $this->sicherung(new DatenbankdumpAttrappe('', 'kaputt'), $drive)->erstellen();

        self::assertSame([], $drive->gespiegelt);
        self::assertNull($this->gespeicherteLaeufe()[0]->getDriveFehler());
    }
}
