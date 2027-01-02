<?php

declare(strict_types=1);

namespace App\Service\Trefferliste;

/**
 * Gruppe eines Treffers auf der Seite „Stellen“ bei Sortierung nach Passung (#347, docs/design/regeln.md § 1):
 * „Passt fast ganz“ ab 85, „Passt gut“ ab 75 (Entscheidung E12 des PO), „Passt teilweise“ darunter, „Noch nicht
 * bewertet“ ohne Score. Maßgeblich ist der Score der aktuellen Bewertung. Die Reihenfolge der Fälle ist die der Seite.
 */
enum Passungsgruppe: string
{
    case FastGanz = 'fast-ganz';
    case Gut = 'gut';
    case Teilweise = 'teilweise';
    case NichtBewertet = 'nicht-bewertet';

    /** Kleinster Score von „Passt fast ganz“ */
    public const int AB_FAST_GANZ = 85;

    /** Kleinster Score von „Passt gut“ (E12) */
    public const int AB_GUT = 75;

    public static function zu(?int $score): self
    {
        return match (true) {
            null === $score => self::NichtBewertet,
            $score >= self::AB_FAST_GANZ => self::FastGanz,
            $score >= self::AB_GUT => self::Gut,
            default => self::Teilweise,
        };
    }

    public function titel(): string
    {
        return match ($this) {
            self::FastGanz => 'Passt fast ganz',
            self::Gut => 'Passt gut',
            self::Teilweise => 'Passt teilweise',
            self::NichtBewertet => 'Noch nicht bewertet',
        };
    }
}
