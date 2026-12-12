<?php

declare(strict_types=1);

namespace App\Tests\Styles;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Farbpaletten in `assets/styles/app.css` (#98): Alle Farben stehen als Variablen in `:root`, der dunkle Modus
 * (`prefers-color-scheme: dark`) setzt jede davon neu, und Text auf seinen Hintergründen erreicht in beiden
 * Paletten einen Kontrast von mindestens 4,5:1 (WCAG 2.x, AA für normalen Text).
 */
final class FarbpaletteTest extends TestCase
{
    private const string CSS = __DIR__.'/../../assets/styles/app.css';

    private const float MINDESTKONTRAST = 4.5;

    /**
     * Textfarbe → Hintergründe, auf denen sie in der Oberfläche steht.
     *
     * @var array<string, list<string>>
     */
    private const array PAARE = [
        // Fließtext, Überschriften, Formulartext, Schrift in Eingabefeldern und Auswahllisten
        '--text' => ['--hintergrund', '--flaeche', '--flaeche-inaktiv', '--hinweis-hintergrund', '--feld', '--auswahl'],
        // Nebentexte, Begriffe der Angaben, Hilfetexte, inaktive Etiketten, Link im Fuß, Platzhalter in Eingabefeldern
        '--gedaempft' => ['--hintergrund', '--flaeche', '--flaeche-inaktiv', '--feld'],
        // Links, Link-Knöpfe, zweitrangige Knöpfe, auch innerhalb von Hinweisen
        '--akzent' => [
            '--hintergrund',
            '--flaeche',
            '--flaeche-inaktiv',
            '--hinweis-hintergrund',
            '--fehler-hintergrund',
            '--erfolg-hintergrund',
            '--warnung-hintergrund',
        ],
        // Beschriftung der Knöpfe und der aktuellen Seitenzahl
        '--akzent-text' => ['--akzent'],
        // Fehlermeldungen, Feldfehler, Fehlertexte der Statusseite, „Löschen“ (auch in inaktiven Suchprofilen)
        '--fehler' => ['--flaeche', '--hintergrund', '--fehler-hintergrund', '--flaeche-inaktiv'],
        // Erfolgsmeldungen, Etiketten
        '--erfolg' => ['--flaeche', '--erfolg-hintergrund'],
        // Hinweise vom Typ Warnung
        '--warnung' => ['--warnung-hintergrund'],
        // Etiketten vom Typ Warnung („nicht mehr ausgeschrieben“ usw.), was in „Erste Schritte“ noch fehlt
        '--etikett-warnung' => ['--etikett-warnung-hintergrund', '--flaeche'],
    ];

    public function testAlleFarbenStehenAlsVariablenInRoot(): void
    {
        $css = self::ohneKommentare(self::css());
        $ohnePaletten = str_replace([self::rootBlock($css, false), self::rootBlock($css, true)], '', $css);

        preg_match_all('/#[0-9a-fA-F]{3,8}\b|\b(?:rgba?|hsla?|hwb|lab|lch|oklab|oklch|color)\(|(?<![\w-])(?:white|black)(?![\w-])/', $ohnePaletten, $treffer);

        self::assertSame([], $treffer[0], 'Feste Farben außerhalb der Paletten in :root');
    }

    public function testDerDunkleModusSetztJedeFarbeNeu(): void
    {
        $hell = self::palette(false);
        $dunkel = self::palette(true);

        self::assertNotSame([], $hell);
        self::assertSame(array_keys($hell), array_keys($dunkel));
        foreach ($hell as $name => $farbe) {
            self::assertNotSame($farbe, $dunkel[$name], $name.' ist im dunklen Modus unverändert');
        }
    }

    public function testJedeGenutzteVariableIstDefiniert(): void
    {
        preg_match_all('/var\((--[a-z-]+)\)/', self::css(), $treffer);
        $palette = self::palette(false);

        foreach (array_unique($treffer[1]) as $name) {
            self::assertArrayHasKey($name, $palette, $name.' fehlt in :root');
        }
    }

    public function testFormularfelderUndScrollbalkenFolgenDemModus(): void
    {
        $root = self::rootBlock(self::ohneKommentare(self::css()), false);

        self::assertMatchesRegularExpression('/(?:^|[;{\s])color-scheme:\s*light dark;/', $root);
    }

    /**
     * Schrift und Platzhalter in Formularfeldern (auch der Dateiname im Datei-Feld) wählt sonst der Browser, und die erreichen auf `--feld` nicht
     * sicher 4,5:1 (Chrome dunkel: Platzhalter #757575 auf #12151b, 3,97:1). Beide kommen deshalb aus der Palette,
     * und ihr Paar mit dem Feldhintergrund steht in der Kontrastprüfung.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function felder(): iterable
    {
        yield 'Schrift in Eingabefeldern' => ['/(?:^|\})\s*input:not\([^{]*\),\s*textarea\s*\{([^}]*)\}/', '--feld'];
        yield 'Schrift in Auswahllisten' => ['/(?:^|\})\s*select\s*\{([^}]*)\}/', '--auswahl'];
        yield 'Dateiname im Datei-Feld' => ['/(?:^|\})\s*\.formular input\[type="file"\]\s*\{([^}]*)\}/', '--hintergrund'];
        yield 'Platzhalter' => ['/(?:^|\})\s*::placeholder\s*\{([^}]*)\}/', '--feld'];
    }

    #[DataProvider('felder')]
    public function testFormularfelderNutzenGepruefteTextfarben(string $regel, string $hintergrund): void
    {
        if (1 !== preg_match($regel, self::ohneKommentare(self::css()), $treffer)) {
            self::fail('Regel fehlt: '.$regel);
        }
        if (1 !== preg_match('/(?:^|[;{\s])color:\s*var\((--[a-z-]+)\);/', $treffer[1], $farbe)) {
            self::fail('Keine Farbe aus der Palette');
        }
        self::assertContains($hintergrund, self::PAARE[$farbe[1]] ?? [], $farbe[1].' auf '.$hintergrund.' fehlt in PAARE');
    }

    public function testPlatzhalterWirdNichtAufgehellt(): void
    {
        // Firefox zeichnet Platzhalter sonst mit `opacity: 0.54`, dann gilt der Kontrast der Palette nicht mehr.
        self::assertSame(
            1,
            preg_match('/(?:^|\})\s*::placeholder\s*\{[^}]*(?:^|[;{\s])opacity:\s*1;/', self::ohneKommentare(self::css())),
            '::placeholder ohne opacity: 1',
        );
    }

    /**
     * @return iterable<string, array{bool, string, string}>
     */
    public static function paare(): iterable
    {
        foreach ([['hell', false], ['dunkel', true]] as [$modus, $dunkel]) {
            foreach (self::PAARE as $vordergrund => $hintergruende) {
                foreach ($hintergruende as $hintergrund) {
                    yield $modus.': '.$vordergrund.' auf '.$hintergrund => [$dunkel, $vordergrund, $hintergrund];
                }
            }
        }
    }

    #[DataProvider('paare')]
    public function testKontrastMindestens45Zu1(bool $dunkel, string $vordergrund, string $hintergrund): void
    {
        $palette = self::palette($dunkel);
        self::assertArrayHasKey($vordergrund, $palette);
        self::assertArrayHasKey($hintergrund, $palette);

        $kontrast = self::kontrast($palette[$vordergrund], $palette[$hintergrund]);

        self::assertGreaterThanOrEqual(
            self::MINDESTKONTRAST,
            $kontrast,
            \sprintf('%s (%s) auf %s (%s): %.2f:1', $vordergrund, $palette[$vordergrund], $hintergrund, $palette[$hintergrund], $kontrast),
        );
    }

    public function testKontrastrechnungStimmtMitWcagUeberein(): void
    {
        self::assertEqualsWithDelta(21.0, self::kontrast('#000000', '#ffffff'), 0.01);
        self::assertEqualsWithDelta(1.0, self::kontrast('#777777', '#777777'), 0.01);
        // Bekannter Grenzfall: #767676 auf Weiß ist knapp über 4,5:1, #777777 knapp darunter.
        self::assertGreaterThanOrEqual(4.5, self::kontrast('#767676', '#fff'));
        self::assertLessThan(4.5, self::kontrast('#777', '#ffffff'));
    }

    private static function css(): string
    {
        $css = file_get_contents(self::CSS);
        self::assertIsString($css);

        return $css;
    }

    private static function ohneKommentare(string $css): string
    {
        return (string) preg_replace('#/\*.*?\*/#s', '', $css);
    }

    /**
     * Der `:root`-Block der hellen Palette (oberste Ebene) oder der dunklen (in `@media (prefers-color-scheme: dark)`).
     */
    private static function rootBlock(string $css, bool $dunkel): string
    {
        $muster = $dunkel
            ? '/@media\s*\(prefers-color-scheme:\s*dark\)\s*\{\s*(:root\s*\{[^}]*\})\s*\}/'
            : '/(?:^|\})\s*(:root\s*\{[^}]*\})/';

        if (1 !== preg_match($muster, $css, $treffer)) {
            self::fail(($dunkel ? 'Dunkle' : 'Helle').' Palette fehlt');
        }

        return $treffer[1];
    }

    /**
     * @return array<string, string> Variable → Farbe als sechsstelliges Hex, in der Reihenfolge der Datei
     */
    private static function palette(bool $dunkel): array
    {
        $block = self::rootBlock(self::ohneKommentare(self::css()), $dunkel);
        preg_match_all('/(--[a-z-]+):\s*([^;]+);/', $block, $treffer, \PREG_SET_ORDER);

        $palette = [];
        foreach ($treffer as [, $name, $wert]) {
            self::assertMatchesRegularExpression('/^#(?:[0-9a-f]{3}|[0-9a-f]{6})$/', trim($wert), $name.' ist keine Hex-Farbe');
            $palette[$name] = self::hex(trim($wert));
        }

        return $palette;
    }

    private static function hex(string $farbe): string
    {
        $hex = ltrim(strtolower($farbe), '#');

        return 3 === \strlen($hex) ? $hex[0].$hex[0].$hex[1].$hex[1].$hex[2].$hex[2] : $hex;
    }

    /**
     * Relative Leuchtdichte nach WCAG 2.x.
     */
    private static function leuchtdichte(string $farbe): float
    {
        $hex = self::hex($farbe);
        $anteile = array_map(static function (int $start) use ($hex): float {
            $wert = hexdec(substr($hex, $start, 2)) / 255;

            return $wert <= 0.04045 ? $wert / 12.92 : (($wert + 0.055) / 1.055) ** 2.4;
        }, [0, 2, 4]);

        return 0.2126 * $anteile[0] + 0.7152 * $anteile[1] + 0.0722 * $anteile[2];
    }

    private static function kontrast(string $a, string $b): float
    {
        $hell = max(self::leuchtdichte($a), self::leuchtdichte($b));
        $dunkel = min(self::leuchtdichte($a), self::leuchtdichte($b));

        return ($hell + 0.05) / ($dunkel + 0.05);
    }
}
