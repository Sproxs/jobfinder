<?php

declare(strict_types=1);

namespace App\Service\Sichtung;

/**
 * Wann ein Keyword (oder Ausschluss-Keyword) einen Text trifft (Konzept § 4.5, Glossar „Keyword“):
 * irgendwo im Text, auch mitten im Wort, ohne Rücksicht auf Groß/Kleinschreibung. Ein Keyword aus
 * mehreren Wörtern muss als Phrase vorkommen; Leerraum zählt dabei als ein Leerzeichen, ein Bindestrich
 * nicht. Synonyme gibt es nicht.
 */
final class Keywordregel
{
    public function trifft(string $keyword, string $text): bool
    {
        $keyword = self::vergleichbar($keyword);

        return '' !== $keyword && str_contains(self::vergleichbar($text), $keyword);
    }

    /**
     * Das erste Keyword, das Titel oder Beschreibung trifft; null, wenn keins trifft.
     * Titel und Beschreibung werden getrennt geprüft, eine Phrase trifft nicht über die Grenze.
     *
     * @param list<string> $keywords
     */
    public function erstesTreffendes(array $keywords, string $titel, ?string $beschreibung): ?string
    {
        foreach ($keywords as $keyword) {
            if ($this->trifft($keyword, $titel) || (null !== $beschreibung && $this->trifft($keyword, $beschreibung))) {
                return $keyword;
            }
        }

        return null;
    }

    /**
     * Alle Keywords, die den Text treffen, in ihrer Reihenfolge.
     *
     * @param list<string> $keywords
     *
     * @return list<string>
     */
    public function treffende(array $keywords, string $text): array
    {
        return array_values(array_filter($keywords, fn (string $keyword): bool => $this->trifft($keyword, $text)));
    }

    /**
     * Case-Folding (so trifft „Straßenbau“ auch „STRASSENBAU“) und Leerraum, auch geschützte Leerzeichen,
     * als ein Leerzeichen.
     */
    private static function vergleichbar(string $text): string
    {
        return trim((string) preg_replace('/[\s\p{Z}]+/u', ' ', mb_convert_case($text, \MB_CASE_FOLD, 'UTF-8')));
    }
}
