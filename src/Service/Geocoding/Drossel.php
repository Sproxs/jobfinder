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
 * damit das Speichern im Browser nicht beliebig lange wartet. Die gewartete Zeit geht vom
 * Zeitbudget der Anfrage ab (NominatimGeocoder::ZEITBUDGET_SEKUNDEN).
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
     * Wartet, bis die nächste Anfrage erlaubt ist, und liefert die gewartete Zeit in Sekunden.
     * null: keine Freigabe innerhalb der Höchstwartezeit, dann darf keine Anfrage gestellt
     * werden. Fehler des Speichers (z. B. Datenbank nicht erreichbar) gehen an den Aufrufer.
     */
    public function warteAufFreigabe(): ?float
    {
        $jetzt = self::sekunden($this->uhr->now());
        $zeitpunkt = $this->speicher->reserviere($jetzt, self::ABSTAND_SEKUNDEN, $jetzt + self::HOECHSTWARTEZEIT_SEKUNDEN);
        if (null === $zeitpunkt) {
            return null;
        }

        // Auf Mikrosekunden runden: die Differenz zweier Unix-Zeitpunkte hinterlässt Reste.
        $rest = round(max(0.0, $zeitpunkt - $jetzt), 6);
        if ($rest > 0) {
            $this->uhr->sleep($rest);
        }

        return $rest;
    }

    private static function sekunden(\DateTimeImmutable $zeitpunkt): float
    {
        return (float) $zeitpunkt->format('U.u');
    }
}
