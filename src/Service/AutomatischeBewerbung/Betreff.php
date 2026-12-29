<?php

declare(strict_types=1);

namespace App\Service\AutomatischeBewerbung;

/**
 * Betreff einer automatischen Bewerbung (Konzept § 4.12, Festlegung 8): aus dem Stellentitel und, falls die Anzeige eine
 * nennt, ihrer Referenznummer. Die Referenznummer liest die KI beim Schreiben aus der Anzeige; sie zählt nur, wenn sie
 * wörtlich im Anzeigentext steht, damit keine erfundene Nummer in den Betreff kommt.
 */
final readonly class Betreff
{
    /** Längste Referenznummer, die als solche gilt */
    public const int REFERENZNUMMER_HOECHSTLAENGE = 50;

    public static function aus(string $stellentitel, ?string $referenznummer, ?string $anzeigentext): string
    {
        $betreff = 'Bewerbung als '.trim((string) preg_replace('/\s+/u', ' ', $stellentitel));
        $referenz = self::referenznummer($referenznummer, $anzeigentext);

        return null === $referenz ? $betreff : $betreff.', Referenznummer '.$referenz;
    }

    /**
     * Die Referenznummer, wenn sie kurz genug ist und wörtlich (ohne Rücksicht auf Groß- und Kleinschreibung) im
     * Anzeigentext steht; sonst null.
     */
    public static function referenznummer(?string $referenznummer, ?string $anzeigentext): ?string
    {
        $referenz = trim((string) preg_replace('/\s+/u', ' ', (string) $referenznummer));
        if ('' === $referenz || mb_strlen($referenz) > self::REFERENZNUMMER_HOECHSTLAENGE || 1 !== preg_match('/[0-9]/', $referenz)) {
            return null;
        }
        $text = (string) preg_replace('/\s+/u', ' ', (string) $anzeigentext);

        return false === mb_stripos($text, $referenz) ? null : $referenz;
    }
}
