<?php

declare(strict_types=1);

namespace App\Service\Trefferliste;

/**
 * Sortierung der Trefferliste (Konzept § 4.7 Punkt 1, F6): Standard ist der Score der aktuellen Bewertung absteigend,
 * Treffer ohne Bewertung („noch nicht bewertet“) unten; umschaltbar auf „neueste zuerst“ (Treffer seit) und seit #347
 * auf „nächste zuerst“ (Entfernung der Sichtung, Treffer ohne bekannte Entfernung unten). Die alte Trefferliste bietet
 * die Entfernung nicht an (ALTES_DESIGN), damit sie ohne Schalter aussieht wie vorher.
 */
enum Treffersortierung: string
{
    case Score = 'score';
    case Neueste = 'neueste';
    case Entfernung = 'entfernung';

    /** Die Sortierungen, die die Vorlage des alten Designs anbietet */
    public const array ALTES_DESIGN = [self::Score, self::Neueste];

    public function bezeichnung(): string
    {
        return match ($this) {
            self::Score => 'Score (beste zuerst)',
            self::Neueste => 'neueste zuerst',
            self::Entfernung => 'nächste zuerst',
        };
    }

    /**
     * Beschriftung im neuen Design (Entwurf: „Sortieren nach“ Passung, Datum, Entfernung).
     */
    public function kurz(): string
    {
        return match ($this) {
            self::Score => 'Passung',
            self::Neueste => 'Datum',
            self::Entfernung => 'Entfernung',
        };
    }
}
