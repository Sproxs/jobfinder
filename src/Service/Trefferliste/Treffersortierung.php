<?php

declare(strict_types=1);

namespace App\Service\Trefferliste;

/**
 * Sortierung der Trefferliste (Konzept § 4.7 Punkt 1, F6): Standard ist der Score der aktuellen Bewertung absteigend,
 * Treffer ohne Bewertung („noch nicht bewertet“) unten; umschaltbar auf „neueste zuerst“ (Treffer seit).
 */
enum Treffersortierung: string
{
    case Score = 'score';
    case Neueste = 'neueste';

    public function bezeichnung(): string
    {
        return match ($this) {
            self::Score => 'Score (beste zuerst)',
            self::Neueste => 'neueste zuerst',
        };
    }
}
