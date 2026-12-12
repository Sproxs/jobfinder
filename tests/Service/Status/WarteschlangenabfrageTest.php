<?php

declare(strict_types=1);

namespace App\Tests\Service\Status;

use App\Message\Heartbeat;
use App\Service\Status\Warteschlange;
use App\Service\Status\Warteschlangenabfrage;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Transport\TransportInterface;

/**
 * Warteschlange für die Auslastung (#136): wartende Messages je Transport, Alter der ältesten und getrennt die
 * Messages, die bis zu einem späteren Zeitpunkt warten.
 */
final class WarteschlangenabfrageTest extends KernelTestCase
{
    use TestzustandZuruecksetzen;
    use ClockSensitiveTrait;

    protected function setUp(): void
    {
        self::bootKernel();
    }

    /**
     * @return array<string, Warteschlange>
     */
    private function warteschlangen(): array
    {
        $nachTransport = [];
        foreach (self::getContainer()->get(Warteschlangenabfrage::class)->abfragen() as $warteschlange) {
            $nachTransport[$warteschlange->transport] = $warteschlange;
        }

        return $nachTransport;
    }

    /**
     * Legt eine Message so in die Tabelle, wie der Doctrine-Transport sie speichert: Zeitpunkte in UTC.
     */
    private function messageAnlegen(string $faelligAb, string $queue = 'default', ?string $inArbeitSeit = null): void
    {
        self::getContainer()->get(Connection::class)->insert('messenger_messages', [
            'body' => '{}',
            'headers' => '{}',
            'queue_name' => $queue,
            'created_at' => '2026-11-25 08:00:00',
            'available_at' => $faelligAb,
            'delivered_at' => $inArbeitSeit,
        ]);
    }

    private function um10UhrBerlin(): void
    {
        // 10:00 in Berlin ist 09:00 UTC
        self::mockTime(new \DateTimeImmutable('2026-11-25 10:00:00', new \DateTimeZone('Europe/Berlin')));
    }

    public function testOhneMessagesStehtAsyncMitNullDa(): void
    {
        $this->um10UhrBerlin();

        $warteschlangen = $this->warteschlangen();

        self::assertSame(['async'], array_keys($warteschlangen));
        self::assertSame(0, $warteschlangen['async']->wartend);
        self::assertSame(0, $warteschlangen['async']->spaeter);
        self::assertNull($warteschlangen['async']->aeltesteWartetSekunden);
        self::assertNull($warteschlangen['async']->naechsteSpaetereAb);
    }

    public function testZaehltWartendeUndNenntDasAlterDerAeltesten(): void
    {
        $this->um10UhrBerlin();
        $this->messageAnlegen('2026-11-25 08:40:00');
        $this->messageAnlegen('2026-11-25 08:55:00');
        $this->messageAnlegen('2026-11-25 09:00:00');

        $async = $this->warteschlangen()['async'];

        self::assertSame(3, $async->wartend);
        self::assertSame(0, $async->spaeter);
        self::assertSame(20 * 60, $async->aeltesteWartetSekunden);
    }

    public function testMessagesFuerSpaeterZaehlenGetrenntUndNichtAlsStau(): void
    {
        $this->um10UhrBerlin();
        // wartet am Tageslimit bis 00:00 Europe/Berlin = 23:00 UTC
        $this->messageAnlegen('2026-11-25 23:00:00');
        $this->messageAnlegen('2026-11-25 23:00:00');
        $this->messageAnlegen('2026-11-25 09:00:01');
        $this->messageAnlegen('2026-11-25 08:58:00');

        $async = $this->warteschlangen()['async'];

        self::assertSame(1, $async->wartend);
        self::assertSame(3, $async->spaeter);
        self::assertSame(120, $async->aeltesteWartetSekunden, 'das Alter zählt nur fällige Messages');
        self::assertNotNull($async->naechsteSpaetereAb);
        self::assertSame('2026-11-25 09:00:01', $async->naechsteSpaetereAb->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'));
    }

    public function testNurMessagesFuerSpaeterSindKeinStau(): void
    {
        $this->um10UhrBerlin();
        $this->messageAnlegen('2026-11-25 23:00:00');

        $async = $this->warteschlangen()['async'];

        self::assertSame(0, $async->wartend);
        self::assertSame(1, $async->spaeter);
        self::assertNull($async->aeltesteWartetSekunden);
    }

    public function testEineMessageInArbeitZaehltAlsWartend(): void
    {
        $this->um10UhrBerlin();
        $this->messageAnlegen('2026-11-25 08:30:00', inArbeitSeit: '2026-11-25 08:31:00');

        $async = $this->warteschlangen()['async'];

        self::assertSame(1, $async->wartend);
        self::assertSame(30 * 60, $async->aeltesteWartetSekunden);
    }

    public function testWeitereTransporteStehenEinzelnDerFailureTransportNicht(): void
    {
        $this->um10UhrBerlin();
        $this->messageAnlegen('2026-11-25 08:50:00');
        $this->messageAnlegen('2026-11-25 08:00:00', queue: 'mails');
        $this->messageAnlegen('2026-11-25 07:00:00', queue: 'failed');

        $warteschlangen = $this->warteschlangen();

        self::assertSame(['async', 'mails'], array_keys($warteschlangen));
        self::assertSame(1, $warteschlangen['mails']->wartend);
        self::assertSame(3600, $warteschlangen['mails']->aeltesteWartetSekunden);
    }

    public function testLiestWasDerTransportWirklichSpeichert(): void
    {
        // ohne gestellte Uhr: Der Doctrine-Transport schreibt seine Zeitpunkte mit der Systemuhr
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(TransportInterface::class, $transport);
        $transport->send(new Envelope(new Heartbeat()));
        $transport->send(new Envelope(new Heartbeat(), [new DelayStamp(3_600_000)]));

        $async = $this->warteschlangen()['async'];

        self::assertSame(1, $async->wartend);
        self::assertSame(1, $async->spaeter);
        self::assertNotNull($async->aeltesteWartetSekunden);
        self::assertLessThan(60, $async->aeltesteWartetSekunden);
    }
}
