<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Tägliches Nachholen der Orte ohne Koordinaten (#245, Konzept § 3, § 4.5): Der Scheduler reicht es an den Worker
 * weiter; der geocodiert höchstens GEOCODING_NACHHOLEN_LIMIT Orte (Ortsnachholung).
 */
final readonly class OrteNachholen
{
}
