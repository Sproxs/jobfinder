<?php

declare(strict_types=1);

namespace App\Tests;

use App\Message\Heartbeat;
use App\Schedule;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Messenger\Message\RedispatchMessage;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Component\Scheduler\RecurringMessage;

final class ScheduleTest extends TestCase
{
    public function testHeartbeatLaeuftAlle5MinutenUndGehtAnDenWorker(): void
    {
        $nachrichten = (new Schedule(new ArrayAdapter()))->getSchedule()->getRecurringMessages();

        $heartbeats = array_values(array_filter($nachrichten, self::istHeartbeat(...)));
        self::assertCount(1, $heartbeats);

        $trigger = $heartbeats[0]->getTrigger();
        self::assertSame('every 5 minutes', (string) $trigger);

        $erster = $trigger->getNextRunDate(new \DateTimeImmutable('2026-11-25 10:00:00'));
        self::assertNotNull($erster);
        $zweiter = $trigger->getNextRunDate($erster);
        self::assertNotNull($zweiter);
        self::assertSame(300, $zweiter->getTimestamp() - $erster->getTimestamp());
    }

    /**
     * Der Scheduler verarbeitet den Heartbeat nicht selbst, sondern reicht ihn über das Routing
     * (async) an den Worker weiter. So zeigt ein Eintrag, dass Scheduler, Transport und Worker laufen.
     */
    private static function istHeartbeat(RecurringMessage $nachricht): bool
    {
        $kontext = new MessageContext('default', $nachricht->getId(), $nachricht->getTrigger(), new \DateTimeImmutable());

        foreach ($nachricht->getMessages($kontext) as $message) {
            if ($message instanceof RedispatchMessage && $message->envelope instanceof Heartbeat && [] === $message->transportNames) {
                return true;
            }
        }

        return false;
    }
}
