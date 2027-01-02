<?php

declare(strict_types=1);

namespace App\Entity;

/**
 * Woher die ganze Anzeige stammt, mit der eine Anzeige aus einer Mail vervollständigt ist (Konzept § 4.3, #376,
 * Festlegung 3): vom Jobsuchenden eingefügt („Ganze Anzeige einfügen“, #376) oder von der Webseite der Firma
 * (automatische Suche, #377).
 */
enum GanzeAnzeigeHerkunft: string
{
    /** Der Jobsuchende hat sie an seinem Treffer eingefügt, per Link oder als Text */
    case Eingefuegt = 'eingefuegt';
    /** Die Suche auf der Webseite der Firma hat sie gefunden (#377) */
    case Webseite = 'webseite';

    public function bezeichnung(): string
    {
        return match ($this) {
            self::Eingefuegt => 'von dir eingefügt',
            self::Webseite => 'von der Webseite der Firma',
        };
    }
}
