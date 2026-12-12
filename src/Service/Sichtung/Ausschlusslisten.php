<?php

declare(strict_types=1);

namespace App\Service\Sichtung;

use App\Entity\Stellenansicht;
use App\Service\Zuordnung\Normalisierung;

/**
 * Ausgeschlossene Firmen und Branchen eines Suchprofils (Konzept § 4.5).
 *
 * - Firma: Ein Eintrag trifft, wenn er normalisiert wie beim Fingerprint (ohne Rechtsform, Satzzeichen,
 *   Groß/klein) gleich der normalisierten Firma der Stelle ist. Ein Eintrag, der normalisiert leer ist
 *   (z. B. nur „GmbH“), trifft nie.
 * - Branche: Ein Eintrag trifft, wenn die Branche der Stelle bekannt und gleich ist, ohne Groß/klein und
 *   überzähligen Leerraum. Eine unbekannte Branche lässt durch.
 */
final class Ausschlusslisten
{
    private readonly Normalisierung $normalisierung;

    public function __construct()
    {
        $this->normalisierung = new Normalisierung();
    }

    /**
     * Der Filtergrund mit dem ersten treffenden Eintrag (wie im Suchprofil geschrieben); null = bestanden.
     *
     * @param list<string> $ausgeschlosseneFirmen
     */
    public function firmengrund(array $ausgeschlosseneFirmen, Stellenansicht $stelle): ?string
    {
        foreach ($ausgeschlosseneFirmen as $eintrag) {
            $normalisiert = $this->normalisierung->firma($eintrag);
            if ('' !== $normalisiert && $normalisiert === $stelle->getFirmaNormalisiert()) {
                return \sprintf('Firma „%s“ ausgeschlossen', $eintrag);
            }
        }

        return null;
    }

    /**
     * Der Filtergrund mit dem ersten treffenden Eintrag (wie im Suchprofil geschrieben); null = bestanden.
     *
     * @param list<string> $ausgeschlosseneBranchen
     */
    public function branchengrund(array $ausgeschlosseneBranchen, Stellenansicht $stelle): ?string
    {
        $branche = $stelle->getBranche();
        if (null === $branche || '' === self::vergleichbar($branche)) {
            return null;
        }

        foreach ($ausgeschlosseneBranchen as $eintrag) {
            if (self::vergleichbar($eintrag) === self::vergleichbar($branche)) {
                return \sprintf('Branche „%s“ ausgeschlossen', $eintrag);
            }
        }

        return null;
    }

    private static function vergleichbar(string $text): string
    {
        return trim((string) preg_replace('/[\s\p{Z}]+/u', ' ', mb_convert_case($text, \MB_CASE_FOLD, 'UTF-8')));
    }
}
