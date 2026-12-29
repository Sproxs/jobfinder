<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

/**
 * Wo eine Adresse gefunden wurde (#300, Konzept § 4.12): im Anzeigentext (#299) oder in der verlinkten Originalanzeige
 * der Firma.
 */
enum Fundort: string
{
    case Anzeigentext = 'anzeigentext';
    case Originalanzeige = 'originalanzeige';

    public function bezeichnung(): string
    {
        return match ($this) {
            self::Anzeigentext => 'im Anzeigentext',
            self::Originalanzeige => 'in der Originalanzeige der Firma',
        };
    }
}
