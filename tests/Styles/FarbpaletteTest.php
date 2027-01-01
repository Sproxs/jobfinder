<?php

declare(strict_types=1);

namespace App\Tests\Styles;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Farbpaletten in `assets/styles/app.css` (#98): Alle Farben stehen als Variablen in `:root`, der dunkle Modus
 * (`prefers-color-scheme: dark`) setzt jede davon neu, und Text auf seinen Hintergründen erreicht in beiden
 * Paletten einen Kontrast von mindestens 4,5:1 (WCAG 2.x, AA für normalen Text).
 *
 * Neues Design (#346): Die Farbwelt Wald steht in `assets/styles/neu/farben.css` als `light-dark(hell, dunkel)`. Text
 * erreicht dort in hell und dunkel mindestens 4,5:1, Ränder von Bedienelementen mindestens 3:1
 * (`docs/design/regeln.md` § 2); die Variablen aus app.css, die farben.css für alte Seiten im neuen Rahmen umsetzt,
 * erfüllen dieselben Paare wie die alte Palette.
 */
final class FarbpaletteTest extends TestCase
{
    private const string CSS = __DIR__.'/../../assets/styles/app.css';

    private const float MINDESTKONTRAST = 4.5;

    private const string NEU = __DIR__.'/../../assets/styles/neu';

    private const float MINDESTKONTRAST_RAND = 3.0;

    /**
     * Neues Design: Textfarbe → Hintergründe, auf denen sie steht.
     *
     * @var array<string, list<string>>
     */
    private const array PAARE_NEU = [
        // Fließtext, Überschriften, Felder, Kontomenü
        '--ink' => ['--bg', '--gross', '--zart', '--fehler-flaeche', '--warnung-flaeche'],
        // Nebentext, Hilfetexte, Platzhalter
        '--matt' => ['--bg', '--zart', '--gross'],
        // Knöpfe als Umriss, Links, Textknöpfe
        '--knopf' => ['--bg', '--zart', '--gross', '--fehler-flaeche', '--warnung-flaeche'],
        // Gefüllte Knöpfe, gewählter Chip
        '--knopftext' => ['--knopf'],
        // Schrift auf den festen Farben: Konto-Knopf, gewählter Punkt am PC, „Gemerkt“, Marken
        '--auf-hell' => ['--du', '--job'],
        // Zahl im Passungszeichen, Schrift in der Navigationsleiste
        '--weiss' => ['--deck', '--leiste'],
        // Nicht gewählte Punkte der Navigation, Rand von „+ Stelle“
        '--leiste-matt' => ['--leiste'],
        // Meldungen in umgekehrten Farben, Zahl am Konto-Knopf
        '--bg' => ['--ink'],
        // Fehler und Warnungen (auch für alte Seiten im neuen Rahmen)
        '--fehler-neu' => ['--bg', '--zart', '--fehler-flaeche'],
        '--warnung-neu' => ['--bg', '--warnung-flaeche'],
    ];

    /**
     * Neues Design: Ränder von Bedienelementen → Hintergründe (mindestens 3:1).
     *
     * @var array<string, list<string>>
     */
    private const array RAENDER_NEU = [
        // Felder, Chips, Schalter
        '--umriss' => ['--bg', '--zart'],
        // Umriss der Knöpfe
        '--knopf' => ['--bg', '--zart', '--gross'],
    ];

    /**
     * Variablen, die Bausteine des neuen Designs für sich setzen (Größe und Verschiebung im Passungszeichen).
     */
    private const array EIGENE_VARIABLEN_NEU = ['--g', '--d'];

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

    public function testNeuesDesignGibtJedeFarbeInHellUndDunkel(): void
    {
        $palette = self::paletteNeu();

        self::assertNotSame([], $palette);
        foreach (['--du', '--job', '--deck', '--bg', '--ink', '--matt', '--gross', '--zart', '--linie', '--umriss', '--leiste', '--knopf', '--knopftext'] as $rolle) {
            self::assertArrayHasKey($rolle, $palette, $rolle.' fehlt in farben.css');
        }
        // Die festen Farben des Entwurfs (regeln.md § 2)
        self::assertSame(['ffab2e', 'ffab2e'], $palette['--du']);
        self::assertSame(['ffffff', '071a15'], $palette['--bg']);
        self::assertSame(['0a2a22', 'e5f6ec'], $palette['--ink']);
    }

    public function testNeuesDesignSetztHellUndDunkelFestOderFolgtDemGeraet(): void
    {
        $css = self::ohneKommentare(self::neuCss('farben.css'));

        self::assertMatchesRegularExpression('/body\.neu\s*\{[^}]*color-scheme:\s*light dark;/', $css);
        self::assertMatchesRegularExpression('/body\.neu\[data-darstellung="hell"\]\s*\{\s*color-scheme:\s*light;\s*\}/', $css);
        self::assertMatchesRegularExpression('/body\.neu\[data-darstellung="dunkel"\]\s*\{\s*color-scheme:\s*dark;\s*\}/', $css);
    }

    /**
     * @return iterable<string, array{int, string, string, float}>
     */
    public static function paareNeu(): iterable
    {
        foreach ([['hell', 0], ['dunkel', 1]] as [$modus, $index]) {
            foreach (self::PAARE_NEU as $vordergrund => $hintergruende) {
                foreach ($hintergruende as $hintergrund) {
                    yield 'Text '.$modus.': '.$vordergrund.' auf '.$hintergrund => [$index, $vordergrund, $hintergrund, self::MINDESTKONTRAST];
                }
            }
            foreach (self::RAENDER_NEU as $vordergrund => $hintergruende) {
                foreach ($hintergruende as $hintergrund) {
                    yield 'Rand '.$modus.': '.$vordergrund.' auf '.$hintergrund => [$index, $vordergrund, $hintergrund, self::MINDESTKONTRAST_RAND];
                }
            }
            // Alte Seiten im neuen Rahmen: dieselben Paare wie in der alten Palette
            foreach (self::PAARE as $vordergrund => $hintergruende) {
                foreach ($hintergruende as $hintergrund) {
                    yield 'app.css '.$modus.': '.$vordergrund.' auf '.$hintergrund => [$index, $vordergrund, $hintergrund, self::MINDESTKONTRAST];
                }
            }
        }
    }

    #[DataProvider('paareNeu')]
    public function testNeuesDesignHatGenugKontrast(int $index, string $vordergrund, string $hintergrund, float $mindestens): void
    {
        $palette = self::paletteNeu();
        self::assertArrayHasKey($vordergrund, $palette);
        self::assertArrayHasKey($hintergrund, $palette);

        $kontrast = self::kontrast($palette[$vordergrund][$index], $palette[$hintergrund][$index]);

        self::assertGreaterThanOrEqual(
            $mindestens,
            $kontrast,
            \sprintf('%s (#%s) auf %s (#%s): %.2f:1', $vordergrund, $palette[$vordergrund][$index], $hintergrund, $palette[$hintergrund][$index], $kontrast),
        );
    }

    public function testNeuesDesignSetztJedeVariableAusAppCssUm(): void
    {
        $palette = self::paletteNeu();

        foreach (array_keys(self::palette(false)) as $name) {
            self::assertArrayHasKey($name, $palette, $name.' aus app.css fehlt in farben.css');
        }
    }

    /**
     * Farben stehen nur in farben.css; die übrigen Stylesheets des neuen Designs nutzen nur deren Variablen.
     */
    public function testNeueStylesheetsNutzenNurFarbenAusFarbenCss(): void
    {
        $palette = self::paletteNeu();
        $dateien = glob(self::NEU.'/*.css');
        self::assertIsArray($dateien);
        self::assertGreaterThan(1, \count($dateien));

        foreach ($dateien as $datei) {
            $css = self::ohneKommentare((string) file_get_contents($datei));
            preg_match_all('/var\((--[a-z-]+)\)/', $css, $genutzt);
            foreach (array_unique($genutzt[1]) as $name) {
                if (!\in_array($name, self::EIGENE_VARIABLEN_NEU, true)) {
                    self::assertArrayHasKey($name, $palette, basename($datei).': '.$name.' fehlt in farben.css');
                }
            }
            if ('farben.css' === basename($datei)) {
                continue;
            }
            preg_match_all('/#[0-9a-fA-F]{3,8}\b|\b(?:rgba?|hsla?|hwb|lab|lch|oklab|oklch|color|light-dark)\(|(?<![\w-])(?:white|black)(?![\w-])/', $css, $farben);
            self::assertSame([], $farben[0], basename($datei).': feste Farben außerhalb von farben.css');
        }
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

    private static function neuCss(string $datei): string
    {
        $css = file_get_contents(self::NEU.'/'.$datei);
        self::assertIsString($css);

        return $css;
    }

    /**
     * Farben des neuen Designs aus dem Block `body.neu` in farben.css, Verweise per var() aufgelöst.
     *
     * @return array<string, array{string, string}> Variable → [hell, dunkel] als sechsstelliges Hex (achtstellig mit
     *                                              Deckkraft)
     */
    private static function paletteNeu(): array
    {
        $css = self::ohneKommentare(self::neuCss('farben.css'));
        if (1 !== preg_match('/(?:^|\})\s*body\.neu\s*\{([^}]*)\}/', $css, $block)) {
            self::fail('Block body.neu fehlt in farben.css');
        }
        preg_match_all('/(--[a-z-]+):\s*([^;]+);/', $block[1], $treffer, \PREG_SET_ORDER);

        $roh = [];
        foreach ($treffer as [, $name, $wert]) {
            $roh[$name] = trim($wert);
        }

        $palette = [];
        foreach (array_keys($roh) as $name) {
            $palette[$name] = self::aufloesenNeu($roh, $name);
        }

        return $palette;
    }

    /**
     * @param array<string, string> $roh
     *
     * @return array{string, string}
     */
    private static function aufloesenNeu(array $roh, string $name, int $tiefe = 0): array
    {
        self::assertArrayHasKey($name, $roh, $name.' fehlt in farben.css');
        self::assertLessThan(5, $tiefe, $name.': Verweise im Kreis');
        $wert = $roh[$name];
        if (1 === preg_match('/^var\((--[a-z-]+)\)$/', $wert, $verweis)) {
            return self::aufloesenNeu($roh, $verweis[1], $tiefe + 1);
        }
        if (1 === preg_match('/^light-dark\(\s*(#[0-9a-f]{3,8})\s*,\s*(#[0-9a-f]{3,8})\s*\)$/', $wert, $paar)) {
            return [self::hexNeu($paar[1]), self::hexNeu($paar[2])];
        }
        self::assertMatchesRegularExpression('/^#(?:[0-9a-f]{3}|[0-9a-f]{6}|[0-9a-f]{8})$/', $wert, $name.' ist weder Hex-Farbe noch light-dark() noch var()');

        return [self::hexNeu($wert), self::hexNeu($wert)];
    }

    private static function hexNeu(string $farbe): string
    {
        $hex = ltrim(strtolower($farbe), '#');

        return 8 === \strlen($hex) ? $hex : self::hex($hex);
    }
}
