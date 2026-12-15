<?php

declare(strict_types=1);

namespace App\Tests\Service\Termin;

use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Entity\Termin;
use App\Entity\TerminArt;
use App\Service\Termin\Kalenderdatei;
use App\Service\Termin\TerminAngaben;
use PHPUnit\Framework\TestCase;

/**
 * Kalenderdatei eines Termins (#212, Konzept § 4.11): iCalendar nach RFC 5545, Zeiten in Europe/Berlin, Titel
 * „Art: Stellentitel – Firma“, feste UID.
 */
final class KalenderdateiTest extends TestCase
{
    private const string JETZT = '2026-12-15 12:30:00';

    public function testTerminMitUhrzeitUndDauer(): void
    {
        $termin = $this->termin(TerminArt::Gespraech, '2026-12-21', '10:30', 90, 'Musterstraße 1, Augsburg', 'Mappe mitbringen');

        $datei = $this->kalenderdatei()->erzeugen($termin, self::zeit('2026-12-15 13:45:10'));

        self::assertSame(
            [
                'BEGIN:VCALENDAR',
                'VERSION:2.0',
                'PRODID:-//Jobfinder//Termine//DE',
                'CALSCALE:GREGORIAN',
                'METHOD:PUBLISH',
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
                'BEGIN:VEVENT',
                'UID:termin-17-1797334200@jobfinder',
                'DTSTAMP:20261215T124510Z',
                'SEQUENCE:0',
                'DTSTART;TZID=Europe/Berlin:20261221T103000',
                'DTEND;TZID=Europe/Berlin:20261221T120000',
                'SUMMARY:Gespräch: PHP-Entwickler (m/w/d) – Beispiel GmbH',
                'LOCATION:Musterstraße 1\, Augsburg',
                'DESCRIPTION:Mappe mitbringen',
                'END:VEVENT',
                'END:VCALENDAR',
            ],
            self::zeilen($datei),
        );
        self::assertStringEndsWith("END:VCALENDAR\r\n", $datei, 'Jede Zeile endet mit CRLF.');
        self::assertSame(0, preg_match("/(?<!\r)\n/", $datei), 'Kein Zeilenende ohne CR.');
    }

    public function testGanztaegigerTerminOhneOrtUndNotiz(): void
    {
        $termin = $this->termin(TerminArt::Frist, '2026-12-31');

        $zeilen = self::zeilen($this->kalenderdatei()->erzeugen($termin, self::zeit(self::JETZT)));

        self::assertContains('DTSTART;VALUE=DATE:20261231', $zeilen);
        self::assertContains('DTEND;VALUE=DATE:20270101', $zeilen, 'Ganztägig endet am Folgetag (exklusiv).');
        self::assertContains('SUMMARY:Frist: PHP-Entwickler (m/w/d) – Beispiel GmbH', $zeilen);
        foreach ($zeilen as $zeile) {
            self::assertDoesNotMatchRegularExpression('/^(LOCATION|DESCRIPTION|URL)[:;]/', $zeile);
        }
    }

    public function testMitUhrzeitOhneDauerHatKeinEnde(): void
    {
        $termin = $this->termin(TerminArt::Nachfassen, '2026-07-01', '09:00');

        $zeilen = self::zeilen($this->kalenderdatei()->erzeugen($termin, self::zeit(self::JETZT)));

        self::assertContains('DTSTART;TZID=Europe/Berlin:20260701T090000', $zeilen);
        self::assertSame([], preg_grep('/^DTEND/', $zeilen));
        self::assertContains('SUMMARY:Nachfassen: PHP-Entwickler (m/w/d) – Beispiel GmbH', $zeilen);
    }

    public function testDauerUeberMitternachtUndDenWechselZurSommerzeit(): void
    {
        // Am 28.03.2027 springt die Uhr um 02:00 auf 03:00; 01:30 + 60 Minuten ist 03:30 Ortszeit
        $termin = $this->termin(TerminArt::Sonstiges, '2027-03-28', '01:30', 60);

        $zeilen = self::zeilen($this->kalenderdatei()->erzeugen($termin, self::zeit(self::JETZT)));

        self::assertContains('DTSTART;TZID=Europe/Berlin:20270328T013000', $zeilen);
        self::assertContains('DTEND;TZID=Europe/Berlin:20270328T033000', $zeilen);

        $spaet = $this->termin(TerminArt::Sonstiges, '2026-12-31', '23:30', 120);
        self::assertContains('DTEND;TZID=Europe/Berlin:20270101T013000', self::zeilen($this->kalenderdatei()->erzeugen($spaet, self::zeit(self::JETZT))));
    }

    public function testLinkAlsOrtStehtAuchAlsUrl(): void
    {
        $termin = $this->termin(TerminArt::Gespraech, '2026-12-21', '10:30', 30, 'https://meet.example.org/abc-def?x=1;y=2');

        $zeilen = self::zeilen($this->kalenderdatei()->erzeugen($termin, self::zeit(self::JETZT)));

        self::assertContains('LOCATION:https://meet.example.org/abc-def?x=1\;y=2', $zeilen);
        self::assertContains('URL:https://meet.example.org/abc-def?x=1;y=2', $zeilen);
    }

    public function testTextWirdMaskiertUndLangeZeilenGefaltet(): void
    {
        $notiz = "Fragen: Gehalt; Homeoffice, Team\\Projekte\r\nZweite Zeile mit Umlauten äöüß ".str_repeat('Überlänge ', 12);
        $termin = $this->termin(TerminArt::Gespraech, '2026-12-21', notiz: $notiz);

        $datei = $this->kalenderdatei()->erzeugen($termin, self::zeit(self::JETZT));

        foreach (explode("\r\n", $datei) as $zeile) {
            self::assertLessThanOrEqual(75, \strlen($zeile), 'Keine Zeile über 75 Oktette: '.$zeile);
            self::assertTrue(mb_check_encoding($zeile, 'UTF-8'), 'Gefaltet wird nicht mitten in einem Zeichen.');
        }
        $erwartet = 'DESCRIPTION:Fragen: Gehalt\; Homeoffice\, Team\\\\Projekte\nZweite Zeile mit Umlauten äöüß '.rtrim(str_repeat('Überlänge ', 12));
        self::assertContains($erwartet, self::zeilen($datei));
    }

    public function testUidBleibtBeimAendernUndSequenceSteigt(): void
    {
        $termin = $this->termin(TerminArt::Gespraech, '2026-12-21', '10:30');
        $vorher = self::zeilen($this->kalenderdatei()->erzeugen($termin, self::zeit(self::JETZT)));

        $angaben = TerminAngaben::aus($termin);
        $angaben->uhrzeit = new \DateTimeImmutable('14:00');
        $termin->aendern($angaben, self::zeit('2026-12-16 08:00:00'));
        $nachher = self::zeilen($this->kalenderdatei()->erzeugen($termin, self::zeit(self::JETZT)));

        self::assertSame(preg_grep('/^UID:/', $vorher), preg_grep('/^UID:/', $nachher));
        self::assertContains('SEQUENCE:0', $vorher);
        self::assertContains('SEQUENCE:70200', $nachher, 'Sekunden seit dem Anlegen: steigt mit jeder Änderung.');
        self::assertContains('DTSTART;TZID=Europe/Berlin:20261221T140000', $nachher);
    }

    public function testDateiname(): void
    {
        self::assertSame('termin-2026-12-21-gespraech.ics', Kalenderdatei::dateiname($this->termin(TerminArt::Gespraech, '2026-12-21')));
    }

    private function kalenderdatei(): Kalenderdatei
    {
        return new Kalenderdatei();
    }

    private function termin(TerminArt $art, string $datum, ?string $uhrzeit = null, ?int $dauer = null, ?string $ort = null, ?string $notiz = null): Termin
    {
        $sichtung = new Sichtung(new Jobsuchender('anna@example.org', self::zeit(self::JETZT)), new Stelle('Beispiel GmbH', 'PHP-Entwickler (m/w/d)', self::zeit(self::JETZT)), self::zeit(self::JETZT));
        $angaben = TerminAngaben::neu($art);
        $angaben->datum = new \DateTimeImmutable($datum);
        $angaben->uhrzeit = null === $uhrzeit ? null : new \DateTimeImmutable($uhrzeit);
        $angaben->dauerMinuten = $dauer;
        $angaben->ort = $ort;
        $angaben->notiz = $notiz;
        $termin = new Termin($sichtung, $angaben, self::zeit(self::JETZT));
        (new \ReflectionProperty(Termin::class, 'id'))->setValue($termin, 17);

        return $termin;
    }

    /**
     * Zeitpunkt in Europe/Berlin, unabhängig von der Zeitzone, mit der PHP läuft (die CI läuft in UTC).
     */
    private static function zeit(string $zeit): \DateTimeImmutable
    {
        return new \DateTimeImmutable($zeit, new \DateTimeZone('Europe/Berlin'));
    }

    /**
     * Die Zeilen der Datei, entfaltet (RFC 5545, 3.1).
     *
     * @return list<string>
     */
    private static function zeilen(string $datei): array
    {
        return explode("\r\n", rtrim(str_replace("\r\n ", '', $datei), "\r\n"));
    }
}
