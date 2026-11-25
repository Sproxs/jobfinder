<?php

declare(strict_types=1);

namespace App;

use App\Message\Heartbeat;
use Symfony\Component\Messenger\Message\RedispatchMessage;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule as SymfonySchedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * Zeitplan der Anwendung. Der Container `scheduler` arbeitet ihn ab
 * (`messenger:consume scheduler_default`).
 *
 * Aufgaben werden per RedispatchMessage an den Transport async weitergereicht und vom Worker
 * verarbeitet, statt im Scheduler-Prozess zu laufen. So bekommen sie die Wiederholungen und den
 * Failure-Transport von async. Der Transport muss ausdrücklich genannt werden: Ohne Namen
 * verarbeitet der Scheduler die Message selbst, das Routing greift dann nicht.
 */
#[AsSchedule]
final readonly class Schedule implements ScheduleProviderInterface
{
    /** Transport, den der Container `worker` abarbeitet */
    private const string WORKER = 'async';

    public function __construct(
        private CacheInterface $cache,
    ) {
    }

    public function getSchedule(): SymfonySchedule
    {
        return (new SymfonySchedule())
            // Merkt sich den letzten Lauf, damit nach einem Neustart nichts doppelt oder gar nicht läuft;
            // verpasste Läufe werden nur einmal nachgeholt.
            ->stateful($this->cache)
            ->processOnlyLastMissedRun(true)
            ->add(RecurringMessage::every('5 minutes', new RedispatchMessage(new Heartbeat(), self::WORKER)))
        ;
    }
}
