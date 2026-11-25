<?php

declare(strict_types=1);

namespace App\Tests\Service\Testdaten;

use App\Service\Testdaten\Anonymisierung;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AnonymisierungTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function mailadressen(): iterable
    {
        yield 'Name im lokalen Teil' => ['Schreib an erika.mustermann@firma-x.de!', 'Schreib an kontakt@example.org!'];
        yield 'Funktionsadresse' => ['Bewerbung-DuesseldorfFS@dis-ag.com', 'kontakt@example.org'];
        yield 'mehrere' => ['a@b.de oder c.d@e.co.uk', 'kontakt@example.org oder kontakt@example.org'];
    }

    #[DataProvider('mailadressen')]
    public function testErsetztMailadressen(string $text, string $erwartet): void
    {
        self::assertSame($erwartet, (new Anonymisierung())->text($text));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function telefonnummern(): iterable
    {
        yield 'international mit Leerzeichen' => ['+49 211 17929802'];
        yield 'international ohne Leerzeichen' => ['+4971122249'];
        yield 'mit 0049' => ['0049 89 1234567'];
        yield 'mit (0)' => ['+49 (0) 89 123 456-0'];
        yield 'national mit Schrägstrich' => ['0421 / 989 829 20'];
        yield 'Durchwahl mit Bindestrich' => ['03 65 / 8 39 93 - 0'];
        yield 'Mobil' => ['01608331966'];
        yield 'Vorwahl in Klammern' => ['(089) 12 34 56'];
        yield 'über Zeilenumbruch' => ["+49 231\n39721006"];
    }

    #[DataProvider('telefonnummern')]
    public function testErsetztTelefonnummern(string $nummer): void
    {
        $text = "Tel.: {$nummer}, wir freuen uns.";

        self::assertSame('Tel.: '.Anonymisierung::TELEFON.', wir freuen uns.', (new Anonymisierung())->text($text));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function keineTelefonnummern(): iterable
    {
        yield 'Datum ISO' => ['Beginn 2026-11-20'];
        yield 'Datum deutsch' => ['ab 01.01.2027'];
        yield 'Referenznummer' => ['10001-1004048536-S'];
        yield 'PLZ und Ort' => ['01067 Dresden'];
        yield 'Betrag' => ['3.500,00 € brutto, 48000 im Jahr'];
        yield 'Spanne' => ['0 - 3 Jahre Erfahrung'];
        yield 'kurze Nummer' => ['Zimmer 0123'];
        yield 'Zeitraum' => ['von 08:00 - 17:00 Uhr'];
    }

    #[DataProvider('keineTelefonnummern')]
    public function testLaesstAndereZahlenStehen(string $text): void
    {
        self::assertSame($text, (new Anonymisierung())->text($text));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function namen(): iterable
    {
        yield 'Frau mit Vor- und Nachname' => ['Fragen an Frau Ela Temizsoy.', 'Fragen an Frau Muster.'];
        yield 'Herr mit Nachname' => ['Ihr Kontakt: Herr Müller-Lüdenscheidt', 'Ihr Kontakt: Herr Muster'];
        yield 'Herr mit Titel' => ['Herr Dr. Hans Schmidt hilft', 'Herr Muster hilft'];
        yield 'Ansprechpartner nächste Zeile' => ["**Ansprechpartner**\n\nJekaterina Spiridonova\nTeamleitung", "**Ansprechpartner**\n\nErika Muster\nTeamleitung"];
        yield 'Ansprechpartnerin mit Doppelpunkt' => ['Ansprechpartnerin: Anna Beispiel', 'Ansprechpartnerin: Erika Muster'];
        yield 'Ansprechperson' => ['Deine Ansprechperson Max Meier', 'Deine Ansprechperson Erika Muster'];
        yield 'ich bin mit Vorname' => ['Hi, ich bin Anika - Deine Expertin.', 'Hi, ich bin Erika - Deine Expertin.'];
        yield 'Ich bin mit Komma' => ['Ich bin Max, dein Recruiter.', 'Ich bin Erika, dein Recruiter.'];
        yield 'erkannter Vorname später mit Nachname' => [
            "## Kontakt\n\nHi, ich bin Anika - Deine Expertin für alle Fragen.\n\nAnika Hindriks  \n**TEL.:**",
            "## Kontakt\n\nHi, ich bin Erika - Deine Expertin für alle Fragen.\n\nErika Muster  \n**TEL.:**",
        ];
        yield 'Name nach Anrede später ohne Anrede' => [
            'Frau Ela Temizsoy freut sich. Ela Temizsoy antwortet schnell, Temizsoy sowieso.',
            'Frau Muster freut sich. Erika Muster antwortet schnell, Muster sowieso.',
        ];
        yield 'Name nach Ansprechpartner später allein' => [
            "Ansprechpartner: Jekaterina Spiridonova\nJekaterina freut sich auf Dich.",
            "Ansprechpartner: Erika Muster\nErika freut sich auf Dich.",
        ];
        yield 'Bildnachweis mit @' => ['Bild in der Anzeige: @ Lena Beispielfrau', 'Bild in der Anzeige: @ Erika Muster'];
        yield 'Foto mit ©' => ['Foto: © Jonas Probe', 'Foto: © Erika Muster'];
        yield '© vor dem Namen' => ['© Jonas Probe 2025', '© Erika Muster 2025'];
        yield 'Name aus Bildnachweis später allein' => [
            'Bildnachweis: Lena Beispielfrau. Danke an Beispielfrau.',
            'Bildnachweis: Erika Muster. Danke an Muster.',
        ];
        yield 'Firma mit Vor- und Nachname' => ['TP Personal Consult Thomas Beispiel', 'TP Personal Consult Erika Muster'];
        yield 'bekannter Vorname mit Nachname im Text' => ['Bei Fragen hilft Sabine Probe-Muster gern.', 'Bei Fragen hilft Erika Muster gern.'];
    }

    #[DataProvider('namen')]
    public function testErsetztNamenVonAnsprechpartnern(string $text, string $erwartet): void
    {
        self::assertSame($erwartet, (new Anonymisierung())->text($text));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function keineNamen(): iterable
    {
        yield 'Ansprechpartner ohne Namen' => ['Ansprechpartner für Fragen zum Ablauf ist das Team.'];
        yield 'Frau im Gendersternchen-Kontext' => ['Wir suchen Frau oder Mann (m/w/d).'];
        yield 'ich bin ohne Namen' => ['Ich bin Ihr Ansprechpartner. Ich bin Teil des Teams.'];
        yield 'Vorname im Bindestrich-Namen' => ['Max-Planck-Institut für Psychiatrie'];
        yield 'Firma mit Familienname' => ['Gebrüder Peters VerwaltungsGmbH'];
        yield 'Vorname ohne Nachname' => ['Thomas, Sabine und das Team'];
        yield '© mit Firma' => ['© Beispiel GmbH 2025'];
        yield 'Bildung ist kein Bild' => ['Bildungsurlaub: Fünf Tage im Jahr'];
    }

    #[DataProvider('keineNamen')]
    public function testLaesstTextOhneNamenStehen(string $text): void
    {
        self::assertSame($text, (new Anonymisierung())->text($text));
    }

    public function testAnonymisiertVerschachtelteJsonDatenUndLaesstAndereWerteUnveraendert(): void
    {
        $daten = json_decode(<<<'JSON'
            {
              "referenznummer": "10001-1004048536-S",
              "gehaltsspanneVon": 48000.0,
              "homeofficemoeglich": true,
              "leer": {},
              "stellenlokationen": [{"adresse": {"plz": "81673"}, "breite": 48.13}],
              "stellenangebotsBeschreibung": "Mail an a.b@c.de, Tel. 089 1234567"
            }
            JSON);

        $ergebnis = (new Anonymisierung())->daten($daten);

        self::assertInstanceOf(\stdClass::class, $ergebnis);
        self::assertSame('10001-1004048536-S', $ergebnis->referenznummer);
        self::assertSame(48000.0, $ergebnis->gehaltsspanneVon);
        self::assertTrue($ergebnis->homeofficemoeglich);
        self::assertEquals(new \stdClass(), $ergebnis->leer);
        self::assertIsArray($ergebnis->stellenlokationen);
        $lokation = $ergebnis->stellenlokationen[0] ?? null;
        self::assertInstanceOf(\stdClass::class, $lokation);
        self::assertInstanceOf(\stdClass::class, $lokation->adresse);
        self::assertSame('81673', $lokation->adresse->plz);
        self::assertSame('Mail an kontakt@example.org, Tel. '.Anonymisierung::TELEFON, $ergebnis->stellenangebotsBeschreibung);
    }

    public function testAnonymisiertAuchSchluesselVonObjekten(): void
    {
        $daten = json_decode('{"facetten": {"arbeitgeber": {"Consult Thomas Beispiel": 6, "Beispiel GmbH": 2}}}');

        $ergebnis = (new Anonymisierung())->daten($daten);

        self::assertInstanceOf(\stdClass::class, $ergebnis);
        self::assertInstanceOf(\stdClass::class, $ergebnis->facetten);
        self::assertInstanceOf(\stdClass::class, $ergebnis->facetten->arbeitgeber);
        self::assertSame(['Consult Erika Muster' => 6, 'Beispiel GmbH' => 2], get_object_vars($ergebnis->facetten->arbeitgeber));
    }

    public function testIstIdempotent(): void
    {
        $anonymisierung = new Anonymisierung();
        $einmal = $anonymisierung->text("Frau Ela Temizsoy, ela@x.de, +49 231 39721006\nAnsprechpartner: Max Meier");

        self::assertSame($einmal, $anonymisierung->text($einmal));
    }
}
