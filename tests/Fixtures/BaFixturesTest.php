<?php

declare(strict_types=1);

namespace App\Tests\Fixtures;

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
     * @return array<mixed>
     */
    private static function json(string $datei): array
    {
        $daten = json_decode((string) file_get_contents(self::VERZEICHNIS.'/'.$datei), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($daten);

        return $daten;
    }
}
