<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Startet die geplante Aufgabe im Claude-Abo, wenn etwas auf sie wartet und die Startregel es zulässt (#322,
 * AboAufgabenstart). Trägt nur die ID des Kontos, nie das Start-Token.
 */
final readonly class AboAufgabeStarten
{
    /**
     * @param int|null $jobsuchenderId null = alle Konten mit hinterlegtem Start-Token (Scheduler, jede Minute)
     */
    public function __construct(public ?int $jobsuchenderId = null)
    {
    }
}
