<?php

declare(strict_types=1);

namespace App\Service\Llm;

/**
 * Tagesgrenzen für das Tageslimit und die Verbrauchsanzeige (Konzept § 4.6): Ein Kalendertag beginnt um
 * 00:00 in Europe/Berlin, egal in welcher Zeitzone PHP läuft.
 */
final class Kalendertag
{
    public const string ZEITZONE = 'Europe/Berlin';

    /**
     * Beginn des Kalendertags von $jetzt, oder so viele Tage davor, in der Zeitzone von PHP (wie LlmVerbrauch::am).
     */
    public static function beginn(\DateTimeImmutable $jetzt, int $tageZurueck = 0): \DateTimeImmutable
    {
        $beginn = $jetzt->setTimezone(new \DateTimeZone(self::ZEITZONE))->setTime(0, 0);
        if ($tageZurueck > 0) {
            $beginn = $beginn->modify(\sprintf('-%d days', $tageZurueck));
        }

        return $beginn->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }
}
