<?php

declare(strict_types=1);

namespace App\Tests\Service\Status;

use App\Entity\BackupLauf;
use App\Entity\Jobsuchender;
use App\Entity\QuellenLauf;
use App\Entity\QuellenLaufArt;
use App\Message\Heartbeat;
use App\Repository\EinstellungRepository;
use App\Service\Backup\DriveSpiegel;
use App\Service\Status\Statusabfrage;
use App\Tests\DriveSpiegelAttrappe;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\TransportInterface;

final class StatusabfrageTest extends KernelTestCase
{
    use TestzustandZuruecksetzen;
    use ClockSensitiveTrait;
    use JobsuchendeAnlegen;

    private EntityManagerInterface $em;
    private \DateTimeImmutable $jetzt;
    private ?Jobsuchender $angemeldet = null;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->jetzt = new \DateTimeImmutable('2026-11-25 10:00:00', new \DateTimeZone('Europe/Berlin'));
        self::mockTime($this->jetzt);
    }

    private function abfrage(): Statusabfrage
    {
        return self::getContainer()->get(Statusabfrage::class);
    }

    private function angemeldet(): Jobsuchender
    {
        return $this->angemeldet ??= $this->jobsuchendenAnlegen('nutzer@example.org');
    }

    private function laufAnlegen(string $gestartet, string $quelle = 'ba'): QuellenLauf
    {
        $lauf = new QuellenLauf($quelle, QuellenLaufArt::Regulaer, null, new \DateTimeImmutable($gestartet));
        $this->em->persist($lauf);
        $this->em->flush();

        return $lauf;
    }

    public function testOhneDatenIstAllesLeer(): void
    {
        $status = $this->abfrage()->abfragen($this->angemeldet());

        self::assertSame([], $status->quellenlaeufe);
        self::assertSame(0, $status->fehlgeschlageneMessages);
        self::assertNull($status->letzterHeartbeat);
        self::assertTrue($status->heartbeatUeberfaellig);
        self::assertNull($status->letztesBackup);
        self::assertNull($status->letztesErfolgreichesBackup);
        self::assertFalse($status->backupWarnung, 'vor dem ersten Termin ist noch nichts versäumt');
        // nächster Sonntag 03:00 in der Zeitzone von PHP
        self::assertSame('2026-11-29 03:00', $status->naechstesBackup->format('Y-m-d H:i'));
    }

    public function testQuellenlaeufeKommenNeuesteZuerst(): void
    {
        $this->laufAnlegen('2026-11-25 06:00:00', 'ba');
        $this->laufAnlegen('2026-11-25 09:00:00', 'arbeitnow');
        $this->laufAnlegen('2026-11-24 22:00:00', 'ba');
        $this->em->clear();

        $status = $this->abfrage()->abfragen($this->angemeldet());

        self::assertSame(
            ['2026-11-25 09:00', '2026-11-25 06:00', '2026-11-24 22:00'],
            array_map(static fn (QuellenLauf $lauf): string => $lauf->getGestartet()->format('Y-m-d H:i'), $status->quellenlaeufe),
        );
        self::assertSame('arbeitnow', $status->quellenlaeufe[0]->getQuelle());
    }

    public function testZeigtHoechstensDieLetzten50Laeufe(): void
    {
        $start = new \DateTimeImmutable('2026-11-20 00:00:00');
        for ($i = 0; $i < 55; ++$i) {
            $this->em->persist(new QuellenLauf('ba', QuellenLaufArt::Regulaer, null, $start->modify(\sprintf('+%d hours', $i))));
        }
        $this->em->flush();
        $this->em->clear();

        $status = $this->abfrage()->abfragen($this->angemeldet());

        self::assertCount(Statusabfrage::ANZAHL_QUELLENLAEUFE, $status->quellenlaeufe);
        self::assertSame(50, Statusabfrage::ANZAHL_QUELLENLAEUFE);
        self::assertSame('2026-11-22 06:00', $status->quellenlaeufe[0]->getGestartet()->format('Y-m-d H:i'));
        self::assertSame('2026-11-20 05:00', $status->quellenlaeufe[49]->getGestartet()->format('Y-m-d H:i'));
    }

    public function testBeiGleicherStartzeitKommtDerSpaeterAngelegteZuerst(): void
    {
        $this->laufAnlegen('2026-11-25 06:00:00', 'ba');
        $this->laufAnlegen('2026-11-25 06:00:00', 'arbeitnow');
        $this->em->clear();

        $status = $this->abfrage()->abfragen($this->angemeldet());

        self::assertSame(['arbeitnow', 'ba'], array_map(static fn (QuellenLauf $lauf): string => $lauf->getQuelle(), $status->quellenlaeufe));
    }

    public function testZaehltDieMessagesImFailureTransport(): void
    {
        /** @var TransportInterface $failed */
        $failed = self::getContainer()->get('messenger.transport.failed');
        $failed->send(new Envelope(new Heartbeat()));
        $failed->send(new Envelope(new Heartbeat()));

        self::assertSame(2, $this->abfrage()->abfragen($this->angemeldet())->fehlgeschlageneMessages);
    }

    public function testMessagesImAsyncTransportZaehlenNichtAlsFehlgeschlagen(): void
    {
        /** @var TransportInterface $async */
        $async = self::getContainer()->get('messenger.transport.async');
        $async->send(new Envelope(new Heartbeat()));

        self::assertSame(0, $this->abfrage()->abfragen($this->angemeldet())->fehlgeschlageneMessages);
    }

    public function testFrischerHeartbeatIstNichtUeberfaellig(): void
    {
        $this->heartbeatSetzen('2026-11-25T09:55:00+01:00');

        $status = $this->abfrage()->abfragen($this->angemeldet());

        self::assertEquals(new \DateTimeImmutable('2026-11-25T09:55:00+01:00'), $status->letzterHeartbeat);
        self::assertFalse($status->heartbeatUeberfaellig);
    }

    public function testHeartbeatAelterAls15MinutenIstUeberfaellig(): void
    {
        $this->heartbeatSetzen($this->jetzt->modify('-16 minutes')->format(\DATE_ATOM));

        self::assertTrue($this->abfrage()->abfragen($this->angemeldet())->heartbeatUeberfaellig);
    }

    public function testHeartbeatGenau15MinutenAltIstNochNichtUeberfaellig(): void
    {
        $this->heartbeatSetzen($this->jetzt->modify('-15 minutes')->format(\DATE_ATOM));

        self::assertFalse($this->abfrage()->abfragen($this->angemeldet())->heartbeatUeberfaellig);
    }

    public function testUnlesbarerHeartbeatGiltAlsUnbekannt(): void
    {
        $this->heartbeatSetzen('kaputt');

        $status = $this->abfrage()->abfragen($this->angemeldet());

        self::assertNull($status->letzterHeartbeat);
        self::assertTrue($status->heartbeatUeberfaellig);
    }

    public function testFrischesErfolgreichesBackupIstInOrdnung(): void
    {
        $this->backupAnlegen('2026-11-22 03:00:00');
        $this->backupAnlegen('2026-11-15 03:00:00');
        $this->em->clear();

        $status = $this->abfrage()->abfragen($this->angemeldet());

        self::assertNotNull($status->letztesBackup);
        self::assertSame('jobfinder-2026-11-22-030000.dump', $status->letztesBackup->getDatei());
        self::assertSame('jobfinder-2026-11-22-030000.dump', $status->letztesErfolgreichesBackup?->getDatei());
        self::assertFalse($status->backupWarnung);
    }

    public function testFehlgeschlagenesBackupWirdMarkiert(): void
    {
        $this->backupAnlegen('2026-11-15 03:00:00');
        $this->backupAnlegen('2026-11-22 03:00:00', fehler: 'pg_dump: error');
        $this->em->clear();

        $status = $this->abfrage()->abfragen($this->angemeldet());

        self::assertSame('pg_dump: error', $status->letztesBackup?->getFehler());
        self::assertSame('jobfinder-2026-11-15-030000.dump', $status->letztesErfolgreichesBackup?->getDatei());
        self::assertTrue($status->backupWarnung);
    }

    public function testBackupAelterAls8TageWirdMarkiert(): void
    {
        $this->backupAnlegen($this->jetzt->modify('-8 days -1 minute')->format('Y-m-d H:i:s'));

        self::assertTrue($this->abfrage()->abfragen($this->angemeldet())->backupWarnung);
    }

    public function testBackupGenau8TageAltIstNochInOrdnung(): void
    {
        $this->backupAnlegen($this->jetzt->modify('-8 days')->format('Y-m-d H:i:s'));

        self::assertFalse($this->abfrage()->abfragen($this->angemeldet())->backupWarnung);
    }

    public function testOhneEingerichtetesDriveGibtEsKeineDriveAngaben(): void
    {
        $this->backupAnlegen('2026-11-22 03:00:00', driveFehler: 'alter Fehler');

        $status = $this->abfrage()->abfragen($this->angemeldet());

        self::assertFalse($status->driveEingerichtet);
        self::assertNull($status->letzterDriveVersuch);
        self::assertNull($status->letzterDriveUpload);
        self::assertFalse($status->driveWarnung);
    }

    public function testEingerichtetOhneUploadIstKeineWarnung(): void
    {
        self::getContainer()->set(DriveSpiegel::class, new DriveSpiegelAttrappe());

        $status = $this->abfrage()->abfragen($this->angemeldet());

        self::assertTrue($status->driveEingerichtet);
        self::assertNull($status->letzterDriveUpload);
        self::assertFalse($status->driveWarnung);
    }

    public function testErfolgreicherUploadIstInOrdnung(): void
    {
        self::getContainer()->set(DriveSpiegel::class, new DriveSpiegelAttrappe());
        $this->backupAnlegen('2026-11-15 03:00:00', driveHochgeladen: '2026-11-15 03:02:00');
        $this->backupAnlegen('2026-11-22 03:00:00', driveHochgeladen: '2026-11-22 03:05:00');
        $this->em->clear();

        $status = $this->abfrage()->abfragen($this->angemeldet());

        self::assertSame('2026-11-22 03:05', $status->letzterDriveUpload?->format('Y-m-d H:i'));
        self::assertFalse($status->driveWarnung);
    }

    public function testFehlgeschlagenerUploadWirdMitDemLetztenErfolgreichenMarkiert(): void
    {
        self::getContainer()->set(DriveSpiegel::class, new DriveSpiegelAttrappe());
        $this->backupAnlegen('2026-11-15 03:00:00', driveHochgeladen: '2026-11-15 03:02:00');
        $this->backupAnlegen('2026-11-22 03:00:00', driveFehler: 'googleapi: Error 401: Invalid Credentials');
        // ein gescheitertes Backup danach versucht keinen Upload und ändert nichts an der Warnung
        $this->backupAnlegen('2026-11-24 03:00:00', fehler: 'pg_dump: error');
        $this->em->clear();

        $status = $this->abfrage()->abfragen($this->angemeldet());

        self::assertTrue($status->driveWarnung);
        self::assertSame('googleapi: Error 401: Invalid Credentials', $status->letzterDriveVersuch?->getDriveFehler());
        self::assertSame('2026-11-15 03:02', $status->letzterDriveUpload?->format('Y-m-d H:i'));
    }

    public function testEinErfolgreicherUploadNachEinemFehlerBeendetDieWarnung(): void
    {
        self::getContainer()->set(DriveSpiegel::class, new DriveSpiegelAttrappe());
        $this->backupAnlegen('2026-11-15 03:00:00', driveFehler: 'kaputt');
        $this->backupAnlegen('2026-11-22 03:00:00', driveHochgeladen: '2026-11-22 03:02:00');
        $this->em->clear();

        self::assertFalse($this->abfrage()->abfragen($this->angemeldet())->driveWarnung);
    }

    private function backupAnlegen(string $gestartet, ?string $fehler = null, ?string $driveHochgeladen = null, ?string $driveFehler = null): void
    {
        $start = new \DateTimeImmutable($gestartet, new \DateTimeZone('Europe/Berlin'));
        $lauf = new BackupLauf($start, 'jobfinder-'.$start->format('Y-m-d-His').'.dump');
        if (null === $fehler) {
            $lauf->erfolgreichBeenden($start, 1024);
        } else {
            $lauf->fehlgeschlagenBeenden($start, $fehler);
        }
        if (null !== $driveHochgeladen) {
            $lauf->driveHochgeladen(new \DateTimeImmutable($driveHochgeladen, new \DateTimeZone('Europe/Berlin')));
        }
        if (null !== $driveFehler) {
            $lauf->driveFehlgeschlagen($driveFehler);
        }
        $this->em->persist($lauf);
        $this->em->flush();
    }

    private function heartbeatSetzen(string $wert): void
    {
        self::getContainer()->get(EinstellungRepository::class)->setzen(Heartbeat::EINSTELLUNG, $wert);
        $this->em->flush();
    }
}
