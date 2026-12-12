<?php

declare(strict_types=1);

namespace App\Entity;

/**
 * Wofür ein Link aus einer Mail gilt (Konzept § 5). Weitere Zwecke (Passwort zurücksetzen, Löschung abbrechen)
 * kommen mit den Tickets, die sie brauchen (#138, #139).
 */
enum KontoLinkZweck: string
{
    /** Bestätigungslink nach der Registrierung, 48 Stunden gültig */
    case Bestaetigen = 'bestaetigen';
}
