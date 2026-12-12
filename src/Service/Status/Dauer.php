<?php

declare(strict_types=1);

namespace App\Service\Status;

/**
 * Dauer für Menschen in den zwei größten Einheiten, z. B. „2 Std. 5 Min.“; kleinere Reste fallen weg.
 */
final class Dauer
{
    public static function lesbar(int $sekunden): string
    {
        $sekunden = max(0, $sekunden);
        if ($sekunden < 60) {
            return $sekunden.' s';
        }

        $tage = intdiv($sekunden, 86400);
        $stunden = intdiv($sekunden % 86400, 3600);
        $minuten = intdiv($sekunden % 3600, 60);

        $teile = [];
        if ($tage > 0) {
            $teile[] = 1 === $tage ? '1 Tag' : $tage.' Tage';
        }
        if ($stunden > 0) {
            $teile[] = $stunden.' Std.';
        }
        if ($minuten > 0) {
            $teile[] = $minuten.' Min.';
        }

        return implode(' ', \array_slice($teile, 0, 2));
    }
}
