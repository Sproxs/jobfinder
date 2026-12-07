<?php

declare(strict_types=1);

namespace App\Tests\MessageHandler;

use App\Message\Heartbeat;
use App\Repository\EinstellungRepository;
use App\Service\Heartbeat\HealthchecksPing;
use App\Service\Heartbeat\HeartbeatPing;
use App\Tests\HeartbeatPingAttrappe;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;

final class HeartbeatMessageHandlerTest extends KernelTestCase
{
    use TestzustandZuruecksetzen;
    use ClockSensitiveTrait;

    public function testHeartbeatSchreibtDenZeitpunktInDieEinstellungen(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        self::mockTime(new \DateTimeImmutable('2026-11-25 10:05:00', new \DateTimeZone('Europe/Berlin')));

        // ReceivedStamp: so, als käme die Message im Worker aus dem Transport, damit sie direkt verarbeitet wird
        $container->get(MessageBusInterface::class)->dispatch(new Heartbeat(), [new ReceivedStamp('async')]);
        $container->get(EntityManagerInterface::class)->clear();

        self::assertSame('2026-11-25T10:05:00+01:00', $container->get(EinstellungRepository::class)->wert(Heartbeat::EINSTELLUNG));
    }

    public function testEinWeitererHeartbeatUeberschreibtDenAlten(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $uhr = self::mockTime(new \DateTimeImmutable('2026-11-25 10:05:00', new \DateTimeZone('Europe/Berlin')));
        self::assertInstanceOf(MockClock::class, $uhr);
        $bus = $container->get(MessageBusInterface::class);

        $bus->dispatch(new Heartbeat(), [new ReceivedStamp('async')]);
        $uhr->modify('+5 minutes');
        $bus->dispatch(new Heartbeat(), [new ReceivedStamp('async')]);
        $container->get(EntityManagerInterface::class)->clear();

        self::assertSame('2026-11-25T10:10:00+01:00', $container->get(EinstellungRepository::class)->wert(Heartbeat::EINSTELLUNG));
    }

    public function testNachDemSchreibenDesHeartbeatsWirdGepingt(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        self::mockTime(new \DateTimeImmutable('2026-11-25 10:05:00', new \DateTimeZone('Europe/Berlin')));
        $ping = new HeartbeatPingAttrappe();
        $einstellungBeimPing = null;
        $ping->beimPing = static function () use ($container, &$einstellungBeimPing): void {
            // Eigene Abfrage an der Unit of Work vorbei: Der Zeitpunkt muss schon in der Datenbank stehen
            $wert = $container->get(Connection::class)->fetchOne(
                'SELECT wert FROM einstellung WHERE schluessel = ?',
                [Heartbeat::EINSTELLUNG],
            );
            $einstellungBeimPing = false === $wert ? null : $wert;
        };
        $container->set(HeartbeatPing::class, $ping);

        $container->get(MessageBusInterface::class)->dispatch(new Heartbeat(), [new ReceivedStamp('async')]);

        self::assertSame(1, $ping->pings);
        self::assertSame('2026-11-25T10:05:00+01:00', $einstellungBeimPing);
    }

    public function testEinFehlgeschlagenerPingLaesstDenHeartbeatNichtScheitern(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        self::mockTime(new \DateTimeImmutable('2026-11-25 10:05:00', new \DateTimeZone('Europe/Berlin')));
        $client = new MockHttpClient(new MockResponse('', ['http_code' => 503]));
        $container->set(HeartbeatPing::class, new HealthchecksPing($client, new NullLogger(), 'https://hc-ping.example.org/test'));

        $container->get(MessageBusInterface::class)->dispatch(new Heartbeat(), [new ReceivedStamp('async')]);
        $container->get(EntityManagerInterface::class)->clear();

        self::assertSame(1, $client->getRequestsCount());
        self::assertSame('2026-11-25T10:05:00+01:00', $container->get(EinstellungRepository::class)->wert(Heartbeat::EINSTELLUNG));
        $failed = $container->get('messenger.transport.failed');
        self::assertInstanceOf(MessageCountAwareInterface::class, $failed);
        self::assertSame(0, $failed->getMessageCount());
    }

    public function testHeartbeatGehtUeberDenAsyncTransport(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $container->get(MessageBusInterface::class)->dispatch(new Heartbeat());

        $async = $container->get('messenger.transport.async');
        self::assertInstanceOf(MessageCountAwareInterface::class, $async);
        self::assertSame(1, $async->getMessageCount());
        self::assertNull($container->get(EinstellungRepository::class)->wert(Heartbeat::EINSTELLUNG));
    }
}
