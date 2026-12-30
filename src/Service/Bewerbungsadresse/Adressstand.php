<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

/**
 * Was der Anzeigentext insgesamt über eine Bewerbung per Mail sagt (#299); Grundlage für die Detailansicht und für
 * `app:bewerbungsadressen:zaehlen`.
 */
enum Adressstand: string
{
    /** Genau eine Adresse zum Bewerben, und die Anzeige verlangt kein Portal */
    case Bewerbungsadresse = 'bewerbungsadresse';
    /** Die Anzeige verlangt ausdrücklich das Portal oder ein Formular (Festlegung 1): keine Bewerbungsadresse erkannt */
    case PortalVerlangt = 'portal_verlangt';
    /** Mehrere verschiedene Adressen zum Bewerben: welche gilt, ist unklar */
    case Mehrdeutig = 'mehrdeutig';
    /** Keine Adresse zum Bewerben, aber mindestens eine unklare */
    case Unklar = 'unklar';
    /** Nur Adressen für andere Zwecke */
    case AndererZweck = 'anderer_zweck';
    /** Keine Adresse im Text */
    case Keine = 'keine';

    public function bezeichnung(): string
    {
        return match ($this) {
            self::Bewerbungsadresse => 'Bewerbungsadresse erkannt',
            self::PortalVerlangt => 'Die Anzeige verlangt eine Bewerbung über das Portal oder ein Formular',
            self::Mehrdeutig => 'Mehrere Adressen zum Bewerben, keine eindeutig',
            self::Unklar => 'Nur Adressen, bei denen unklar ist, ob sie zum Bewerben gedacht sind',
            self::AndererZweck => 'Nur Adressen für andere Zwecke (etwa Rückfragen oder Datenschutz)',
            self::Keine => 'Keine Mailadresse im Anzeigentext',
        };
    }
}
