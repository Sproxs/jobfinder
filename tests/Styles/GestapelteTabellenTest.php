<?php

declare(strict_types=1);

namespace App\Tests\Styles;

use PHPUnit\Framework\TestCase;

/**
 * Gestapelte Tabellen in `assets/styles/app.css` (#135): Die Tabellen der Übersicht zum eigenen Konto stehen in der
 * schmalen Inhaltsspalte Zeile für Zeile untereinander, damit bei 390 px nichts seitlich scrollt. Der Test hält die
 * Regeln fest, auf denen das beruht; dass die Einstellungen ihre Tabellen so auszeichnen, prüft
 * `EinstellungenKontouebersichtTest`. Die Prüfung im Browser bei 390 px ersetzt er nicht.
 */
final class GestapelteTabellenTest extends TestCase
{
    private const string CSS = __DIR__.'/../../assets/styles/app.css';

    public function testTabelleZeilenUndZellenSindBloeckeStattSpalten(): void
    {
        foreach (['.tabelle.gestapelt', '.tabelle.gestapelt tbody', '.tabelle.gestapelt tfoot', '.tabelle.gestapelt tr'] as $selektor) {
            self::assertSame('block', self::regeln()[$selektor]['display'] ?? null, $selektor);
        }
        // Eine Zelle ist eine eigene Zeile: Spaltenname links, Wert rechts
        foreach (['.tabelle.gestapelt td', '.tabelle.gestapelt tfoot th'] as $selektor) {
            self::assertSame('flex', self::regeln()[$selektor]['display'] ?? null, $selektor);
        }
    }

    public function testDieRegelnGeltenInJederBreite(): void
    {
        // regeln() liest nur die oberste Ebene: Stünde das Stapeln in einer Media Query, fehlte es hier
        self::assertArrayHasKey('.tabelle.gestapelt td', self::regeln());
        self::assertDoesNotMatchRegularExpression('/@media[^{]*\{(?:[^{}]|\{[^{}]*\})*\.tabelle\.gestapelt/', self::css());
    }

    public function testLangeWerteUndSpaltennamenBrechenUmStattDieSeiteZuVerbreitern(): void
    {
        $regeln = self::regeln();

        // Ein Wert ohne Leerzeichen (Modellname, Fehlertext mit URL) bricht an jeder Stelle um
        self::assertSame('anywhere', $regeln['.tabelle.gestapelt td']['overflow-wrap'] ?? null);
        // Der Spaltenname nimmt höchstens die halbe Zeile und bricht ebenfalls um
        $name = $regeln['.tabelle.gestapelt td::before'];
        self::assertSame('attr(data-spalte)', $name['content'] ?? null);
        self::assertSame('50%', $name['max-width'] ?? null);
        self::assertSame('break-word', $name['overflow-wrap'] ?? null);
        // In gestapelten Zellen hält nichts den Text in einer Zeile
        foreach ($regeln as $selektor => $deklarationen) {
            if (str_starts_with($selektor, '.tabelle.gestapelt') && !str_ends_with($selektor, 'thead')) {
                self::assertNotSame('nowrap', $deklarationen['white-space'] ?? null, $selektor);
            }
        }
    }

    public function testDieSpaltenkoepfeNehmenKeinenPlatzEin(): void
    {
        $kopf = self::regeln()['.tabelle.gestapelt thead'];

        // Mit ihren `white-space: nowrap` wären die acht Spaltenköpfe der Quellenläufe breiter als 390 px
        self::assertSame('absolute', $kopf['position'] ?? null);
        self::assertSame('1px', $kopf['width'] ?? null);
        self::assertSame('hidden', $kopf['overflow'] ?? null);
    }

    public function testBreiteTabellenScrollenInIhremRahmenStattMitDerSeite(): void
    {
        // Die nicht gestapelten Tabellen der Statusseite
        self::assertSame('auto', self::regeln()['.tabelle-rahmen']['overflow-x'] ?? null);
    }

    /**
     * Deklarationen je Selektor auf oberster Ebene (ohne Media Queries); spätere Regeln überschreiben frühere.
     *
     * @return array<string, array<string, string>>
     */
    private static function regeln(): array
    {
        $css = (string) preg_replace('/@media[^{]*\{(?:[^{}]|\{[^{}]*\})*\}/', '', self::css());
        preg_match_all('/([^{}]+)\{([^{}]*)\}/', $css, $bloecke, \PREG_SET_ORDER);

        $regeln = [];
        foreach ($bloecke as [, $selektoren, $inhalt]) {
            $deklarationen = [];
            foreach (explode(';', $inhalt) as $deklaration) {
                if (str_contains($deklaration, ':')) {
                    [$eigenschaft, $wert] = explode(':', $deklaration, 2);
                    $deklarationen[trim($eigenschaft)] = trim($wert);
                }
            }
            foreach (explode(',', $selektoren) as $selektor) {
                $selektor = (string) preg_replace('/\s+/', ' ', trim($selektor));
                $regeln[$selektor] = [...($regeln[$selektor] ?? []), ...$deklarationen];
            }
        }

        return $regeln;
    }

    private static function css(): string
    {
        $css = file_get_contents(self::CSS);
        self::assertIsString($css);

        return (string) preg_replace('#/\*.*?\*/#s', '', $css);
    }
}
