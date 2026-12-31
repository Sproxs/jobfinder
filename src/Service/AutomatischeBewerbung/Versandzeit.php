<?php

declare(strict_types=1);

namespace App\Service\AutomatischeBewerbung;

use App\Service\Llm\Kalendertag;

/**
 * Versandzeiten automatischer Bewerbungen (Konzept § 4.12, #304): jeden Tag von 7 bis 22 Uhr in Europe/Berlin, ab 22:00
 * nicht mehr. Was abends fertig wird, geht ab dem nächsten Morgen raus, einzeln und mit Abstand (Versandabstand, #333).
 * Das gilt für jeden Versand, auch nach „Abschicken“ und für den Befehl `app:bewerbungen:verschicken`.
 */
final class Versandzeit
{
    public const int AB_STUNDE = 7;
    public const int BIS_STUNDE = 22;

    public static function erlaubt(\DateTimeImmutable $jetzt): bool
    {
        $stunde = (int) $jetzt->setTimezone(new \DateTimeZone(Kalendertag::ZEITZONE))->format('G');

        return $stunde >= self::AB_STUNDE && $stunde < self::BIS_STUNDE;
    }

    /**
     * Beginn der Versandzeiten am Kalendertag von $jetzt (7:00 in Europe/Berlin), in der Zeitzone von PHP.
     */
    public static function beginnAm(\DateTimeImmutable $jetzt): \DateTimeImmutable
    {
        return $jetzt->setTimezone(new \DateTimeZone(Kalendertag::ZEITZONE))
            ->setTime(self::AB_STUNDE, 0)
            ->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }

    /**
     * Ab wann wieder verschickt wird: $jetzt, wenn gerade Versandzeit ist, sonst der nächste Morgen um 7 Uhr (Europe/Berlin).
     */
    public static function naechsterBeginn(\DateTimeImmutable $jetzt): \DateTimeImmutable
    {
        if (self::erlaubt($jetzt)) {
            return $jetzt;
        }
        $berlin = $jetzt->setTimezone(new \DateTimeZone(Kalendertag::ZEITZONE));
        $beginn = $berlin->setTime(self::AB_STUNDE, 0);
        if ($beginn <= $berlin) {
            $beginn = $beginn->modify('+1 day');
        }

        return $beginn;
    }
}
