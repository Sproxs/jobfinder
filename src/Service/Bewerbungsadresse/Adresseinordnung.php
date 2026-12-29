<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

/**
 * Wozu eine Adresse im Anzeigentext dient (#299, Konzept § 4.12 „Bewerbungsadresse“). Nur „zum Bewerben“ kann die
 * Bewerbungsadresse sein; eine unklare zählt nicht (nur vorbereiten).
 */
enum Adresseinordnung: string
{
    case ZumBewerben = 'zum_bewerben';
    case AndererZweck = 'anderer_zweck';
    case Unklar = 'unklar';

    public function bezeichnung(): string
    {
        return match ($this) {
            self::ZumBewerben => 'zum Bewerben',
            self::AndererZweck => 'anderer Zweck',
            self::Unklar => 'unklar',
        };
    }

    /**
     * Rang für dieselbe Adresse an mehreren Stellen im Text: Es zählt die beste Einordnung.
     */
    public function rang(): int
    {
        return match ($this) {
            self::ZumBewerben => 2,
            self::Unklar => 1,
            self::AndererZweck => 0,
        };
    }
}
