<?php

declare(strict_types=1);

namespace App\Twig;

use Twig\Attribute\AsTwigFunction;

/**
 * Seitenzahlen für die Seitennavigation von Trefferliste und Sichtungen (`templates/_seitennavigation.html.twig`).
 */
final class Seitennavigation
{
    /** Nachbarn der aktuellen Seite, die auf jeder Seite verlinkt sind. */
    private const int NACHBARN = 2;

    /**
     * `{% for zahl in seitenzahlen(seite, seiten) %}`: immer die erste und letzte Seite, die aktuelle mit je
     * zwei Nachbarn, aufsteigend. Eine Lücke ist null („…“); fehlt nur eine einzige Seite, steht sie selbst da,
     * weil „…“ nicht kürzer wäre.
     *
     * @param int $seite  aktuelle Seite ab 1
     * @param int $seiten mindestens 1
     *
     * @return list<int|null>
     */
    #[AsTwigFunction('seitenzahlen')]
    public function seitenzahlen(int $seite, int $seiten): array
    {
        $seiten = max(1, $seiten);
        $seite = min(max(1, $seite), $seiten);

        $gezeigt = array_unique([
            1,
            ...range(max(1, $seite - self::NACHBARN), min($seiten, $seite + self::NACHBARN)),
            $seiten,
        ]);
        sort($gezeigt);

        $zahlen = [];
        $vorige = 0;
        foreach ($gezeigt as $zahl) {
            if (2 === $zahl - $vorige) {
                $zahlen[] = $vorige + 1;
            } elseif ($zahl - $vorige > 2) {
                $zahlen[] = null;
            }
            $zahlen[] = $zahl;
            $vorige = $zahl;
        }

        return $zahlen;
    }
}
