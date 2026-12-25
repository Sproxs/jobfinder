<?php

declare(strict_types=1);

namespace App\Service\Tagesmail;

/**
 * Eine Bewerbung mit Funkstille, wie die Tagesmail sie zeigt (Konzept § 4.8, #264): Titel und Firma der Stelle (wie
 * der Jobsuchende sie sieht, Stellenansicht), „beworben am …“ und der Link zur Detailansicht, wo „Nachfassen“ steht.
 * Die Mail selbst hat keinen Knopf „Nachfassen“.
 */
final readonly class Tagesmailfunkstille
{
    public function __construct(
        public int $sichtungId,
        public string $titel,
        public string $firma,
        /** Datum des Wechsels auf „Beworben“, z. B. „01.12.2026“ */
        public string $beworbenAm,
        /** Link zur Detailansicht des Treffers, beginnt mit `DEFAULT_URI` */
        public string $link,
    ) {
    }
}
