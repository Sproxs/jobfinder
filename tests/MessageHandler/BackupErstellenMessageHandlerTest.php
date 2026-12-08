<?php

declare(strict_types=1);

namespace App\Tests\MessageHandler;

use App\Message\BackupErstellen;
use App\Repository\BackupLaufRepository;
use App\Service\Backup\BackupAblage;
use App\Service\Backup\Datenbankdump;
use App\Service\Backup\DriveSpiegel;
use App\Tests\DatenbankdumpAttrappe;
use App\Tests\DriveSpiegelAttrappe;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

final class BackupErstellenMessageHandlerTest extends KernelTestCase
{
    use TestzustandZuruecksetzen;
    use ClockSensitiveTrait;

    private string $verzeichnis;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->verzeichnis = self::getContainer()->get(BackupAblage::class)->verzeichnis();
        $this->aufraeumen();
    }

    protected function tearDown(): void
    {
        $this->aufraeumen();
        parent::tearDown();
    }

    private function aufraeumen(): void
    {
        array_map(unlink(...), glob($this->verzeichnis.'/jobfinder-*.dump') ?: []);
    }

    public function testDieTestumgebungSichertNichtInsEchteVerzeichnis(): void
    {
        self::assertStringEndsWith('/var/test/backups', $this->verzeichnis);
    }

    public function testDerWorkerErstelltEinBackup(): void
    {
        $container = self::getContainer();
        $dump = new DatenbankdumpAttrappe();
        $container->set(Datenbankdump::class, $dump);
        self::mockTime(new \DateTimeImmutable('2026-11-29 03:00:00'));

        // ReceivedStamp: so, als käme die Message im Worker aus dem Transport
        $container->get(MessageBusInterface::class)->dispatch(new BackupErstellen(), [new ReceivedStamp('async')]);
        $container->get(EntityManagerInterface::class)->clear();

        self::assertSame([$this->verzeichnis.'/jobfinder-2026-11-29-030000.dump'], $dump->gesichert);
        self::assertFileExists($this->verzeichnis.'/jobfinder-2026-11-29-030000.dump');
        self::assertTrue($container->get(BackupLaufRepository::class)->letzter()?->istErfolgreich());
    }

    public function testEinFehlschlagWirftNichtUndWirdProtokolliert(): void
    {
        $container = self::getContainer();
        $container->set(Datenbankdump::class, new DatenbankdumpAttrappe(fehler: 'pg_dump: error'));

        $container->get(MessageBusInterface::class)->dispatch(new BackupErstellen(), [new ReceivedStamp('async')]);
        $container->get(EntityManagerInterface::class)->clear();

        self::assertSame('pg_dump: error', $container->get(BackupLaufRepository::class)->letzter()?->getFehler());
    }

    public function testDerWorkerSpiegeltDasBackupNachGoogleDrive(): void
    {
        $container = self::getContainer();
        $container->set(Datenbankdump::class, new DatenbankdumpAttrappe());
        $drive = new DriveSpiegelAttrappe(ablage: $container->get(BackupAblage::class));
        $container->set(DriveSpiegel::class, $drive);
        self::mockTime(new \DateTimeImmutable('2026-11-29 03:00:00'));

        $container->get(MessageBusInterface::class)->dispatch(new BackupErstellen(), [new ReceivedStamp('async')]);
        $container->get(EntityManagerInterface::class)->clear();

        self::assertSame([['behalten' => 4, 'ablage' => ['jobfinder-2026-11-29-030000.dump']]], $drive->gespiegelt);
        self::assertNotNull($container->get(BackupLaufRepository::class)->letzter()?->getDriveHochgeladen());
    }

    public function testInDerTestumgebungIstGoogleDriveNichtEingerichtet(): void
    {
        self::assertFalse(self::getContainer()->get(DriveSpiegel::class)->istEingerichtet());
    }
}
