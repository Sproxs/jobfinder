<?php

declare(strict_types=1);

namespace App\Service\Ba;

/**
 * Liest die Facetten einer BA-Suchantwort (`facetten.<name>.counts`), z. B. `befristung: {"1": 1, "2": 75, "3": 7}`.
 */
final class BaFacetten
{
    /**
     * Zählungen pro Facette in der Reihenfolge der BA. Werte ohne ganze Zahl und Facetten ohne `counts`
     * fallen weg; kaputte Facetten sind kein Fehler der Suche. Die Werte sind immer Text, auch wenn die BA
     * Zahlen als Schlüssel nimmt (`befristung`).
     *
     * @return array<string, list<array{wert: string, anzahl: int}>>
     */
    public static function lesen(mixed $facetten): array
    {
        if (!\is_array($facetten)) {
            return [];
        }

        $ergebnis = [];
        foreach ($facetten as $name => $facette) {
            $counts = \is_array($facette) ? ($facette['counts'] ?? null) : null;
            if (!\is_array($counts)) {
                continue;
            }
            $werte = [];
            foreach ($counts as $wert => $anzahl) {
                if (\is_int($anzahl)) {
                    $werte[] = ['wert' => (string) $wert, 'anzahl' => $anzahl];
                }
            }
            $ergebnis[(string) $name] = $werte;
        }

        return $ergebnis;
    }
}
