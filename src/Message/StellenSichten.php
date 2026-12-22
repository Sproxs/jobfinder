<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Sichten nach dem Zuordnen (Konzept § 3): Diese Stellen hat eine Zuordnung angelegt oder geändert; sie werden
 * für alle Jobsuchenden mit mindestens einem aktiven Suchprofil gesichtet. Eine wiederholte Zustellung ändert
 * nichts mehr.
 *
 * Mit `nurFuerJobsuchenden` nur für diesen Jobsuchenden: Hat nur der Ort einer manuellen Anzeige nachträglich
 * Koordinaten bekommen, betrifft das nur ihren Ersteller (#245, ADR 0007, E6).
 */
final readonly class StellenSichten
{
    /**
     * @param list<int> $stellenIds
     */
    public function __construct(
        public array $stellenIds,
        public ?int $nurFuerJobsuchenden = null,
    ) {
    }
}
