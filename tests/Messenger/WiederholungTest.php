<?php

declare(strict_types=1);

namespace App\Tests\Messenger;

use App\Tests\TestzustandZuruecksetzen;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;

/**
 * Prüft die Messenger-Konfiguration aus config/packages/messenger.yaml: drei Wiederholungen,
 * danach Failure-Transport. In der Testumgebung ohne Wartezeit zwischen den Versuchen.
 */
final class WiederholungTest extends KernelTestCase
{
    use TestzustandZuruecksetzen;

    protected function setUp(): void
    {
        ScheiterndeTestMessageHandler::$versuche = 0;
    }

    public function testFehlgeschlageneMessageWirdDreimalWiederholtUndLandetDannImFailureTransport(): void
    {
        $kernel = self::bootKernel();
        $container = self::getContainer();
        $async = $container->get('messenger.transport.async');
        $failed = $container->get('messenger.transport.failed');
        self::assertInstanceOf(MessageCountAwareInterface::class, $async);
        self::assertInstanceOf(MessageCountAwareInterface::class, $failed);
        self::assertInstanceOf(ListableReceiverInterface::class, $failed);

        $container->get(MessageBusInterface::class)->dispatch(new ScheiterndeTestMessage());
        self::assertSame(1, $async->getMessageCount());

        $worker = new CommandTester((new Application($kernel))->find('messenger:consume'));
        $worker->execute(['receivers' => ['async'], '--limit' => 4, '--time-limit' => 20, '--sleep' => 0.05]);

        self::assertSame(4, ScheiterndeTestMessageHandler::$versuche, 'ein Versuch und drei Wiederholungen');
        self::assertSame(0, $async->getMessageCount());
        self::assertSame(1, $failed->getMessageCount());

        $envelopes = [...$failed->all()];
        self::assertCount(1, $envelopes);
        self::assertInstanceOf(ScheiterndeTestMessage::class, $envelopes[0]->getMessage());
        self::assertSame('async', $envelopes[0]->last(SentToFailureTransportStamp::class)?->getOriginalReceiverName());
        self::assertSame('Absichtlich gescheitert', $envelopes[0]->last(ErrorDetailsStamp::class)?->getExceptionMessage());
    }
}
