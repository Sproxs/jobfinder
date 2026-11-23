<?php

declare(strict_types=1);

namespace App\Service\Geocoding;

use Symfony\Component\Clock\ClockInterface;

/**
 * Hält zwischen zwei Anfragen an Nominatim mindestens eine Sekunde Abstand
 * (Nutzungsrichtlinie: höchstens 1 Anfrage pro Sekunde).
 *
 * Gilt pro Prozess. Laufen mehrere Prozesse gleichzeitig, kann die Summe höher sein.
 */
final class Drossel
{
    private const ABSTAND_SEKUNDEN = 1.0;

    private ?\DateTimeImmutable $letzteAnfrage = null;

    public function __construct(
        private readonly ClockInterface $uhr,
    ) {
    }

    public function warteAufFreigabe(): void
    {
        if (null !== $this->letzteAnfrage) {
            $vergangen = self::sekunden($this->uhr->now()) - self::sekunden($this->letzteAnfrage);
            $rest = self::ABSTAND_SEKUNDEN - $vergangen;
            if ($rest > 0) {
                $this->uhr->sleep($rest);
            }
        }

        $this->letzteAnfrage = $this->uhr->now();
    }

    private static function sekunden(\DateTimeImmutable $zeitpunkt): float
    {
        return (float) $zeitpunkt->format('U.u');
    }
}
