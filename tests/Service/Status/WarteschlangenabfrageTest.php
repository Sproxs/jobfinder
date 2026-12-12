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
 * Messages, die bis zu einem späteren Zeitpunkt warten, und die Messages, die der Worker gerade verarbeitet.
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

    private static function utc(string $ortszeit): string
    {
        return (new \DateTimeImmutable($ortszeit))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /**
     * Legt eine Message so in die Tabelle, wie der Doctrine-Transport sie speichert: Zeitpunkte in UTC.
     * Die Angaben hier sind Ortszeit (Zeitzone von PHP), damit die Tests in jeder Zeitzone gleich laufen.
     */
    private function messageAnlegen(string $faelligAb, string $queue = 'default', ?string $inArbeitSeit = null): void
    {
        self::getContainer()->get(Connection::class)->insert('messenger_messages', [
            'body' => '{}',
            'headers' => '{}',
            'queue_name' => $queue,
            'created_at' => self::utc('2026-11-25 09:00:00'),
            'available_at' => self::utc($faelligAb),
            'delivered_at' => null === $inArbeitSeit ? null : self::utc($inArbeitSeit),
        ]);
    }

    private function um10Uhr(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-11-25 10:00:00'));
    }

    public function testOhneMessagesStehtAsyncMitNullDa(): void
    {
        $this->um10Uhr();

        $warteschlangen = $this->warteschlangen();

        self::assertSame(['async'], array_keys($warteschlangen));
        self::assertSame(0, $warteschlangen['async']->wartend);
        self::assertSame(0, $warteschlangen['async']->spaeter);
        self::assertNull($warteschlangen['async']->aeltesteWartetSekunden);
        self::assertNull($warteschlangen['async']->naechsteSpaetereAb);
    }

    public function testZaehltWartendeUndNenntDasAlterDerAeltesten(): void
    {
        $this->um10Uhr();
        $this->messageAnlegen('2026-11-25 09:40:00');
        $this->messageAnlegen('2026-11-25 09:55:00');
        $this->messageAnlegen('2026-11-25 10:00:00');

        $async = $this->warteschlangen()['async'];

        self::assertSame(3, $async->wartend);
        self::assertSame(0, $async->spaeter);
        self::assertSame(20 * 60, $async->aeltesteWartetSekunden);
    }

    public function testMessagesFuerSpaeterZaehlenGetrenntUndNichtAlsStau(): void
    {
        $this->um10Uhr();
        // wartet am Tageslimit bis 00:00
        $this->messageAnlegen('2026-11-26 00:00:00');
        $this->messageAnlegen('2026-11-26 00:00:00');
        $this->messageAnlegen('2026-11-25 10:00:01');
        $this->messageAnlegen('2026-11-25 09:58:00');

        $async = $this->warteschlangen()['async'];

        self::assertSame(1, $async->wartend);
        self::assertSame(3, $async->spaeter);
        self::assertSame(120, $async->aeltesteWartetSekunden, 'das Alter zählt nur fällige Messages');
        self::assertNotNull($async->naechsteSpaetereAb);
        self::assertSame('2026-11-25 10:00:01', $async->naechsteSpaetereAb->format('Y-m-d H:i:s'));
    }

    public function testNurMessagesFuerSpaeterSindKeinStau(): void
    {
        $this->um10Uhr();
        $this->messageAnlegen('2026-11-26 00:00:00');

        $async = $this->warteschlangen()['async'];

        self::assertSame(0, $async->wartend);
        self::assertSame(1, $async->spaeter);
        self::assertNull($async->aeltesteWartetSekunden);
    }

    public function testEineMessageInArbeitZaehltNichtAlsWartend(): void
    {
        $this->um10Uhr();
        // der Worker arbeitet seit 09:31 an ihr; sonst wartet nichts
        $this->messageAnlegen('2026-11-25 09:30:00', inArbeitSeit: '2026-11-25 09:31:00');

        $async = $this->warteschlangen()['async'];

        self::assertSame(0, $async->wartend);
        self::assertNull($async->aeltesteWartetSekunden, 'eine Message in Arbeit wartet nicht');
        self::assertSame(0, $async->spaeter);
        self::assertSame(1, $async->inArbeit);
        self::assertSame(29 * 60, $async->inArbeitSeitSekunden, 'die Dauer zählt, seit der Worker sie geholt hat');
    }

    public function testDasAlterDerAeltestenWartendenUebergehtMessagesInArbeit(): void
    {
        $this->um10Uhr();
        $this->messageAnlegen('2026-11-25 08:00:00', inArbeitSeit: '2026-11-25 09:50:00');
        $this->messageAnlegen('2026-11-25 09:55:00');
        $this->messageAnlegen('2026-11-25 09:58:00');

        $async = $this->warteschlangen()['async'];

        self::assertSame(2, $async->wartend);
        self::assertSame(5 * 60, $async->aeltesteWartetSekunden);
        self::assertSame(1, $async->inArbeit);
        self::assertSame(10 * 60, $async->inArbeitSeitSekunden);
    }

    public function testOhneMessageInArbeitFehltDieDauer(): void
    {
        $this->um10Uhr();
        $this->messageAnlegen('2026-11-25 09:55:00');

        $async = $this->warteschlangen()['async'];

        self::assertSame(0, $async->inArbeit);
        self::assertNull($async->inArbeitSeitSekunden);
    }

    public function testWeitereTransporteStehenEinzelnDerFailureTransportNicht(): void
    {
        $this->um10Uhr();
        $this->messageAnlegen('2026-11-25 09:50:00');
        $this->messageAnlegen('2026-11-25 09:00:00', queue: 'mails');
        $this->messageAnlegen('2026-11-25 08:00:00', queue: 'failed');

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
