<?php

declare(strict_types=1);

namespace App\Tests\Service\StelleHinzufuegen;

use App\Service\StelleHinzufuegen\UngueltigeVorausfuellantwort;
use App\Service\StelleHinzufuegen\Vorausfuellantwort;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Prüfung der Antwort auf „Vorausfüllen“ (Konzept § 4.3): Firma, Titel, Orte und Beschreibung als Texte.
 */
final class VorausfuellantwortTest extends TestCase
{
    public function testUebernimmtDieAngabenMitAbgeschnittenenRaendern(): void
    {
        $angaben = Vorausfuellantwort::pruefen([
            'firma' => ' Muster GmbH ',
            'titel' => "PHP-Entwickler (m/w/d)\n",
            'orte' => ['82377 Penzberg', ' München '],
            'beschreibung' => "## Aufgaben\n\n- Symfony\n",
        ]);

        self::assertSame('Muster GmbH', $angaben->firma);
        self::assertSame('PHP-Entwickler (m/w/d)', $angaben->titel);
        self::assertSame(['82377 Penzberg', 'München'], $angaben->orte);
        self::assertSame("## Aufgaben\n\n- Symfony", $angaben->beschreibung);
        self::assertNull($angaben->url);
    }

    public function testLeereUndDoppelteOrteFallenWeg(): void
    {
        $angaben = Vorausfuellantwort::pruefen([
            'firma' => '',
            'titel' => '',
            'orte' => ['München', '', '  ', 'münchen', 'Berlin'],
            'beschreibung' => '',
        ]);

        self::assertSame(['München', 'Berlin'], $angaben->orte);
        self::assertSame('', $angaben->firma);
    }

    public function testHoechstensZehnOrte(): void
    {
        $orte = array_map(static fn (int $i): string => 'Ort '.$i, range(1, 12));

        $angaben = Vorausfuellantwort::pruefen(['firma' => 'A', 'titel' => 'B', 'orte' => $orte, 'beschreibung' => 'C']);

        self::assertSame(\array_slice($orte, 0, 10), $angaben->orte);
    }

    /**
     * @return iterable<string, array{array<mixed>}>
     */
    public static function ungueltigeAntworten(): iterable
    {
        $gueltig = ['firma' => 'A', 'titel' => 'B', 'orte' => [], 'beschreibung' => 'C'];

        yield 'Firma fehlt' => [array_diff_key($gueltig, ['firma' => true])];
        yield 'Titel ist keine Zeichenkette' => [['titel' => 3] + $gueltig];
        yield 'Orte sind keine Liste' => [['orte' => 'München'] + $gueltig];
        yield 'Ort ist keine Zeichenkette' => [['orte' => [['label' => 'München']]] + $gueltig];
        yield 'Beschreibung fehlt' => [array_diff_key($gueltig, ['beschreibung' => true])];
        yield 'unbekanntes Feld' => [$gueltig + ['gehalt' => 50000]];
    }

    /**
     * @param array<mixed> $daten
     */
    #[DataProvider('ungueltigeAntworten')]
    public function testUngueltigeAntwort(array $daten): void
    {
        $this->expectException(UngueltigeVorausfuellantwort::class);

        Vorausfuellantwort::pruefen($daten);
    }

    public function testSchemaVerlangtGenauDieVierFelder(): void
    {
        self::assertSame(['firma', 'titel', 'orte', 'beschreibung'], Vorausfuellantwort::SCHEMA['required']);
        self::assertSame(['firma', 'titel', 'orte', 'beschreibung'], array_keys(Vorausfuellantwort::SCHEMA['properties']));
    }
}
