<?php

declare(strict_types=1);

namespace App\Tests\Service\AlertMail;

use App\Entity\Arbeitsmodell;
use App\Service\AlertMail\AngabenAusMail;
use App\Service\AlertMail\Mailinhalt;
use App\Service\AlertMail\StepstoneMail;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Einzelvorschläge von StepStone (#320): Mails mit genau einer Stelle, Titel, leere Zeile, Firma, Ort und Angaben
 * an festen Plätzen, der Link unter „Ich bin interessiert“, danach Fähigkeiten und Beschreibung. Gegen echte,
 * anonymisierte Mails aus tests/Fixtures/stepstone/ (Beschreibungen erfunden).
 */
final class StepstoneEinzelvorschlagTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function einzelvorschlaege(): iterable
    {
        yield 'einzelvorschlag' => ['einzelvorschlag'];
        yield 'ohne Firmengröße' => ['einzelvorschlag-ohne-firmengroesse'];
        yield 'mehrere Orte' => ['einzelvorschlag-mehrere-orte'];
        yield 'wenige Bewerber' => ['einzelvorschlag-wenige-bewerber'];
    }

    #[DataProvider('einzelvorschlaege')]
    public function testJederEinzelvorschlagErgibtGenauEineStelle(string $name): void
    {
        $gelesen = self::lesen($name);

        self::assertCount(1, $gelesen->stellen);
        self::assertSame(0, $gelesen->nichtGelesen);
        $stelle = $gelesen->stellen[0];
        self::assertSame(Arbeitsmodell::HomeofficeMoeglich, $stelle->arbeitsmodell);
        self::assertNull($stelle->link);
        self::assertMatchesRegularExpression('#^https://click\.stepstone\.de/f/a/anonym-einzel-\d1~~/AAAmIhA~/anonym~~$#', (string) $stelle->originalLink, 'Der Link unter „Ich bin interessiert“');
        self::assertNotNull($stelle->beschreibung);
        foreach ([...$stelle->ausschnitt, (string) $stelle->gehalt, $stelle->beschreibung] as $text) {
            self::assertDoesNotMatchRegularExpression('/vor \d+ Tag|Bewerber\*in|interessiert|Hallo|https?:|Stellenbeschreibung findest|melden/u', $text);
        }
    }

    public function testEinzelvorschlagMitAbgeschnittenemTitelUndAllenAngaben(): void
    {
        $stelle = self::stelle('einzelvorschlag');

        self::assertSame('(Senior) Software Engineer Frontend & Application Development (m/f/d)', $stelle->titel, 'Der volle Titel aus der Vorschauzeile');
        self::assertSame('Muster Medizintechnik', $stelle->firma);
        self::assertSame('München', $stelle->ort);
        self::assertSame(['München'], $stelle->orte);
        self::assertSame(['1000+ Mitarbeiter', 'Feste Anstellung', 'Homeoffice möglich, Vollzeit', 'Top-Fähigkeiten: SCSS - TypeScript - ReactJS - Library - Git'], $stelle->ausschnitt);
        self::assertSame('61.000 - 86.000 €/Jahr (geschätzt für Vollzeit)', $stelle->gehalt);
        self::assertSame('https://click.stepstone.de/f/a/anonym-einzel-11~~/AAAmIhA~/anonym~~', $stelle->originalLink);
        self::assertSame(
            "Introduction\nMuster Medizintechnik builds software for clinics. We are looking for a developer for our team in Munich.\n\n"
            ."Your tasks\nDevelop web applications with TypeScript and React\nMaintain our shared component library\nReview code and write automated tests\n\n"
            ."Your profile\nDegree in computer science or comparable experience\nSeveral years of experience with TypeScript and React\nGood command of English, German is a plus\n\n"
            ."We offer\n30 days of vacation\nFlexible working hours and hybrid work",
            $stelle->beschreibung,
        );
    }

    /**
     * Die Kennung kommt aus dem Titel im Text, damit derselbe Vorschlag in einem Job-Alert (dort ebenso abgeschnitten)
     * dieselbe Anzeige trifft.
     */
    public function testDieKennungKommtAusDemTitelImText(): void
    {
        $stelle = self::stelle('einzelvorschlag');

        self::assertSame(AngabenAusMail::kennung('Muster Medizintechnik', '(Senior) Software Engineer Frontend & Appl...', 'München'), $stelle->externeId);
    }

    public function testFehlendeFirmengroesseVerschiebtNichts(): void
    {
        $stelle = self::stelle('einzelvorschlag-ohne-firmengroesse');

        self::assertSame('Senior Software Engineer (all genders)', $stelle->titel);
        self::assertSame('Muster Bausoftware GmbH', $stelle->firma);
        self::assertSame(['München'], $stelle->orte);
        self::assertSame(['Feste Anstellung', 'Homeoffice möglich, Vollzeit', 'Top-Fähigkeiten: TypeScript - Nodejs - ReactJS - Postgre-SQL - Software Development'], $stelle->ausschnitt);
        self::assertSame('58.000 - 79.000 €/Jahr (geschätzt für Vollzeit)', $stelle->gehalt);
        self::assertStringStartsWith("Your role\nMuster Bausoftware is a platform for construction sites.\nJoin us in our offices in Berlin or Munich.\n\nAs a Senior", (string) $stelle->beschreibung);
        self::assertStringEndsWith("Our benefits\nHybrid work model: 3 days in the office and 2 days wherever you work best\nLearning budget", (string) $stelle->beschreibung);
        self::assertStringNotContainsString("\n\n\n", (string) $stelle->beschreibung, 'Mehrere leere Zeilen trennen einen Absatz.');
    }

    public function testMehrereOrteOhneGehalt(): void
    {
        $stelle = self::stelle('einzelvorschlag-mehrere-orte');

        self::assertSame('SAP Cloud Frontend/Fullstack Developer (m/w/d)', $stelle->titel);
        self::assertSame('Muster Beratung', $stelle->firma);
        self::assertSame('Berlin, Düsseldorf, Frankfurt am Main...', $stelle->ort);
        self::assertSame(['Berlin', 'Düsseldorf'], $stelle->orte);
        self::assertNull($stelle->gehalt);
        self::assertSame(['10000+ Mitarbeiter', 'Feste Anstellung', 'Homeoffice möglich, Vollzeit', 'Top-Fähigkeiten: Fullstack - SAPUI5 - JavaScript - Webanwendung - SAP HANA'], $stelle->ausschnitt);
        self::assertStringStartsWith("Einleitung\nBei Muster Beratung entwickelst du", (string) $stelle->beschreibung);
    }

    /**
     * Beginnt der volle Titel nicht wie der abgeschnittene, bleibt der aus dem Text; Werbezeilen vor „Ich bin
     * interessiert“ fallen weg.
     */
    public function testWenigeBewerberMitAbweichendemVollenTitel(): void
    {
        $stelle = self::stelle('einzelvorschlag-wenige-bewerber');

        self::assertSame('Software-Entwickler:in in C# /.NET mit DevOps...', $stelle->titel);
        self::assertSame('Muster Leiterplatten GmbH', $stelle->firma);
        self::assertSame('81673 München', $stelle->ort);
        self::assertSame(['Feste Anstellung', 'Homeoffice möglich, Vollzeit', 'Top-Fähigkeiten: ASP.NET MVC - Entity Framework - .NET - C# - DevExpress'], $stelle->ausschnitt);
        self::assertSame('50.000 - 75.000 €/Jahr (geschätzt für Vollzeit)', $stelle->gehalt);
        self::assertStringEndsWith("Profil\nBerufserfahrung mit C# und .NET\nGute Deutschkenntnisse", (string) $stelle->beschreibung);
    }

    public function testOhneHtmlTeilBleibtDerTitelAusDemText(): void
    {
        $gelesen = StepstoneMail::lesen(self::text('einzelvorschlag'));

        self::assertSame('(Senior) Software Engineer Frontend & Appl...', $gelesen->stellen[0]->titel);
    }

    public function testEinVollerTitelImTextBleibtAuchMitVorschauzeile(): void
    {
        $html = '<span style="display: none;">Senior Software Engineer (all genders) und mehr</span>';

        $gelesen = StepstoneMail::lesen(self::text('einzelvorschlag-ohne-firmengroesse'), $html);

        self::assertSame('Senior Software Engineer (all genders)', $gelesen->stellen[0]->titel);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function unlesbar(): iterable
    {
        yield 'ohne Alter der Anzeige' => ["vor 7 Tagen\n", "\n"];
        yield 'ohne Firma' => ["Muster Medizintechnik\n", "\n"];
        yield 'ohne Ort' => ["Muster Medizintechnik\nMünchen\n", "Muster Medizintechnik\n\n"];
        yield 'ohne leere Zeile nach dem Titel' => ["Appl...\n\nMuster", "Appl...\nMuster"];
        yield 'Link auf einen anderen Host' => ['https://click.stepstone.de/f/a/anonym-einzel-11', 'https://click.example.org/f/a/anonym-einzel-11'];
        yield 'Link per http' => ['https://click.stepstone.de/f/a/anonym-einzel-11', 'http://click.stepstone.de/f/a/anonym-einzel-11'];
    }

    /**
     * Lässt sich aus einem Einzelvorschlag keine Stelle lesen, landet er wie bisher unter „nicht erkannt“.
     */
    #[DataProvider('unlesbar')]
    public function testUnlesbarerEinzelvorschlagErgibtKeineStelle(string $suchen, string $ersetzen): void
    {
        $text = str_replace("\r\n", "\n", self::text('einzelvorschlag'));
        self::assertSame(1, substr_count($text, $suchen));

        $gelesen = StepstoneMail::lesen(str_replace($suchen, $ersetzen, $text));

        self::assertSame([], $gelesen->stellen);
        self::assertSame(0, $gelesen->nichtGelesen);
    }

    public function testOhneFussZeileBleibtDieStelleOhneBeschreibung(): void
    {
        $text = str_replace("\r\n", "\n", self::text('einzelvorschlag'));
        $text = (string) preg_replace('/Die vollständige Stellenbeschreibung.*$/su', '', $text);

        $stelle = StepstoneMail::lesen($text)->stellen[0];

        self::assertNull($stelle->beschreibung);
        self::assertSame('61.000 - 86.000 €/Jahr (geschätzt für Vollzeit)', $stelle->gehalt);
    }

    public function testLinksImTextDerBeschreibungFallenWeg(): void
    {
        $text = str_replace("\r\n", "\n", self::text('einzelvorschlag'));
        $text = str_replace("We offer\n", "We offer\nhttps://click.stepstone.de/f/a/anonym-einzel-19~~/AAAmIhA~/anonym~~\nMehr unter https://example.org/jobs?id=1 im Netz\n", $text);

        $beschreibung = (string) StepstoneMail::lesen($text)->stellen[0]->beschreibung;

        self::assertStringNotContainsString('https', $beschreibung);
        self::assertStringContainsString("We offer\nMehr unter im Netz\n30 days", $beschreibung);
    }

    public function testJobAlertsWerdenWieBisherGelesen(): void
    {
        self::assertCount(9, StepstoneMail::lesen(self::text('alert'))->stellen);
        self::assertNull(StepstoneMail::lesen(self::text('alert'))->stellen[0]->beschreibung);
        self::assertSame([], StepstoneMail::lesen(self::text('ohne-stelle'))->stellen);
    }

    private static function lesen(string $name): \App\Service\AlertMail\GeleseneStellen
    {
        $inhalt = self::inhalt($name);

        return StepstoneMail::lesen((string) $inhalt->text, $inhalt->html);
    }

    private static function stelle(string $name): AngabenAusMail
    {
        $stellen = self::lesen($name)->stellen;
        self::assertCount(1, $stellen);

        return $stellen[0];
    }

    private static function text(string $name): string
    {
        $text = self::inhalt($name)->text;
        self::assertNotNull($text);

        return $text;
    }

    private static function inhalt(string $name): Mailinhalt
    {
        $roh = file_get_contents(__DIR__.'/../../Fixtures/stepstone/'.$name.'.eml');
        self::assertIsString($roh);

        return Mailinhalt::ausRoh($roh);
    }
}
