<?php

declare(strict_types=1);

namespace App\Tests\Fixtures;

use App\Service\Testdaten\Anonymisierung;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Prüft die gespeicherten echten Antworten des Arbeitnow-Feeds in tests/Fixtures/arbeitnow/ (#231): eine auf
 * 13 Anzeigen gekürzte erste Seite vom 19.12.2026 und eine Seite hinter dem Ende (`page=100`). Anonymisiert sind
 * Namen und Fotos von Ansprechpartnern, Redner in einem verlinkten Vortrag und Telefonnummern.
 */
final class ArbeitnowFixturesTest extends TestCase
{
    public const string VERZEICHNIS = __DIR__.'/arbeitnow';

    /**
     * @return iterable<string, array{string}>
     */
    public static function dateien(): iterable
    {
        foreach (glob(self::VERZEICHNIS.'/*.json') ?: [] as $datei) {
            yield basename($datei) => [$datei];
        }
    }

    #[DataProvider('dateien')]
    public function testIstAnonymisiert(string $datei): void
    {
        $inhalt = (string) file_get_contents($datei);
        $daten = json_decode($inhalt, false, flags: \JSON_THROW_ON_ERROR);

        self::assertEquals($daten, (new Anonymisierung())->daten($daten), 'Die Anonymisierung würde noch etwas ersetzen.');
        self::assertStringNotContainsString('amazonaws.com', $inhalt, 'Fotos von Ansprechpartnern sind ersetzt.');
    }

    public function testDieSeiteEnthaeltDeutscheAuslaendischeRemoteAnzeigenUndAnzeigenOhneOrt(): void
    {
        $orte = [];
        foreach (self::seite('seite-1.json')['data'] as $eintrag) {
            self::assertIsArray($eintrag);
            $orte[] = [$eintrag['location'] ?? null, $eintrag['remote'] ?? null];
        }

        self::assertSame([
            ['Berlin; Munich', false],
            ['Gilching, Bayern, Germany', false],
            ['Hamburg, Hamburg, Deutschland', false],
            ['Stuttgart (Fellbach)', false],
            ['Aachen', false],
            ['London', false],
            ['Lyon 🇫🇷', false],
            ['Zurich, Zürich, Switzerland', false],
            ['Remote', true],
            ['Homeoffice', true],
            ['Remote', true],
            ['', false],
            ['', false],
        ], $orte);
    }

    public function testDieSeiteHinterDemEndeIstLeer(): void
    {
        $leer = self::seite('leer.json');

        self::assertSame([], $leer['data']);
        self::assertIsArray($leer['meta'] ?? null);
        self::assertSame(100, $leer['meta']['current_page'] ?? null);
    }

    /**
     * @return array{data: list<mixed>, meta?: mixed}
     */
    public static function seite(string $datei): array
    {
        $json = json_decode((string) file_get_contents(self::VERZEICHNIS.'/'.$datei), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($json);
        self::assertIsArray($json['data'] ?? null);
        self::assertTrue(array_is_list($json['data']));

        /** @var array{data: list<mixed>, meta?: mixed} $seite */
        $seite = $json;

        return $seite;
    }
}
