<?php

declare(strict_types=1);

namespace App\Tests\Twig;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Beschreibung einer Stelle als Markdown (#100): Filter `markdown_to_html` aus `twig/markdown-extra` mit der
 * Einstellung in `config/packages/twig_extra.yaml`. Fremdes HTML wird nicht ausgeführt, Links öffnen mit
 * `rel="noopener noreferrer"`.
 */
final class BeschreibungMarkdownTest extends KernelTestCase
{
    public function testBeschreibungAusDerBaErscheintMitUeberschriftenFettUndAufzaehlungen(): void
    {
        $html = self::alsHtml(self::baBeschreibung('details-19157-6sa2fhdmcq-S.json'));
        $dom = new Crawler($html);

        self::assertSame('Pflegefachkraft (m/w/d) für unsere Tagklinik Transition (junge Erwachsene)', $dom->filter('h1')->text());
        self::assertSame('KENNZIFFER: 312 | 9626', $dom->filter('h4')->text());
        self::assertSame(['Ihre Aufgaben', 'Ihr Profil'], \array_slice($dom->filter('h2')->each(static fn (Crawler $h): string => $h->text()), 0, 2));
        self::assertGreaterThanOrEqual(7, $dom->filter('h2 + ul')->first()->filter('li')->count());
        self::assertSame('Durchführung pflegetherapeutische Gruppen (Ziele-Bilanzgruppe, Interaktionsgruppe, soziales Kompetenztraining, Bepflanzungsprojekt)', $dom->filter('h2 + ul li')->first()->text());
        self::assertStringNotContainsString('##', $html);

        $avendis = new Crawler(self::alsHtml(self::baBeschreibung('details-10001-1004048536-S.json')));
        self::assertSame(['Deine Aufgaben', 'Dein Profil', 'Wir bieten'], $avendis->filter('p > strong')->each(static fn (Crawler $s): string => $s->text()));
        self::assertSame('Weiterentwicklung unseres Monitoringsystems openITCOCKPIT', $avendis->filter('ul li')->first()->text());
        self::assertStringNotContainsString('**', $avendis->html());
    }

    public function testEinzelneZeilenumbruecheBleibenErhalten(): void
    {
        // Aus der BA-Anzeige: Zeilen innerhalb eines Absatzes ohne Leerzeile dazwischen
        $html = self::alsHtml(self::baBeschreibung('details-10001-1004064778-S.json'));

        self::assertMatchesRegularExpression('~nicht die Ausnahme\.\s*<br\s*/?>\s*Menschen, die schnell denken~u', $html);
    }

    public function testReinerTextOhneMarkdownSiehtAusWieBisher(): void
    {
        $dom = new Crawler(self::alsHtml("Wir suchen Verstärkung.\nDeine Aufgaben: Symfony\n\nWir bieten: Obstkorb"));

        $absaetze = $dom->filter('p');
        self::assertCount(2, $absaetze);
        self::assertCount(1, $absaetze->first()->filter('br'), 'Der einzelne Zeilenumbruch bleibt als <br> erhalten.');
        self::assertSame("Wir suchen Verstärkung.\nDeine Aufgaben: Symfony", trim($absaetze->first()->text(normalizeWhitespace: false)));
        self::assertSame('Wir bieten: Obstkorb', $absaetze->eq(1)->text());
    }

    public function testKursivUndNummerierteListen(): void
    {
        $dom = new Crawler(self::alsHtml("Ablauf *kurz* und _knapp_:\n\n1. Bewerbung\n2. Gespräch\n3. Zusage"));

        self::assertSame(['kurz', 'knapp'], $dom->filter('p em')->each(static fn (Crawler $em): string => $em->text()));
        self::assertSame(['Bewerbung', 'Gespräch', 'Zusage'], $dom->filter('ol li')->each(static fn (Crawler $li): string => $li->text()));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function fremdesHtml(): iterable
    {
        yield 'script' => ['Vorher <script>alert(1)</script> nachher', 'script'];
        yield 'script als Block' => ["<script>\nalert(1)\n</script>", 'script'];
        yield 'img mit onerror' => ['Logo <img src="x" onerror="alert(1)">', 'img'];
        yield 'iframe' => ['<iframe src="https://example.org"></iframe>', 'iframe'];
        yield 'Fettdruck als HTML' => ['Deine Aufgaben: <b>Symfony</b>', 'b'];
    }

    #[DataProvider('fremdesHtml')]
    public function testFremdesHtmlWirdNichtAusgefuehrt(string $beschreibung, string $element): void
    {
        $html = self::alsHtml($beschreibung);
        $dom = new Crawler('<div id="b">'.$html.'</div>');

        self::assertCount(0, $dom->filter('#b '.$element), 'Kein <'.$element.'> im Ergebnis: '.$html);
        self::assertCount(0, $dom->filter('#b [onerror]'));
        self::assertStringContainsString('&lt;'.$element, $html, 'Das HTML erscheint als Text.');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function gefaehrlicheLinks(): iterable
    {
        yield 'javascript' => ['[x](javascript:alert(1))'];
        yield 'javascript gemischte Schreibweise' => ['[x](JaVaScRiPt:alert(1))'];
        yield 'vbscript' => ['[x](vbscript:msgbox(1))'];
        yield 'data' => ['[x](data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg==)'];
        yield 'file' => ['[x](file:///etc/passwd)'];
        yield 'Autolink' => ['<javascript:alert(1)>'];
        yield 'Referenz' => ["[x][1]\n\n[1]: javascript:alert(1)"];
    }

    #[DataProvider('gefaehrlicheLinks')]
    public function testGefaehrlicheLinksWerdenNichtErzeugt(string $beschreibung): void
    {
        $html = self::alsHtml($beschreibung);
        $dom = new Crawler('<div id="b">'.$html.'</div>');

        foreach ($dom->filter('#b a') as $link) {
            \assert($link instanceof \DOMElement);
            $href = strtolower(trim(rawurldecode($link->getAttribute('href'))));
            self::assertDoesNotMatchRegularExpression('~^(javascript|vbscript|data|file):~', $href, $html);
        }
        self::assertStringNotContainsString('href="javascript', strtolower($html));
    }

    public function testLinksOeffnenMitNoopenerNoreferrer(): void
    {
        $html = self::alsHtml(
            "[Bewerben](https://apply.example.org/job?id=1) oder <https://www.example.org/> oder <bewerbung@example.org>\n\n"
            ."[Kontakt][k]\n\n[k]: http://www.example.org/kontakt \"Kontakt\"",
        );
        $links = new Crawler($html)->filter('a');

        self::assertCount(4, $links);
        foreach ($links as $link) {
            \assert($link instanceof \DOMElement);
            self::assertSame('noopener noreferrer', $link->getAttribute('rel'), $link->getAttribute('href'));
            self::assertSame('_blank', $link->getAttribute('target'), $link->getAttribute('href'));
        }
    }

    public function testBilderWerdenNichtVonFremdenServernGeladen(): void
    {
        $dom = new Crawler(self::alsHtml('![Firmenlogo](https://cdn.example.org/logo.png)'));

        self::assertCount(0, $dom->filter('img'));
        $link = $dom->filter('a');
        self::assertCount(1, $link);
        self::assertSame('https://cdn.example.org/logo.png', $link->attr('href'));
        self::assertSame('Firmenlogo', $link->text());
        self::assertSame('noopener noreferrer', $link->attr('rel'));
    }

    private static function alsHtml(string $beschreibung): string
    {
        return self::getContainer()->get('twig')->createTemplate('{{ beschreibung|markdown_to_html }}')->render(['beschreibung' => $beschreibung]);
    }

    private static function baBeschreibung(string $datei): string
    {
        $details = json_decode((string) file_get_contents(__DIR__.'/../Fixtures/ba/'.$datei), true, flags: \JSON_THROW_ON_ERROR);
        \assert(\is_array($details) && \is_string($details['stellenangebotsBeschreibung']));

        return $details['stellenangebotsBeschreibung'];
    }
}
