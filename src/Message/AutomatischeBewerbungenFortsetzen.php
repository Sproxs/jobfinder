<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Stündlich vom Scheduler: setzt Vorbereitungen automatischer Bewerbungen fort, die an einem früheren Tag das Tageslimit
 * für Anschreiben angehalten hat (Konzept § 4.12, #302).
 */
final readonly class AutomatischeBewerbungenFortsetzen
{
}
