<?php

declare(strict_types=1);

namespace App\Tests;

use App\Message\BackupErstellen;
use App\Message\BaLaufStarten;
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

    public function testBackupLaeuftStandardmaessigSonntagNachts(): void
    {
        $trigger = self::nachricht(BackupErstellen::class)->getTrigger();

        // In der Zeitzone von PHP (im Container Europe/Berlin); 25.11.2026 ist ein Mittwoch
        $erster = $trigger->getNextRunDate(new \DateTimeImmutable('2026-11-25 10:00:00'));
        self::assertNotNull($erster);
        self::assertSame('2026-11-29 03:00 Sun', $erster->format('Y-m-d H:i D'));
        $zweiter = $trigger->getNextRunDate($erster);
        self::assertNotNull($zweiter);
        self::assertSame('2026-12-06 03:00', $zweiter->format('Y-m-d H:i'));
    }

    public function testBackupZeitplanIstEinstellbar(): void
    {
        $trigger = self::nachricht(BackupErstellen::class, new Schedule(new ArrayAdapter(), 'wednesday 22:30'))->getTrigger();

        $naechster = $trigger->getNextRunDate(new \DateTimeImmutable('2026-11-25 10:00:00'));

        self::assertNotNull($naechster);
        self::assertSame('2026-11-25 22:30', $naechster->format('Y-m-d H:i'));
    }

    public function testDerContainerNimmtDenBackupZeitplanAusDerUmgebung(): void
    {
        self::bootKernel();
        $schedule = self::getContainer()->get(Schedule::class);

        self::assertSame('wöchentlich, '.Schedule::BACKUP_ZEITPLAN, (string) self::nachricht(BackupErstellen::class, $schedule)->getTrigger());
    }

    public function testSchedulerReichtDasBackupAnDenWorkerWeiter(): void
    {
        $backup = self::nachricht(BackupErstellen::class);
        $kontext = new MessageContext('default', $backup->getId(), $backup->getTrigger(), new \DateTimeImmutable());

        $messages = [...$backup->getMessages($kontext)];

        self::assertCount(1, $messages);
        self::assertInstanceOf(RedispatchMessage::class, $messages[0]);
        self::assertSame('async', $messages[0]->transportNames);
        self::assertInstanceOf(BackupErstellen::class, $messages[0]->envelope);
    }

    public function testRegulaererBaLaufLaeuftStandardmaessigAlle4Stunden(): void
    {
        $trigger = self::nachricht(BaLaufStarten::class)->getTrigger();

        self::assertSame('every 4 hours', (string) $trigger);
        $erster = $trigger->getNextRunDate(new \DateTimeImmutable('2026-11-25 10:00:00'));
        self::assertNotNull($erster);
        $zweiter = $trigger->getNextRunDate($erster);
        self::assertNotNull($zweiter);
        self::assertSame(4 * 3600, $zweiter->getTimestamp() - $erster->getTimestamp());
    }

    public function testDasIntervallDesBaLaufsIstEinstellbar(): void
    {
        $trigger = self::nachricht(BaLaufStarten::class, new Schedule(new ArrayAdapter(), Schedule::BACKUP_ZEITPLAN, '3 hours'))->getTrigger();

        self::assertSame('every 3 hours', (string) $trigger);
    }

    public function testDerContainerNimmtDasIntervallDesBaLaufsAusDerUmgebung(): void
    {
        self::bootKernel();
        $schedule = self::getContainer()->get(Schedule::class);

        self::assertSame('every 4 hours', (string) self::nachricht(BaLaufStarten::class, $schedule)->getTrigger());
    }

    public function testSchedulerReichtDenBaLaufAnDenWorkerWeiter(): void
    {
        $lauf = self::nachricht(BaLaufStarten::class);
        $kontext = new MessageContext('default', $lauf->getId(), $lauf->getTrigger(), new \DateTimeImmutable());

        $messages = [...$lauf->getMessages($kontext)];

        self::assertCount(1, $messages);
        self::assertInstanceOf(RedispatchMessage::class, $messages[0]);
        self::assertSame('async', $messages[0]->transportNames);
        self::assertInstanceOf(BaLaufStarten::class, $messages[0]->envelope);
    }

    private static function heartbeat(): RecurringMessage
    {
        return self::nachricht(Heartbeat::class);
    }

    /**
     * @param class-string $klasse
     */
    private static function nachricht(string $klasse, ?Schedule $schedule = null): RecurringMessage
    {
        $nachrichten = ($schedule ?? new Schedule(new ArrayAdapter()))->getSchedule()->getRecurringMessages();

        $treffer = array_values(array_filter($nachrichten, static function (RecurringMessage $nachricht) use ($klasse): bool {
            $kontext = new MessageContext('default', $nachricht->getId(), $nachricht->getTrigger(), new \DateTimeImmutable());
            foreach ($nachricht->getMessages($kontext) as $message) {
                $inhalt = $message instanceof RedispatchMessage ? $message->envelope : $message;
                if ($inhalt instanceof $klasse) {
                    return true;
                }
            }

            return false;
        }));
        self::assertCount(1, $treffer);

        return $treffer[0];
    }
}
