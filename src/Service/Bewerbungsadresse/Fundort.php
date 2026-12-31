<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

/**
 * Wo eine Adresse gefunden wurde (#300, Konzept § 4.12): im Anzeigentext (#299) oder in der verlinkten Originalanzeige
 * der Firma, seit #327 auch auf der Webseite der Firma.
 */
enum Fundort: string
{
    case Anzeigentext = 'anzeigentext';
    case Originalanzeige = 'originalanzeige';
    /** Auf der Webseite der Firma, die der Jobfinder selbst abgerufen hat (#327) */
    case Webseite = 'webseite';

    public function bezeichnung(): string
    {
        return match ($this) {
            self::Anzeigentext => 'im Anzeigentext',
            self::Originalanzeige => 'in der Originalanzeige der Firma',
            self::Webseite => 'auf der Webseite der Firma',
        };
    }
}
