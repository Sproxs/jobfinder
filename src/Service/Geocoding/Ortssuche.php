<?php

declare(strict_types=1);

namespace App\Service\Geocoding;

/**
 * Sucht einen Ort ohne Koordinaten (BA-Abruf und Nachholen, #245, docs/quellen.md „Geocoding“): in Deutschland mit PLZ
 * erst „PLZ Ort“, ohne Treffer dann nur die PLZ, dann nur den Ortsnamen; ohne PLZ nur den Ortsnamen. Der erste
 * Treffer zählt. Weltweit (Orte, die nur Arbeitnow-Anzeigen nennen, Konzept § 4.3) wird wie beim Arbeitnow-Abruf nur
 * der Ortsname gesucht.
 *
 * Jede Anfrage geht über den Geocoder, also über Ortscache und Drossel. Ein technischer Fehler beendet die Suche mit
 * Fehler, statt gröber weiterzusuchen; der nächste Versuch beginnt wieder vorn, die Anfragen ohne Treffer beantwortet
 * dann der Ortscache.
 */
final readonly class Ortssuche
{
    public function __construct(private Geocoder $geocoder)
    {
    }

    public function suchen(string $label, ?string $plz, bool $weltweit = false): Geocodierung
    {
        foreach (self::anfragen($label, $plz, $weltweit) as $anfrage) {
            $ergebnis = $this->geocoder->geocode($anfrage, $weltweit);
            if ($ergebnis->istFehler || $ergebnis->istBekannt()) {
                return $ergebnis;
            }
        }

        return Geocodierung::keinTreffer();
    }

    /**
     * Die Anfragen in der Reihenfolge der Suche.
     *
     * @return non-empty-list<string>
     */
    public static function anfragen(string $label, ?string $plz, bool $weltweit = false): array
    {
        $label = trim($label);
        $plz = null === $plz ? '' : trim($plz);
        if ($weltweit || '' === $plz) {
            return [$label];
        }

        return [$plz.' '.$label, $plz, $label];
    }
}
