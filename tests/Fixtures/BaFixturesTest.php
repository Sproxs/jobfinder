<?php

declare(strict_types=1);

namespace App\Tests\Fixtures;

use App\Service\Ba\BaAufteilung;
use App\Service\Ba\BaSuche;
use App\Service\Testdaten\Anonymisierung;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Prüft die mit `app:ba:probe` und `app:ba:probe-aufteilung` abgelegten echten BA-Antworten in
 * tests/Fixtures/ba/ und tests/Fixtures/ba/aufteilung/.
 */
final class BaFixturesTest extends TestCase
{
    private const VERZEICHNIS = __DIR__.'/ba';

    /**
     * @return iterable<string, array{string}>
     */
    public static function dateien(): iterable
    {
        foreach ([...glob(self::VERZEICHNIS.'/*.{json,txt}', \GLOB_BRACE) ?: [], ...glob(self::VERZEICHNIS.'/aufteilung/*.{json,txt}', \GLOB_BRACE) ?: []] as $datei) {
            yield substr($datei, \strlen(self::VERZEICHNIS) + 1) => [$datei];
        }
    }

    #[DataProvider('dateien')]
    public function testIstAnonymisiert(string $datei): void
    {
        $inhalt = (string) file_get_contents($datei);
        $anonymisierung = new Anonymisierung();

        if (str_ends_with($datei, '.json')) {
            $daten = json_decode($inhalt, false, flags: \JSON_THROW_ON_ERROR);
            self::assertEquals($daten, $anonymisierung->daten($daten), 'Die Anonymisierung würde noch etwas ersetzen.');
        } else {
            self::assertSame($inhalt, $anonymisierung->text($inhalt));
        }
    }

    public function testEnthaeltAlleGefordertenAbrufe(): void
    {
        $abrufe = self::json('abrufe.json');
        self::assertIsArray($abrufe['dateien'] ?? null);

        $status = [];
        foreach ($abrufe['dateien'] as $eintrag) {
            self::assertIsArray($eintrag);
            self::assertIsString($eintrag['datei'] ?? null);
            self::assertFileExists(self::VERZEICHNIS.'/'.$eintrag['datei']);
            $status[$eintrag['datei']] = $eintrag['status'] ?? null;
        }

        foreach (['suche-v6-normal.json', 'suche-v6-homeoffice.json', 'suche-v6-ohne-vermittler.json', 'suche-v6-ohne-datumsgrenze.json', 'suche-v6-leer.json'] as $suche) {
            self::assertSame(200, $status[$suche] ?? null, $suche);
        }
        self::assertArrayHasKey('suche-v4-normal.txt', $status);

        $details = array_filter($status, static fn (mixed $s, string $datei): bool => 200 === $s && str_starts_with($datei, 'details-'), \ARRAY_FILTER_USE_BOTH);
        self::assertGreaterThanOrEqual(5, \count($details));
        self::assertSame(404, $status['details-unbekannt.json'] ?? null);
    }

    public function testLeereSucheHatKeineErgebnisliste(): void
    {
        $leer = self::json('suche-v6-leer.json');

        self::assertSame(0, $leer['maxErgebnisse'] ?? null);
        self::assertArrayNotHasKey('ergebnisliste', $leer);
    }

    public function testEnthaeltMindestens20VerschiedeneVerguetungsangaben(): void
    {
        $werte = self::json('verguetung.json')['werte'] ?? null;
        self::assertIsArray($werte);

        $angaben = array_map(static fn (mixed $wert): string => json_encode(\is_array($wert) ? ($wert['angaben'] ?? null) : null, \JSON_THROW_ON_ERROR), $werte);
        self::assertGreaterThanOrEqual(20, \count(array_unique($angaben)));
    }

    /**
     * Jede Anzeige hat in jeder Facette zum Aufteilen genau einen Wert: Die Zählungen ergeben zusammen die Trefferzahl.
     */
    #[DataProvider('facettenZumAufteilen')]
    public function testDieFacetteZumAufteilenZaehltJedeAnzeigeGenauEinmal(string $facette): void
    {
        $bericht = self::json('aufteilung/aufteilung.json');
        $gesamt = self::json('aufteilung/gesamt.json');

        self::assertGreaterThan(BaSuche::MAX_ANZEIGEN_PRO_ABFRAGE, $gesamt['maxErgebnisse'] ?? null);
        self::assertSame($gesamt['maxErgebnisse'], $bericht['maxErgebnisse'] ?? null);
        self::assertSame($gesamt['maxErgebnisse'], array_sum(self::zaehlungen($gesamt, $facette)));
    }

    /**
     * Der Parameter `<facette>=<wert>` filtert genau wie die Facette: Jede Teilabfrage hat so viele Treffer, wie die
     * Facette im selben Moment für den Wert zählt. Verglichen wird mit der Facette in der Antwort der Teilabfrage
     * selbst; die BA zählt dort die eigene Facette ohne den eigenen Filter. Mit der ersten Antwort zu vergleichen
     * ginge fehl, weil sich der Bestand der BA während der Probe ändert (docs/quellen.md).
     */
    #[DataProvider('facettenZumAufteilen')]
    public function testDieTeilabfragenFilternGenauWieDieFacette(string $facette): void
    {
        $werte = self::wert(self::json('aufteilung/aufteilung.json'), 'facetten', $facette, 'werte');
        self::assertIsArray($werte);
        self::assertGreaterThanOrEqual(2, \count($werte));

        foreach ($werte as $wert) {
            self::assertIsArray($wert);
            self::assertIsString($wert['wert'] ?? null);
            self::assertIsString($wert['datei'] ?? null);
            $teil = self::json('aufteilung/'.$wert['datei']);

            self::assertSame($wert['teilabfrage'] ?? null, $teil['maxErgebnisse'] ?? null, $wert['wert']);
            self::assertSame(self::zaehlungen($teil, $facette)[$wert['wert']] ?? null, $teil['maxErgebnisse'] ?? null, $wert['wert']);
        }
    }

    /**
     * `befristung` teilt auch über die ganze Probe hinweg genau; bei `berufsfeld` kann sich der Bestand zwischen den
     * rund 140 Anfragen ändern (am 27.11.2026: 39.719 statt 39.720, siehe vorheriger Test).
     */
    public function testDieTeilabfragenNachBefristungErgebenZusammenGenauDieTrefferzahl(): void
    {
        $befristung = self::wert(self::json('aufteilung/aufteilung.json'), 'facetten', 'befristung');
        self::assertIsArray($befristung);

        self::assertTrue($befristung['teiltGenau'] ?? null);
        self::assertSame(self::json('aufteilung/gesamt.json')['maxErgebnisse'] ?? null, $befristung['summeTeilabfragen'] ?? null);
    }

    /**
     * Die kombinierte Teilabfrage (`befristung` und `berufsfeld`) hat genau so viele Treffer, wie die Facette
     * `berufsfeld` in der Teilabfrage nach `befristung` zählt; Werte mit Komma funktionieren als Parameter.
     */
    public function testDieKombinierteTeilabfrageFiltertGenau(): void
    {
        $kombiniert = self::json('aufteilung/aufteilung.json')['kombiniert'] ?? null;
        self::assertIsArray($kombiniert);
        $filter = $kombiniert['filter'] ?? null;
        self::assertIsArray($filter);
        self::assertSame(BaAufteilung::FACETTEN, array_keys($filter));
        self::assertIsString($filter['befristung']);
        self::assertIsString($filter['berufsfeld']);
        self::assertStringContainsString(',', $filter['berufsfeld']);

        $teil = self::json('aufteilung/teil-befristung-'.$filter['befristung'].'.json');
        $antwort = self::json('aufteilung/kombiniert.json');

        self::assertGreaterThan(BaSuche::MAX_ANZEIGEN_PRO_ABFRAGE, $teil['maxErgebnisse'] ?? null);
        self::assertSame(self::zaehlungen($teil, 'berufsfeld')[$filter['berufsfeld']] ?? null, $antwort['maxErgebnisse'] ?? null);
        self::assertSame($kombiniert['teilabfrage'] ?? null, $antwort['maxErgebnisse'] ?? null);
    }

    /**
     * Die Facette `arbeitgeber` zählt tausende Firmen, viele mit Inhabernamen, die die Anonymisierung nicht erkennt.
     * In den Antworten der Aufteilungsprobe stehen deshalb nur Platzhalter. Schlägt der Test nach einer neuen Probe
     * fehl, müssen die Namen vor dem Commit ersetzt werden.
     */
    public function testDieArbeitgeberFacettenDerAufteilungsprobeSindErsetzt(): void
    {
        $dateien = glob(self::VERZEICHNIS.'/aufteilung/*.json') ?: [];
        self::assertNotEmpty($dateien);

        foreach ($dateien as $datei) {
            $antwort = self::json('aufteilung/'.basename($datei));
            foreach (array_keys(self::zaehlungen($antwort, 'arbeitgeber')) as $name) {
                self::assertMatchesRegularExpression('/^Arbeitgeber \d+$/', (string) $name, basename($datei));
            }
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function facettenZumAufteilen(): iterable
    {
        foreach (BaAufteilung::FACETTEN as $facette) {
            yield $facette => [$facette];
        }
    }

    /**
     * @param array<mixed> $antwort
     *
     * @return array<int|string, mixed>
     */
    private static function zaehlungen(array $antwort, string $facette): array
    {
        $facetten = $antwort['facetten'] ?? [];
        $zaehlungen = \is_array($facetten) && \is_array($facetten[$facette] ?? null) ? ($facetten[$facette]['counts'] ?? []) : [];

        return \is_array($zaehlungen) ? $zaehlungen : [];
    }

    /**
     * Wert an einem Pfad in verschachtelten Arrays, null wenn es ihn nicht gibt.
     */
    private static function wert(mixed $daten, int|string ...$pfad): mixed
    {
        foreach ($pfad as $schluessel) {
            if (!\is_array($daten)) {
                return null;
            }
            $daten = $daten[$schluessel] ?? null;
        }

        return $daten;
    }

    /**
     * @return array<mixed>
     */
    private static function json(string $datei): array
    {
        $daten = json_decode((string) file_get_contents(self::VERZEICHNIS.'/'.$datei), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($daten);

        return $daten;
    }
}
