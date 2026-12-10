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

    /**
     * Beginn des Kalendertags nach $jetzt, also das nächste 00:00 in Europe/Berlin, in der Zeitzone von PHP. Ab da
     * zählt das Tageslimit von vorn.
     */
    public static function naechsterBeginn(\DateTimeImmutable $jetzt): \DateTimeImmutable
    {
        return $jetzt->setTimezone(new \DateTimeZone(self::ZEITZONE))
            ->setTime(0, 0)
            ->modify('+1 day')
            ->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }
}
