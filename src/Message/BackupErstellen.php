<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Wöchentliche Datenbanksicherung (Konzept § 4.9), vom Scheduler angestoßen (siehe App\Schedule),
 * vom Worker ausgeführt.
 */
final readonly class BackupErstellen
{
}
