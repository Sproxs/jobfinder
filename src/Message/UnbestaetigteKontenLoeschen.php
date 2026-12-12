<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Tägliches Löschen nie bestätigter Konten (#137, Konzept § 4.1): Der Scheduler reicht es an den Worker weiter.
 * Gelöscht wird ein unbestätigtes Konto erst, wenn 7 Tage seit der Registrierung um sind und kein
 * Bestätigungslink mehr gültig ist; die Adresse ist danach wieder frei.
 */
final readonly class UnbestaetigteKontenLoeschen
{
}
