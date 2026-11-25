<?php

declare(strict_types=1);

namespace App\Tests\Service\Backup;

use App\Entity\BackupLauf;
use App\Repository\BackupLaufRepository;
use App\Service\Backup\BackupAblage;
use App\Service\Backup\Sicherung;
use App\Tests\DatenbankdumpAttrappe;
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

    private function sicherung(DatenbankdumpAttrappe $dump): Sicherung
    {
        return new Sicherung(
            $dump,
            new BackupAblage($this->verzeichnis),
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
}
