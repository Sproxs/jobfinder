<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Stündliches Aufräumen der Sessions (#141, Konzept § 4.10): Der Scheduler reicht es an den Worker weiter, der
 * abgelaufene Sessions aus der Tabelle `sessions` löscht. Die Garbage Collection von PHP allein läuft nur bei
 * Anfragen; ohne Aufrufe blieben abgelaufene Sessions sonst beliebig lange liegen.
 */
final readonly class SessionsAufraeumen
{
}
