<?php

declare(strict_types=1);

namespace App\Service\Tagesmail;

/**
 * Ende der Tagesmail bei ungenutzten Konten (Konzept § 4.8, #266): Sind seit dem späteren von „zuletzt aktiv“ und dem
 * Einschalten FRIST_TAGE Kalendertage in Europe/Berlin vergangen, ist die Tagesmail des nächsten Durchlaufs die
 * letzte. Sie geht auch ohne neue Treffer raus und sagt, warum sie die letzte ist; danach ist die Tagesmail aus.
 */
final class Tagesmailende
{
    public const int FRIST_TAGE = 60;

    /**
     * @param ?\DateTimeImmutable $zuletztAktiv Kalendertag wie Doctrine ein DATE liest (00:00 in der Zeitzone von PHP); null = unbekannt
     */
    public static function istErreicht(?\DateTimeImmutable $zuletztAktiv, \DateTimeImmutable $eingeschaltetAm, \DateTimeImmutable $jetzt): bool
    {
        $eingeschaltet = self::kalendertag($eingeschaltetAm);
        $bezugstag = null === $zuletztAktiv ? $eingeschaltet : max($eingeschaltet, new \DateTimeImmutable($zuletztAktiv->format('Y-m-d'), new \DateTimeZone('UTC')));
        $heute = self::kalendertag($jetzt);

        return $bezugstag <= $heute && $bezugstag->diff($heute)->days >= self::FRIST_TAGE;
    }

    /**
     * Der Kalendertag in Europe/Berlin als 00:00 UTC, damit die Differenz in ganzen Tagen nicht von der Sommerzeit abhängt.
     */
    private static function kalendertag(\DateTimeImmutable $zeitpunkt): \DateTimeImmutable
    {
        return new \DateTimeImmutable($zeitpunkt->setTimezone(new \DateTimeZone(Tagesmailtermin::ZEITZONE))->format('Y-m-d'), new \DateTimeZone('UTC'));
    }
}
