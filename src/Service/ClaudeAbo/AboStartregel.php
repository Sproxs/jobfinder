<?php

declare(strict_types=1);

namespace App\Service\ClaudeAbo;

/**
 * Wann der Jobfinder die geplante Aufgabe im Claude-Abo frühestens wieder startet (Konzept § 4.12, #322).
 *
 * - höchstens ein Start alle 5 Minuten, damit mehrere Schritte kurz hintereinander nur einen Start auslösen;
 * - hat die Aufgabe seit dem letzten Start nichts abgeholt (die Abo-Schnittstelle hat den Abo-Schlüssel seitdem nicht
 *   gesehen, etwa weil das Abo-Limit leer ist), erst eine Stunde nach diesem Start;
 * - nach HTTP 429 (oder einem vorübergehenden Fehler) gilt die Pause, die der Start vermerkt hat, statt der beiden
 *   Regeln oben.
 */
final class AboStartregel
{
    public const int ABSTAND_MINUTEN = 5;

    public const int OHNE_ABHOLUNG_MINUTEN = 60;

    /**
     * @param \DateTimeImmutable|null $letzterStart wann zuletzt gestartet wurde; null = noch nie (oder neues Token)
     * @param \DateTimeImmutable|null $zuletztDa    wann die Aufgabe zuletzt an der Abo-Schnittstelle war
     * @param \DateTimeImmutable|null $pauseBis     vom letzten Start vermerkte Pause (Retry-After)
     *
     * @return \DateTimeImmutable|null frühester nächster Start; null = sofort
     */
    public static function fruehestens(?\DateTimeImmutable $letzterStart, ?\DateTimeImmutable $zuletztDa, ?\DateTimeImmutable $pauseBis): ?\DateTimeImmutable
    {
        if (null !== $pauseBis) {
            return $pauseBis;
        }
        if (null === $letzterStart) {
            return null;
        }
        // Auf ganze Sekunden verglichen, wie die Zeitpunkte in der Datenbank stehen
        $abgeholt = null !== $zuletztDa && $zuletztDa->format('YmdHis') >= $letzterStart->format('YmdHis');

        return $letzterStart->modify(\sprintf('+%d minutes', $abgeholt ? self::ABSTAND_MINUTEN : self::OHNE_ABHOLUNG_MINUTEN));
    }

    public static function faellig(\DateTimeImmutable $jetzt, ?\DateTimeImmutable $letzterStart, ?\DateTimeImmutable $zuletztDa, ?\DateTimeImmutable $pauseBis): bool
    {
        $fruehestens = self::fruehestens($letzterStart, $zuletztDa, $pauseBis);

        // Als Uhrzeit verglichen, wie die Zeitpunkte ohne Zeitzone in der Datenbank stehen (wie in AboAuftraege)
        return null === $fruehestens || $jetzt->format('Y-m-d H:i:s') >= $fruehestens->format('Y-m-d H:i:s');
    }
}
