<?php

declare(strict_types=1);

namespace App\Tests\MessageHandler;

use App\Message\Heartbeat;
use App\Repository\EinstellungRepository;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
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
