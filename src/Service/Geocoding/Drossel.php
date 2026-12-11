<?php

declare(strict_types=1);

namespace App\Service\Geocoding;

use App\Service\Warten;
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
        $jetzt = Warten::sekunden($this->uhr);
        $zeitpunkt = $this->speicher->reserviere($jetzt, self::ABSTAND_SEKUNDEN, $jetzt + self::HOECHSTWARTEZEIT_SEKUNDEN);
        if (null === $zeitpunkt) {
            return null;
        }

        // Auf Mikrosekunden runden: die Differenz zweier Unix-Zeitpunkte hinterlässt Reste.
        $rest = round(max(0.0, $zeitpunkt - $jetzt), 6);
        // Auch wenn ein Signal den Schlaf unterbricht, erst zum reservierten Zeitpunkt anfragen.
        Warten::bis($this->uhr, $zeitpunkt);

        return $rest;
    }
}
