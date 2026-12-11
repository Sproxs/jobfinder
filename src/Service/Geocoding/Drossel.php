<?php

declare(strict_types=1);

namespace App\Service\Geocoding;

use Symfony\Component\Clock\ClockInterface;

/**
 * Hält zwischen zwei Anfragen an Nominatim mindestens eine Sekunde Abstand
 * (Nutzungsrichtlinie: höchstens 1 Anfrage pro Sekunde).
 *
 * Gilt über alle Prozesse: Jede Anfrage reserviert ihren Zeitpunkt im gemeinsamen
 * DrosselSpeicher (in Produktion die Datenbank) und wartet bis dahin. Liegt der nächste
 * freie Zeitpunkt mehr als HOECHSTWARTEZEIT_SEKUNDEN entfernt, gibt es keine Freigabe,
 * damit das Speichern im Browser nicht beliebig lange wartet.
 */
final class Drossel
{
    public const float ABSTAND_SEKUNDEN = 1.0;
    public const float HOECHSTWARTEZEIT_SEKUNDEN = 5.0;

    public function __construct(
        private readonly ClockInterface $uhr,
        private readonly DrosselSpeicher $speicher,
    ) {
    }

    /**
     * Wartet, bis die nächste Anfrage erlaubt ist. false: keine Freigabe innerhalb der
     * Höchstwartezeit, dann darf keine Anfrage gestellt werden.
     */
    public function warteAufFreigabe(): bool
    {
        $jetzt = self::sekunden($this->uhr->now());
        $zeitpunkt = $this->speicher->reserviere($jetzt, self::ABSTAND_SEKUNDEN, $jetzt + self::HOECHSTWARTEZEIT_SEKUNDEN);
        if (null === $zeitpunkt) {
            return false;
        }

        $rest = $zeitpunkt - $jetzt;
        if ($rest > 0) {
            $this->uhr->sleep($rest);
        }

        return true;
    }

    private static function sekunden(\DateTimeImmutable $zeitpunkt): float
    {
        return (float) $zeitpunkt->format('U.u');
    }
}
