<?php

declare(strict_types=1);

namespace App\Service\Sichtung;

/**
 * Die harten Kriterien eines Suchprofils, an denen eine Stelle beim Sichten scheitern kann (Konzept § 4.5),
 * in der Reihenfolge der Tabelle dort. Keywords und Ausschluss-Keywords sowie Firmen und Branchen sind
 * getrennt, damit der Testlauf zeigt, welche Liste greift.
 */
enum Kriterium: string
{
    case Ort = 'ort';
    case Keywords = 'keywords';
    case AusschlussKeywords = 'ausschluss_keywords';
    case Gehalt = 'gehalt';
    case Vermittlerstelle = 'vermittlerstelle';
    case Firma = 'firma';
    case Branche = 'branche';

    public function bezeichnung(): string
    {
        return match ($this) {
            self::Ort => 'Ort',
            self::Keywords => 'Keywords',
            self::AusschlussKeywords => 'Ausschluss-Keywords',
            self::Gehalt => 'Mindestgehalt',
            self::Vermittlerstelle => 'Vermittlerstelle',
            self::Firma => 'Ausgeschlossene Firmen',
            self::Branche => 'Ausgeschlossene Branchen',
        };
    }
}
