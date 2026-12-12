<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Tägliches endgültiges Löschen der Konten, deren Löschfrist abgelaufen ist (#139, Konzept § 4.1, ADR 0007 E5):
 * Der Scheduler reicht es an den Worker weiter.
 */
final readonly class FaelligeKontenLoeschen
{
}
