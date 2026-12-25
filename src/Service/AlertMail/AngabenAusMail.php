<?php

declare(strict_types=1);

namespace App\Service\AlertMail;

/**
 * Was der Jobfinder aus einer Mail über eine Stelle aufhebt (Konzept § 4.3, #251): Titel, Firma, Ort und den auf die
 * reine Adresse der Stelle gekürzten Link, dazu die ID der Stelle beim Portal. Kein Ausschnitt aus der Mail.
 */
final readonly class AngabenAusMail
{
    /**
     * @param string $ort       der Ort, wie die Mail ihn nennt (auch nur eine PLZ oder „Deutschland“)
     * @param string $link      die reine Adresse der Stelle, ohne persönliche Kennungen
     * @param string $externeId die ID der Stelle beim Portal
     */
    public function __construct(
        public string $titel,
        public string $firma,
        public string $ort,
        public string $link,
        public string $externeId,
    ) {
    }
}
