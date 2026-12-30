<?php

declare(strict_types=1);

namespace App\Tests\Markdown;

use App\Markdown\Klartext;
use App\Service\Bewerbungsadresse\Bewerbungsadresssuche;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Reiner Text als Markdown (#320): Durch den Filter `markdown_to_html` erscheint genau der Text, ohne Auszeichnung.
 */
final class KlartextTest extends KernelTestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function zeilen(): iterable
    {
        yield 'Überschrift' => ['# Deine Aufgaben'];
        yield 'Überschrift ohne Leerzeichen' => ['#Aufgaben'];
        yield 'Zitat' => ['> Wir sind ein Team'];
        yield 'Aufzählung mit Strich' => ['- Erfahrung mit PHP'];
        yield 'Aufzählung mit Plus' => ['+ Obstkorb'];
        yield 'Aufzählung mit Stern' => ['* Homeoffice'];
        yield 'Nummerierte Liste' => ['1. Bewerbung'];
        yield 'Nummerierte Liste mit Klammer' => ['2) Gespräch'];
        yield 'Fett' => ['Wir bieten **viel**'];
        yield 'Kursiv' => ['Wir bieten *viel* und _mehr_'];
        yield 'Gendersternchen' => ['Entwickler*innen und Kolleg*innen'];
        yield 'Code' => ['Erfahrung mit `git` und ```Docker```'];
        yield 'Link' => ['Mehr [hier](https://example.org) und [dort][1]'];
        yield 'Linkverweis' => ['[1]: https://example.org'];
        yield 'Bild' => ['![Logo](https://example.org/logo.png)'];
        yield 'Automatischer Link' => ['<https://example.org> und <bewerbung@example.org>'];
        yield 'HTML' => ['<b>fett</b> <script>alert(1)</script>'];
        yield 'Zeichenreferenz' => ['Forschung &amp; Entwicklung &#64; &copy;'];
        yield 'Kaufmännisches Und' => ['Frontend & Application Development'];
        yield 'Backslash' => ['C:\\Programme\\ und \\* und Ende\\'];
        yield 'Unterstriche' => ['__init__ und _privat und snake_case'];
        yield 'Gleichheitszeichen' => ['= Summe'];
        yield 'Tilde' => ['~~~ Code'];
        yield 'Tabelle' => ['| A | B |'];
        yield 'C#' => ['C# /.NET und F#'];
        yield 'Betrag am Zeilenanfang' => ['61.000 - 86.000 €/Jahr'];
        yield 'Telefonnummer am Zeilenanfang' => ['+49 89 1234567'];
        yield 'Unterstreichung' => ['==='];
    }

    #[DataProvider('zeilen')]
    public function testDerTextErscheintOhneAuszeichnung(string $zeile): void
    {
        $html = self::alsHtml(Klartext::alsMarkdown($zeile));
        $dom = new Crawler($html);

        self::assertCount(1, $dom->filter('body > *'), $html);
        self::assertCount(1, $dom->filter('body > p'), $html);
        self::assertCount(0, $dom->filter('p *'), $html);
        self::assertSame($zeile, $dom->filter('p')->text(normalizeWhitespace: false));
    }

    public function testZeilenUndAbsaetzeBleiben(): void
    {
        $text = "Deine Aufgaben\n- Webanwendungen\n    eingerückt\n\nDein Profil\n1. Studium";

        $dom = new Crawler(self::alsHtml(Klartext::alsMarkdown($text)));

        $absaetze = $dom->filter('body > p');
        self::assertCount(2, $absaetze);
        self::assertCount(0, $dom->filter('ul, ol, pre, code, h1, h2'));
        self::assertSame("Deine Aufgaben\n- Webanwendungen\neingerückt", $absaetze->eq(0)->text(normalizeWhitespace: false));
        self::assertSame("Dein Profil\n1. Studium", $absaetze->eq(1)->text(normalizeWhitespace: false));
    }

    /**
     * Die Prüfungen auf dem Text der Stelle sehen Adressen unverändert, auch verschleierte.
     */
    public function testMailadressenBleibenLesbar(): void
    {
        $text = "Bitte sende deine Bewerbung an vor_name.nach_name@example.org.\nOder an jobs[at]example[dot]org.";

        $markdown = Klartext::alsMarkdown($text);

        self::assertSame($text, $markdown);
        $adressen = array_map(static fn ($fund): string => $fund->adresse, (new Bewerbungsadresssuche())->imText($markdown)->funde);
        self::assertSame(['vor_name.nach_name@example.org', 'jobs@example.org'], $adressen);
    }

    public function testUnverfaenglicherTextBleibtUnveraendert(): void
    {
        $text = "61.000 - 86.000 €/Jahr\n+49 89 1234567\nC# und .NET, Kolleg_innen, name[at]example[dot]org";

        self::assertSame($text, Klartext::alsMarkdown($text));
    }

    private static function alsHtml(string $markdown): string
    {
        return '<body>'.self::getContainer()->get('twig')->createTemplate('{{ beschreibung|markdown_to_html }}')->render(['beschreibung' => $markdown]).'</body>';
    }
}
