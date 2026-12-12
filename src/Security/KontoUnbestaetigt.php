<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;

/**
 * Anmeldung mit richtigem Passwort, aber unbestätigtem Konto (Konzept § 4.1). Die Anmeldeseite zeigt dann den
 * Hinweis mit „Mail erneut senden“. Mit falschem Passwort entsteht dieser Fehler nie (B3).
 */
final class KontoUnbestaetigt extends CustomUserMessageAccountStatusException
{
    public function __construct()
    {
        parent::__construct('Dein Konto ist noch nicht bestätigt. Bitte öffne den Link aus der Bestätigungsmail und bestätige dort deine E-Mail-Adresse.');
    }
}
