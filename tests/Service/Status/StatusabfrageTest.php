<?php

declare(strict_types=1);

namespace App\Tests\Service\Status;

use App\Entity\BackupLauf;
use App\Entity\QuellenLauf;
use App\Entity\QuellenLaufArt;
use App\Message\Heartbeat;
use App\Repository\EinstellungRepository;
use App\Service\Status\Statusabfrage;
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

    private EntityManagerInterface $em;
    private \DateTimeImmutable $jetzt;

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

    private function laufAnlegen(string $gestartet, string $quelle = 'ba'): QuellenLauf
    {
        $lauf = new QuellenLauf($quelle, QuellenLaufArt::Regulaer, null, new \DateTimeImmutable($gestartet));
        $this->em->persist($lauf);
        $this->em->flush();

        return $lauf;
    }

    public function testOhneDatenIstAllesLeer(): void
    {
        $status = $this->abfrage()->abfragen();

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

        $status = $this->abfrage()->abfragen();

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

        $status = $this->abfrage()->abfragen();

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

        $status = $this->abfrage()->abfragen();

        self::assertSame(['arbeitnow', 'ba'], array_map(static fn (QuellenLauf $lauf): string => $lauf->getQuelle(), $status->quellenlaeufe));
    }

    public function testZaehltDieMessagesImFailureTransport(): void
    {
        /** @var TransportInterface $failed */
        $failed = self::getContainer()->get('messenger.transport.failed');
        $failed->send(new Envelope(new Heartbeat()));
        $failed->send(new Envelope(new Heartbeat()));

        self::assertSame(2, $this->abfrage()->abfragen()->fehlgeschlageneMessages);
    }

    public function testMessagesImAsyncTransportZaehlenNichtAlsFehlgeschlagen(): void
    {
        /** @var TransportInterface $async */
        $async = self::getContainer()->get('messenger.transport.async');
        $async->send(new Envelope(new Heartbeat()));

        self::assertSame(0, $this->abfrage()->abfragen()->fehlgeschlageneMessages);
    }

    public function testFrischerHeartbeatIstNichtUeberfaellig(): void
    {
        $this->heartbeatSetzen('2026-11-25T09:55:00+01:00');

        $status = $this->abfrage()->abfragen();

        self::assertEquals(new \DateTimeImmutable('2026-11-25T09:55:00+01:00'), $status->letzterHeartbeat);
        self::assertFalse($status->heartbeatUeberfaellig);
    }

    public function testHeartbeatAelterAls15MinutenIstUeberfaellig(): void
    {
        $this->heartbeatSetzen($this->jetzt->modify('-16 minutes')->format(\DATE_ATOM));

        self::assertTrue($this->abfrage()->abfragen()->heartbeatUeberfaellig);
    }

    public function testHeartbeatGenau15MinutenAltIstNochNichtUeberfaellig(): void
    {
        $this->heartbeatSetzen($this->jetzt->modify('-15 minutes')->format(\DATE_ATOM));

        self::assertFalse($this->abfrage()->abfragen()->heartbeatUeberfaellig);
    }

    public function testUnlesbarerHeartbeatGiltAlsUnbekannt(): void
    {
        $this->heartbeatSetzen('kaputt');

        $status = $this->abfrage()->abfragen();

        self::assertNull($status->letzterHeartbeat);
        self::assertTrue($status->heartbeatUeberfaellig);
    }

    public function testFrischesErfolgreichesBackupIstInOrdnung(): void
    {
        $this->backupAnlegen('2026-11-22 03:00:00');
        $this->backupAnlegen('2026-11-15 03:00:00');
        $this->em->clear();

        $status = $this->abfrage()->abfragen();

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

        $status = $this->abfrage()->abfragen();

        self::assertSame('pg_dump: error', $status->letztesBackup?->getFehler());
        self::assertSame('jobfinder-2026-11-15-030000.dump', $status->letztesErfolgreichesBackup?->getDatei());
        self::assertTrue($status->backupWarnung);
    }

    public function testBackupAelterAls8TageWirdMarkiert(): void
    {
        $this->backupAnlegen($this->jetzt->modify('-8 days -1 minute')->format('Y-m-d H:i:s'));

        self::assertTrue($this->abfrage()->abfragen()->backupWarnung);
    }

    public function testBackupGenau8TageAltIstNochInOrdnung(): void
    {
        $this->backupAnlegen($this->jetzt->modify('-8 days')->format('Y-m-d H:i:s'));

        self::assertFalse($this->abfrage()->abfragen()->backupWarnung);
    }

    private function backupAnlegen(string $gestartet, ?string $fehler = null): void
    {
        $start = new \DateTimeImmutable($gestartet, new \DateTimeZone('Europe/Berlin'));
        $lauf = new BackupLauf($start, 'jobfinder-'.$start->format('Y-m-d-His').'.dump');
        if (null === $fehler) {
            $lauf->erfolgreichBeenden($start, 1024);
        } else {
            $lauf->fehlgeschlagenBeenden($start, $fehler);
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
