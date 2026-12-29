<?php

declare(strict_types=1);

namespace App\Service\Postfach;

/**
 * Warum die Testmail an das eigene Postfach nicht rausging (#301).
 */
enum PostfachFehlergrund: string
{
    /** Adresse oder App-Passwort falsch (SMTP 535 und ähnliche) oder der Server bietet nach TLS keine Anmeldung an */
    case AnmeldungAbgelehnt = 'anmeldung_abgelehnt';

    /** Kein TLS, kein STARTTLS oder das Zertifikat passt nicht */
    case NichtVerschluesselt = 'nicht_verschluesselt';

    /** Keine Verbindung oder Zeitüberschreitung */
    case NichtErreichbar = 'nicht_erreichbar';

    /** Angemeldet, aber die Mail nicht angenommen */
    case MailAbgelehnt = 'mail_abgelehnt';
}
