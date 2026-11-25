<?php

declare(strict_types=1);

namespace App\Entity;

/**
 * Art eines Quellenlaufs (Konzept § 4.3): regulärer Lauf mit Datumsgrenze oder
 * wöchentlicher Voll-Abgleich ohne Datumsgrenze.
 */
enum QuellenLaufArt: string
{
    case Regulaer = 'regulaer';
    case VollAbgleich = 'voll_abgleich';

    public function bezeichnung(): string
    {
        return match ($this) {
            self::Regulaer => 'regulär',
            self::VollAbgleich => 'Voll-Abgleich',
        };
    }
}
