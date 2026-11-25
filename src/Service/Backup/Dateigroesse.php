<?php

declare(strict_types=1);

namespace App\Service\Backup;

/**
 * Dateigröße für Menschen, z. B. „2,0 KB“ (Einheiten zur Basis 1024).
 */
final class Dateigroesse
{
    public static function lesbar(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes.' B';
        }

        $wert = (float) $bytes;
        foreach (['KB', 'MB', 'GB'] as $einheit) {
            $wert /= 1024;
            if ($wert < 1024 || 'GB' === $einheit) {
                return number_format($wert, 1, ',', '.').' '.$einheit;
            }
        }

        throw new \LogicException('nicht erreichbar');
    }
}
