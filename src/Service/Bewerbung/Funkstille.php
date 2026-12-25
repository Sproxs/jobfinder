<?php

declare(strict_types=1);

namespace App\Service\Bewerbung;

use App\Entity\Bewerbungsstand;
use App\Service\Llm\Kalendertag;

/**
 * Funkstille (Glossar, Konzept § 4.11, #214; Regel vom PO am 15.12.2026, Option A): ein Hinweis an einem Treffer im
 * Stand „Beworben“, kein eigener Stand.
 *
 * - Ein Termin mit Datum ab heute unterdrückt den Hinweis.
 * - Sonst ist der Bezugstag der spätere von zwei Tagen: der Wechsel auf „Beworben“ und das Datum des letzten
 *   vergangenen Termins (Datum ≤ heute). Termine vor dem Wechsel verschieben ihn also nicht.
 * - Funkstille besteht, wenn der Bezugstag mindestens X Kalendertage her ist (Bezugstag + X ≤ heute).
 *
 * Gezählt wird in Kalendertagen in Europe/Berlin, die Uhrzeit spielt keine Rolle. Im Stand „Beworben“ gab es seit
 * dem Wechsel dorthin keinen anderen Standwechsel; der Zeitpunkt des Wechsels ist daher der des letzten Wechsels
 * (`Sichtung::getStandGeaendertAm()`).
 */
final class Funkstille
{
    /** Standard für X (Konzept § 8) */
    public const int STANDARD_TAGE = 14;

    /**
     * @param \DateTimeImmutable       $standGeaendertAm Zeitpunkt des Wechsels auf den aktuellen Stand
     * @param list<\DateTimeImmutable> $termindaten      Daten aller Termine des Treffers (nur das Datum zählt)
     * @param int                      $tage             X aus den Einstellungen, ganze Zahl ab 1
     */
    public function besteht(Bewerbungsstand $stand, \DateTimeImmutable $standGeaendertAm, array $termindaten, \DateTimeImmutable $jetzt, int $tage): bool
    {
        return null !== $this->beginn($stand, $standGeaendertAm, $termindaten, $jetzt, $tage);
    }

    /**
     * Seit wann die Funkstille besteht (#264): der Tag Bezugstag + X, 00:00 in Europe/Berlin; null, wenn keine besteht.
     * Solange sie andauert, bleibt der Beginn derselbe. Endet sie (Termin, Standwechsel) und beginnt neu, liegt der neue
     * Beginn später.
     *
     * @param \DateTimeImmutable       $standGeaendertAm Zeitpunkt des Wechsels auf den aktuellen Stand
     * @param list<\DateTimeImmutable> $termindaten      Daten aller Termine des Treffers (nur das Datum zählt)
     * @param int                      $tage             X aus den Einstellungen, ganze Zahl ab 1
     */
    public function beginn(Bewerbungsstand $stand, \DateTimeImmutable $standGeaendertAm, array $termindaten, \DateTimeImmutable $jetzt, int $tage): ?\DateTimeImmutable
    {
        if ($tage < 1) {
            throw new \InvalidArgumentException('Die Tage bis zur Funkstille sind eine ganze Zahl ab 1.');
        }
        if (Bewerbungsstand::Beworben !== $stand) {
            return null;
        }

        $zone = new \DateTimeZone(Kalendertag::ZEITZONE);
        $heute = $jetzt->setTimezone($zone)->format('Y-m-d');
        $bezugstag = $standGeaendertAm->setTimezone($zone)->format('Y-m-d');

        foreach ($termindaten as $datum) {
            // Ein Termin ist ein Kalenderdatum ohne Zeitzone; Y-m-d lässt sich als Text vergleichen
            $tag = $datum->format('Y-m-d');
            if ($tag >= $heute) {
                return null;
            }
            if ($tag > $bezugstag) {
                $bezugstag = $tag;
            }
        }

        if (self::tageZwischen($bezugstag, $heute) < $tage) {
            return null;
        }

        // Bezugstag + X liegt höchstens bei heute; der Abstand passt also in die Tage zwischen beiden
        return new \DateTimeImmutable($bezugstag, $zone)->modify(\sprintf('+%d days', $tage));
    }

    /**
     * Ob die Tagesmail die Funkstille mit diesem Beginn noch melden muss (#264, Konzept § 4.8): Sie besteht und wurde
     * nie gemeldet, oder sie hat nach der letzten Meldung geendet und neu begonnen.
     *
     * Geendet hat sie, wenn ihr Bezugstag (Beginn − X: Wechsel auf „Beworben“ oder letzter vergangener Termin) auf den
     * Kalendertag der letzten Meldung in Europe/Berlin oder später fällt. Ein Termin oder Standwechsel an diesem Tag lag
     * nach der Meldung, sonst hätte er sie verhindert. Liegt der Bezugstag davor, ist es dieselbe Funkstille, auch wenn
     * ihr Beginn rechnerisch hinter die Meldung gerückt ist (nachgetragener vergangener Termin, X erhöht).
     *
     * @param \DateTimeImmutable|null $beginn     aus beginn(); null = keine Funkstille
     * @param \DateTimeImmutable|null $gemeldetAm letzte Meldung per Tagesmail; null = nie
     * @param int                     $tage       X, mit dem $beginn berechnet wurde
     */
    public static function zuMelden(?\DateTimeImmutable $beginn, ?\DateTimeImmutable $gemeldetAm, int $tage): bool
    {
        if (null === $beginn) {
            return false;
        }
        if (null === $gemeldetAm) {
            return true;
        }

        $zone = new \DateTimeZone(Kalendertag::ZEITZONE);
        $bezugstag = $beginn->setTimezone($zone)->modify(\sprintf('-%d days', $tage))->format('Y-m-d');

        return $bezugstag >= $gemeldetAm->setTimezone($zone)->format('Y-m-d');
    }

    private static function tageZwischen(string $von, string $bis): int
    {
        $utc = new \DateTimeZone('UTC');
        // Zwei Mitternächte in UTC: Der Abstand ist eine ganze Zahl von Tagen, ohne Sommerzeit dazwischen
        $sekunden = new \DateTimeImmutable($bis, $utc)->getTimestamp() - new \DateTimeImmutable($von, $utc)->getTimestamp();

        return intdiv($sekunden, 86400);
    }
}
