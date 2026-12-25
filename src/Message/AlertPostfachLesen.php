<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Alle 30 Minuten (Konzept § 4.3, #250): Der Scheduler reicht es an den Worker weiter; der löscht abgelaufene nicht
 * erkannte Mails und liest das Alert-Postfach (AlertPostfachLauf), sofern es eingerichtet ist.
 */
final readonly class AlertPostfachLesen
{
}
