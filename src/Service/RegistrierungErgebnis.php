<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Jobsuchender;

/**
 * Was eine Registrierung ergeben hat. Nach außen (Seite) darf nur `erstesKonto` einen Unterschied machen: Ob die
 * Adresse neu, unbestätigt oder schon bestätigt war, verrät die Antwort nicht (Konzept § 4.1).
 */
final readonly class RegistrierungErgebnis
{
    public function __construct(
        /** Das Konto zur Adresse: neu angelegt oder schon vorhanden */
        public Jobsuchender $jobsuchender,
        /** Erstes Konto der Instanz: Admin, ohne Bestätigungsmail bestätigt */
        public bool $erstesKonto,
        /** Ob eine Bestätigungsmail auf den Weg ging (nicht bei einer schon bestätigten Adresse) */
        public bool $mailVerschickt,
    ) {
    }
}
