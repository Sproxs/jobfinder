<?php

declare(strict_types=1);

namespace App\Entity;

/**
 * Wofür ein Link aus einer Mail gilt (Konzept § 5). Der Zweck „Löschung abbrechen“ kommt mit dem Ticket, das ihn
 * braucht (#139).
 */
enum KontoLinkZweck: string
{
    /** Bestätigungslink nach der Registrierung, 48 Stunden gültig */
    case Bestaetigen = 'bestaetigen';

    /** Link aus „Passwort vergessen?“, 1 Stunde gültig (#138) */
    case PasswortZuruecksetzen = 'passwort_zuruecksetzen';
}
