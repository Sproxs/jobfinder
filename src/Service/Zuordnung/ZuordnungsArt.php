<?php

declare(strict_types=1);

namespace App\Service\Zuordnung;

/**
 * Welche Regel aus Konzept § 4.4 gegriffen hat.
 */
enum ZuordnungsArt: string
{
    /** Gleiche Quelle und externe ID: bestehende Anzeige aktualisiert (Punkt 1) */
    case AnzeigeAktualisiert = 'anzeige_aktualisiert';

    /** Neue Anzeige, gleicher Fingerprint, Stelle zuletzt vor höchstens 90 Tagen gesehen (Punkt 2) */
    case StelleZugeordnet = 'stelle_zugeordnet';

    /** Neue Anzeige mit neuer Stelle (Punkt 2) */
    case NeueStelle = 'neue_stelle';
}
