<?php

declare(strict_types=1);

namespace App\Service\AutomatischeBewerbung;

use App\Entity\AnschreibenUeber;
use App\Entity\AutomatischeBewerbung;

/**
 * Eine Prüfung, die bei „Claude-Abo“ lange auf die geplante Aufgabe wartet (#368, Entscheidung E4 des PO vom 31.12.2026;
 * Konzept § 4.12, „Anschreiben schreiben über“; Glossar „Wartende Bewerbung“).
 *
 * Wartet die Prüfung einer automatischen Bewerbung seit 4 Stunden auf das Abo, steht die Bewerbung mit dem Hinweis
 * „Prüfung seit … offen“ unter „Wartet auf dich“ und einmal in der nächsten Tagesmail (gemeldet ab `abo_auftrag_seit`
 * plus 4 Stunden, so liegt sie in genau einem Zeitraum der Tagesmail). Sie bleibt dabei ein offener Auftrag: Jeder
 * weitere Lauf der geplanten Aufgabe bekommt sie wieder, und mit dem Ergebnis verschwindet der Hinweis von selbst. Über
 * den API-Key geht dafür nichts (AboAuftraege::ersetzen() ersetzt bei „Claude-Abo“ nie). „Claude-Abo mit API-Key als
 * Ersatz“ bleibt unverändert; dort meldet diese Regel nichts.
 */
final class OffenePruefung
{
    /** Nach so vielen Stunden auf das Abo gilt eine Prüfung als offen und wird gemeldet */
    public const int MELDEN_NACH_STUNDEN = 4;

    /**
     * Seit wann die Prüfung bei „Claude-Abo“ auf die geplante Aufgabe wartet; null = die Bewerbung hat keine solche
     * Prüfung (anderer Schritt, anderer Weg, wartet nicht auf das Abo).
     */
    public static function seit(AutomatischeBewerbung $bewerbung): ?\DateTimeImmutable
    {
        if (!$bewerbung->wartetAufAbo()
            || AutomatischeBewerbung::SCHRITT_PRUEFEN !== $bewerbung->getNaechsterSchritt()
            || AnschreibenUeber::Abo !== $bewerbung->getSichtung()->getJobsuchender()->wirksamAnschreibenUeber()) {
            return null;
        }

        return $bewerbung->getAboAuftragSeit();
    }

    /**
     * Ab wann die Bewerbung als wartende gemeldet wird: 4 Stunden nach Beginn des Wartens; null wie bei seit().
     */
    public static function gemeldetAb(AutomatischeBewerbung $bewerbung): ?\DateTimeImmutable
    {
        return self::seit($bewerbung)?->modify(\sprintf('+%d hours', self::MELDEN_NACH_STUNDEN));
    }

    /**
     * Ob die Bewerbung jetzt wegen der offenen Prüfung auf den Jobsuchenden wartet. Verglichen wird die Uhrzeit ohne
     * Zeitzone, wie `abo_auftrag_seit` in der Datenbank steht (wie AboAuftraege beim Ersatz nach 4 Stunden).
     */
    public static function gemeldet(AutomatischeBewerbung $bewerbung, \DateTimeImmutable $jetzt): bool
    {
        $ab = self::gemeldetAb($bewerbung);

        return null !== $ab && $ab->format('Y-m-d H:i:s') <= $jetzt->format('Y-m-d H:i:s');
    }

    /**
     * Der Hinweis, etwa „Prüfung seit 30.12.2026, 10:00 Uhr offen“, mit der Uhrzeit, wie sie gespeichert ist (in der
     * Zeitzone von PHP, Europe/Berlin); null wie bei seit().
     */
    public static function hinweis(AutomatischeBewerbung $bewerbung): ?string
    {
        $seit = self::seit($bewerbung);

        return null === $seit ? null : \sprintf('Prüfung seit %s Uhr offen', $seit->format('d.m.Y, H:i'));
    }
}
