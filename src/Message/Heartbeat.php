<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Lebenszeichen vom Scheduler (alle 5 Minuten, siehe App\Schedule). Der Worker schreibt den
 * Zeitpunkt in die Einstellung `scheduler_heartbeat`; die Statusseite zeigt ihn an.
 */
final readonly class Heartbeat
{
    public const string EINSTELLUNG = 'scheduler_heartbeat';
}
