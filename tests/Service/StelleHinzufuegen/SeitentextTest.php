<?php

declare(strict_types=1);

namespace App\Tests\Service\StelleHinzufuegen;

use App\Service\StelleHinzufuegen\Seitentext;
use PHPUnit\Framework\TestCase;

/**
 * Aus dem HTML einer abgerufenen Seite wird lesbarer Text (Konzept § 4.3 „Manuell“, URL): ohne Skripte, Stile,
 * Navigation, Formulare und Fuß, mit Überschriften und Listen als Markdown, im richtigen Zeichensatz.
 */
final class SeitentextTest extends TestCase
{
    private const string FIXTURES = __DIR__.'/../../Fixtures/manuell/';

    public function testMachtAusDerKarriereseiteLesbarenText(): void
    {
        $text = Seitentext::ausHtml(self::fixture('karriereseite.html'));

        self::assertSame(<<<'TEXT'
            # PHP-Entwickler (m/w/d) Symfony

            - Beispiel Software GmbH
            - 82377 Penzberg · Hybrid (2 Tage Homeoffice pro Woche)
            - Vollzeit, unbefristet
            - 55.000 € – 70.000 € pro Jahr

            ## Über uns

            Die Beispiel Software GmbH entwickelt seit 2009 Software für die Logistik. Unser Team aus 40 Menschen sitzt in Penzberg, eine halbe Stunde südlich von München.

            ## Deine Aufgaben

            - Du entwickelst unsere Plattform mit PHP 8 und Symfony weiter.
            - Du entwirfst REST-APIs und sorgst für saubere Schnittstellen zu unseren Partnern.
            - Du schreibst Tests mit PHPUnit und reviewst den Code deiner Kolleginnen und Kollegen.

            ## Dein Profil

            - Mehrere Jahre Erfahrung mit PHP, idealerweise mit Symfony oder Laravel
            - Sicher im Umgang mit PostgreSQL und Docker
            - Gute Deutschkenntnisse (mindestens C1)

            ## Was wir bieten

            30 Tage Urlaub, ein Jobrad, eine betriebliche Altersvorsorge
            und ein Weiterbildungsbudget von 1.500 € im Jahr.

            Arbeitszeit | 40 Stunden, Gleitzeit
            Start | ab sofort

            ## Kontakt

            Deine Ansprechpartnerin: Erika Muster, kontakt@example.org, Telefon +49 000 0000000
            TEXT, $text);
    }

    public function testLaesstSkripteStileNavigationFormulareUndVersteckteTeileWeg(): void
    {
        $text = Seitentext::ausHtml(self::fixture('karriereseite.html'));

        foreach (['dataLayer', 'JobPosting', 'font-family', 'CSS-Inhalt', 'Alle Stellen', 'Menü öffnen', 'Cookies', 'Jetzt bewerben', 'Lebenslauf', 'Impressum', 'Zählpixel', 'Vorlage', 'SVG-Text'] as $nichtImText) {
            self::assertStringNotContainsString($nichtImText, $text);
        }
    }

    public function testLiestDenZeichensatzAusDemMetaTag(): void
    {
        $text = Seitentext::ausHtml(self::fixture('jobboerse-latin1.html'));

        // Die Navigation steht hier in einer Tabellenzelle, nicht in <nav>, und bleibt deshalb stehen.
        self::assertStringContainsString("Startseite | Suche | Login\n\n# Sachbearbeiter Buchhaltung (m/w/d)\n\nMusterhandel Süd GmbH & Co. KG\nEinsatzort: 86150 Augsburg\nVeröffentlicht am 01.12.2026\n\n", $text);
        self::assertStringContainsString("Ihre Aufgaben:\n\n- Kreditoren- und Debitorenbuchhaltung\n- Vorbereitung der Monats- und Jahresabschlüsse\n- Abstimmung von Konten über DATEV\n\nIhr Profil:", $text);
        self::assertStringContainsString("Arbeitszeit: | Teilzeit (30 Std.)\nGehalt: | nach Vereinbarung", $text);
        self::assertTrue(mb_check_encoding($text, 'UTF-8'));
    }

    public function testDerZeichensatzAusDemHeaderGehtVor(): void
    {
        $html = mb_convert_encoding('<!DOCTYPE html><html><head><meta charset="utf-8"></head><body><p>Größe</p></body></html>', 'ISO-8859-1', 'UTF-8');

        self::assertSame('Größe', Seitentext::ausHtml($html, 'iso-8859-1'));
    }

    public function testUnbekannterZeichensatzImHeaderWirdIgnoriert(): void
    {
        self::assertSame('Größe', Seitentext::ausHtml('<p>Größe</p>', 'gibt-es-nicht'));
    }

    public function testSeiteNurMitJavascriptErgibtKaumText(): void
    {
        $text = Seitentext::ausHtml(self::fixture('nur-javascript.html'));

        self::assertSame("# Jobsuche\n\nWird geladen …", $text);
    }

    public function testOhneH1WirdDerSeitentitelZurUeberschrift(): void
    {
        $text = Seitentext::ausHtml('<html><head><title> Koch (m/w/d)  – Gasthof Muster </title></head><body><p>Wir suchen dich.</p></body></html>');

        self::assertSame("# Koch (m/w/d) – Gasthof Muster\n\nWir suchen dich.", $text);
    }

    public function testLeereUeberschriftenUndListenpunkteFallenWeg(): void
    {
        $text = Seitentext::ausHtml('<h1>Titel</h1><h2> </h2><ul><li></li><li>Punkt</li></ul><p></p><p>Ende</p>');

        self::assertSame("# Titel\n\n- Punkt\n\nEnde", $text);
    }

    public function testKaputtesHtmlWirdTrotzdemGelesen(): void
    {
        self::assertSame("Anzeige\n\n- eins\n- zwei", Seitentext::ausHtml('<div><p>Anzeige<ul><li>eins<li>zwei</div></span>'));
    }

    public function testEinfacherTextBleibtTextMitNormalisiertenZeilen(): void
    {
        self::assertSame("Zeile eins\n\nZeile zwei", Seitentext::ausText("  Zeile   eins \r\n\r\n\r\n\tZeile zwei  \n"));
    }

    public function testEinfacherTextImZeichensatzAusDemHeader(): void
    {
        self::assertSame('Größe', Seitentext::ausText(mb_convert_encoding('Größe', 'ISO-8859-1', 'UTF-8'), 'ISO-8859-1'));
    }

    public function testEinfacherTextOhneZeichensatzUndKeinUtf8GiltAlsWindows1252(): void
    {
        self::assertSame('Größe – 5 €', Seitentext::ausText(mb_convert_encoding('Größe – 5 €', 'Windows-1252', 'UTF-8')));
    }

    private static function fixture(string $datei): string
    {
        return (string) file_get_contents(self::FIXTURES.$datei);
    }
}
