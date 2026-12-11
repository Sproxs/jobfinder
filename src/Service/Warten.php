<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\Clock\ClockInterface;

/**
 * Wartet bis zu einem Zeitpunkt, auch wenn ein Signal den Schlaf unterbricht.
 *
 * Ein Signal (etwa SIGTERM beim Stoppen des Workers, Symfony behandelt Signale asynchron) beendet
 * sleep()/usleep() und damit ClockInterface::sleep() vorzeitig. Die Drosseln der Quellen müssen
 * ihren Abstand trotzdem einhalten, deshalb schläft dieses Warten bis zum Zielzeitpunkt weiter.
 */
final class Warten
{
    /**
     * @param float $zielzeitpunkt Unix-Sekunden mit Nachkommastellen
     */
    public static function bis(ClockInterface $uhr, float $zielzeitpunkt): void
    {
        // Auf Mikrosekunden runden: genauer schläft keine Uhr, und die Differenz zweier
        // Unix-Zeitpunkte hinterlässt Reste.
        while (($rest = round($zielzeitpunkt - self::sekunden($uhr), 6)) > 0) {
            $uhr->sleep($rest);
        }
    }

    public static function sekunden(ClockInterface $uhr): float
    {
        return (float) $uhr->now()->format('U.u');
    }
}
