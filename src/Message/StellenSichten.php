<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Sichten nach dem Zuordnen (Konzept § 3): Diese Stellen hat eine Zuordnung angelegt oder geändert; sie werden
 * für alle Jobsuchenden mit mindestens einem aktiven Suchprofil gesichtet. Eine wiederholte Zustellung ändert
 * nichts mehr.
 */
final readonly class StellenSichten
{
    /**
     * @param list<int> $stellenIds
     */
    public function __construct(
        public array $stellenIds,
    ) {
    }
}
