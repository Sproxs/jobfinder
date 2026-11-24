<?php

declare(strict_types=1);

namespace App\Service\Suchprofil;

/**
 * Listen eines Suchprofils (Keywords, Ausschluss-Keywords, ausgeschlossene Firmen und Branchen)
 * werden als Text mit einem Eintrag pro Zeile eingegeben.
 */
final class Listeneingabe
{
    /**
     * Ränder abschneiden, Leerraum im Eintrag zusammenfassen, leere Zeilen weglassen.
     * Dubletten (ohne Rücksicht auf Groß/Kleinschreibung) fallen weg, der erste Eintrag bleibt.
     *
     * @return list<string>
     */
    public static function zerlegen(string $eingabe): array
    {
        $eintraege = [];
        $gesehen = [];

        foreach (preg_split('/\R/u', $eingabe) ?: [] as $zeile) {
            $eintrag = trim((string) preg_replace('/\s+/u', ' ', $zeile));
            $schluessel = mb_strtolower($eintrag);
            if ('' === $eintrag || isset($gesehen[$schluessel])) {
                continue;
            }

            $gesehen[$schluessel] = true;
            $eintraege[] = $eintrag;
        }

        return $eintraege;
    }

    /**
     * @param list<string> $eintraege
     */
    public static function zusammenfuegen(array $eintraege): string
    {
        return implode("\n", $eintraege);
    }
}
