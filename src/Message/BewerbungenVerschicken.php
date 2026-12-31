<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Jede Minute vom Scheduler (Konzept § 4.12, #333): verschicken, was gerade dran ist (AutomatischeBewerbungVersand),
 * einzeln mit Abstand und in den Versandzeiten. Auswahl, Abruf der Originalanzeigen und nachgetragene Adressen laufen
 * weiter alle 15 Minuten (AutomatischBewerben).
 */
final readonly class BewerbungenVerschicken
{
}
