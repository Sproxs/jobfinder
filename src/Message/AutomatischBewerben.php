<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Alle 15 Minuten vom Scheduler (Konzept § 4.12, #304): passende Treffer auswählen und ihre Vorbereitung anstoßen,
 * Originalanzeigen abrufen und Bewerbungen mit nachgetragener Adresse wieder versandfertig machen (#325). Verschickt
 * wird seit #333 jede Minute (BewerbungenVerschicken).
 */
final readonly class AutomatischBewerben
{
}
