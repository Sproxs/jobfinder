<?php

declare(strict_types=1);

namespace App\Service\Termin;

use App\Entity\Termin;

/**
 * Kalenderdatei eines Termins (#212, Konzept § 4.11): iCalendar nach RFC 5545 mit einem VEVENT, zum Übernehmen in
 * den eigenen Kalender. Wird beim Abruf erzeugt, nicht gespeichert.
 *
 * - Zeiten in Europe/Berlin (TZID mit VTIMEZONE); ganztägig als DATE mit Ende am Folgetag, mit Uhrzeit und Dauer mit
 *   DTEND, mit Uhrzeit ohne Dauer ohne Ende.
 * - Titel „Art: Stellentitel – Firma“, wie der Jobsuchende die Stelle sieht; Ort oder Link als LOCATION, ein Link
 *   zusätzlich als URL; die Notiz als DESCRIPTION.
 * - Die UID ist je Termin fest (ID und Zeitpunkt des Anlegens), die SEQUENCE steigt mit jeder Änderung (Sekunden seit
 *   dem Anlegen): Ein erneuter Import aktualisiert denselben Termin.
 */
final class Kalenderdatei
{
    private const string ZEITZONE = 'Europe/Berlin';

    /** Regeln für Europe/Berlin seit 1996 (EU-Sommerzeit), RFC 5545, 3.6.5 */
    private const array VTIMEZONE = [
        'BEGIN:VTIMEZONE',
        'TZID:Europe/Berlin',
        'BEGIN:DAYLIGHT',
        'TZOFFSETFROM:+0100',
        'TZOFFSETTO:+0200',
        'TZNAME:CEST',
        'DTSTART:19700329T020000',
        'RRULE:FREQ=YEARLY;BYMONTH=3;BYDAY=-1SU',
        'END:DAYLIGHT',
        'BEGIN:STANDARD',
        'TZOFFSETFROM:+0200',
        'TZOFFSETTO:+0100',
        'TZNAME:CET',
        'DTSTART:19701025T030000',
        'RRULE:FREQ=YEARLY;BYMONTH=10;BYDAY=-1SU',
        'END:STANDARD',
        'END:VTIMEZONE',
    ];

    public function erzeugen(Termin $termin, \DateTimeImmutable $jetzt): string
    {
        $id = $termin->getId() ?? throw new \LogicException('Eine Kalenderdatei gibt es nur für gespeicherte Termine.');
        $stelle = $termin->getSichtung()->getStellenansicht();
        $beginn = $termin->getBeginn();

        $zeilen = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//Jobfinder//Termine//DE',
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
            ...self::VTIMEZONE,
            'BEGIN:VEVENT',
            \sprintf('UID:termin-%d-%d@jobfinder', $id, $termin->getErstelltAm()->getTimestamp()),
            'DTSTAMP:'.$jetzt->setTimezone(new \DateTimeZone('UTC'))->format('Ymd\THis\Z'),
            'SEQUENCE:'.max(0, $termin->getGeaendertAm()->getTimestamp() - $termin->getErstelltAm()->getTimestamp()),
        ];

        if ($termin->istGanztaegig()) {
            $zeilen[] = 'DTSTART;VALUE=DATE:'.$beginn->format('Ymd');
            $zeilen[] = 'DTEND;VALUE=DATE:'.$beginn->modify('+1 day')->format('Ymd');
        } else {
            $zeilen[] = 'DTSTART;TZID='.self::ZEITZONE.':'.$beginn->format('Ymd\THis');
            if (null !== $termin->getDauerMinuten()) {
                // Über UTC gerechnet: Die Dauer ist verstrichene Zeit, auch über einen Wechsel der Sommerzeit hinweg
                $ende = $beginn->setTimezone(new \DateTimeZone('UTC'))
                    ->modify(\sprintf('+%d minutes', $termin->getDauerMinuten()))
                    ->setTimezone(new \DateTimeZone(self::ZEITZONE));
                $zeilen[] = 'DTEND;TZID='.self::ZEITZONE.':'.$ende->format('Ymd\THis');
            }
        }

        $zeilen[] = 'SUMMARY:'.self::text(\sprintf('%s: %s – %s', $termin->getArt()->bezeichnung(), $stelle->getTitel(), $stelle->getFirma()));
        if (null !== $termin->getOrt()) {
            $zeilen[] = 'LOCATION:'.self::text($termin->getOrt());
        }
        if (null !== $termin->getLink()) {
            $zeilen[] = 'URL:'.$termin->getLink();
        }
        if (null !== $termin->getNotiz()) {
            $zeilen[] = 'DESCRIPTION:'.self::text($termin->getNotiz());
        }
        $zeilen[] = 'END:VEVENT';
        $zeilen[] = 'END:VCALENDAR';

        return implode('', array_map(static fn (string $zeile): string => self::falten($zeile)."\r\n", $zeilen));
    }

    /**
     * Dateiname zum Herunterladen, z. B. „termin-2026-12-21-gespraech.ics“.
     */
    public static function dateiname(Termin $termin): string
    {
        return \sprintf('termin-%s-%s.ics', $termin->getDatum()->format('Y-m-d'), $termin->getArt()->value);
    }

    /**
     * Wert vom Typ TEXT (RFC 5545, 3.3.11): Backslash, Semikolon und Komma maskiert, Zeilenumbrüche als \n.
     */
    private static function text(string $text): string
    {
        $text = str_replace(['\\', ';', ','], ['\\\\', '\;', '\\,'], $text);

        return str_replace(["\r\n", "\r", "\n"], '\\n', $text);
    }

    /**
     * Faltet eine Zeile nach höchstens 75 Oktetten (RFC 5545, 3.1), nie mitten in einem UTF-8-Zeichen. Folgezeilen
     * beginnen mit einem Leerzeichen, das zählt mit.
     */
    private static function falten(string $zeile): string
    {
        $teile = [];
        $teil = '';
        $grenze = 75;
        foreach (mb_str_split($zeile, 1, 'UTF-8') as $zeichen) {
            if (\strlen($teil) + \strlen($zeichen) > $grenze) {
                $teile[] = $teil;
                $teil = '';
                $grenze = 74;
            }
            $teil .= $zeichen;
        }
        $teile[] = $teil;

        return implode("\r\n ", $teile);
    }
}
