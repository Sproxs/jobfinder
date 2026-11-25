<?php

declare(strict_types=1);

namespace App\Tests;

use App\Message\Heartbeat;
use App\Repository\EinstellungRepository;
use App\Schedule;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Message\RedispatchMessage;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Component\Scheduler\RecurringMessage;

final class ScheduleTest extends KernelTestCase
{
    use TestzustandZuruecksetzen;

    public function testHeartbeatLaeuftAlle5Minuten(): void
    {
        $heartbeat = self::heartbeat();

        $trigger = $heartbeat->getTrigger();
        self::assertSame('every 5 minutes', (string) $trigger);

        $erster = $trigger->getNextRunDate(new \DateTimeImmutable('2026-11-25 10:00:00'));
        self::assertNotNull($erster);
        $zweiter = $trigger->getNextRunDate($erster);
        self::assertNotNull($zweiter);
        self::assertSame(300, $zweiter->getTimestamp() - $erster->getTimestamp());
    }

    /**
     * Der Scheduler verarbeitet den Heartbeat nicht selbst, sondern reicht ihn an den Worker weiter.
     * Nachgestellt wird, was der Consumer von scheduler_default mit der fälligen Message macht.
     */
    public function testSchedulerReichtDenHeartbeatAnDenWorkerWeiter(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $kontext = new MessageContext('default', self::heartbeat()->getId(), self::heartbeat()->getTrigger(), new \DateTimeImmutable());

        foreach (self::heartbeat()->getMessages($kontext) as $message) {
            $container->get(MessageBusInterface::class)->dispatch(new Envelope($message, [new ReceivedStamp('scheduler_default')]));
        }

        self::assertNull($container->get(EinstellungRepository::class)->wert(Heartbeat::EINSTELLUNG), 'nicht im Scheduler verarbeitet');

        $async = $container->get('messenger.transport.async');
        self::assertInstanceOf(MessageCountAwareInterface::class, $async);
        self::assertInstanceOf(ListableReceiverInterface::class, $async);
        self::assertSame(1, $async->getMessageCount());
        self::assertInstanceOf(Heartbeat::class, [...$async->all()][0]->getMessage());
    }

    private static function heartbeat(): RecurringMessage
    {
        $nachrichten = (new Schedule(new ArrayAdapter()))->getSchedule()->getRecurringMessages();

        $heartbeats = array_values(array_filter($nachrichten, static function (RecurringMessage $nachricht): bool {
            $kontext = new MessageContext('default', $nachricht->getId(), $nachricht->getTrigger(), new \DateTimeImmutable());
            foreach ($nachricht->getMessages($kontext) as $message) {
                $inhalt = $message instanceof RedispatchMessage ? $message->envelope : $message;
                if ($inhalt instanceof Heartbeat) {
                    return true;
                }
            }

            return false;
        }));
        self::assertCount(1, $heartbeats);

        return $heartbeats[0];
    }
}
