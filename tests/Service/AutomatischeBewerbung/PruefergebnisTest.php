<?php

declare(strict_types=1);

namespace App\Tests\Service\AutomatischeBewerbung;

use App\Service\AutomatischeBewerbung\Bewerbungsvorbereitung;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Die Antwort der zweiten KI nach JSON-Schema (Konzept § 4.12, #302): Mängel im Klartext oder unbrauchbar.
 */
final class PruefergebnisTest extends TestCase
{
    public function testBestandenOhneMaengel(): void
    {
        self::assertSame([], Bewerbungsvorbereitung::maengelAusAntwort(['bestanden' => true, 'maengel' => []]));
    }

    public function testJedeArtWirdMitBezeichnungZumKlartext(): void
    {
        $eintraege = [];
        foreach (array_keys(Bewerbungsvorbereitung::MANGELARTEN) as $art) {
            $eintraege[] = ['art' => $art, 'beschreibung' => "  Text\nzu ".$art];
        }

        self::assertSame([
            'Nicht belegt: Text zu nicht_belegt',
            'Falsche Firma: Text zu falsche_firma',
            'Falsche Stelle: Text zu falsche_stelle',
            'Falsche Anrede: Text zu falsche_anrede',
            'Verlangtes fehlt: Text zu verlangtes_fehlt',
            'Sonstiges: Text zu sonstiges',
        ], Bewerbungsvorbereitung::maengelAusAntwort(['bestanden' => false, 'maengel' => $eintraege]));
    }

    public function testBestandenMitMaengelnZaehltAlsMangel(): void
    {
        self::assertSame(['Sonstiges: Platzhalter'], Bewerbungsvorbereitung::maengelAusAntwort(['bestanden' => true, 'maengel' => [['art' => 'sonstiges', 'beschreibung' => 'Platzhalter']]]));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function unbrauchbar(): iterable
    {
        yield 'nicht bestanden ohne Mangel' => [['bestanden' => false, 'maengel' => []]];
        yield 'ohne bestanden' => [['maengel' => []]];
        yield 'Mängel kein Array' => [['bestanden' => false, 'maengel' => 'viele']];
        yield 'unbekannte Art' => [['bestanden' => false, 'maengel' => [['art' => 'stil', 'beschreibung' => 'x']]]];
        yield 'leere Beschreibung' => [['bestanden' => false, 'maengel' => [['art' => 'sonstiges', 'beschreibung' => ' ']]]];
    }

    /**
     * @param array<string, mixed> $daten
     */
    #[DataProvider('unbrauchbar')]
    public function testUnbrauchbareAntwort(array $daten): void
    {
        self::assertNull(Bewerbungsvorbereitung::maengelAusAntwort($daten));
    }

    public function testHoechstensZwanzigMaengel(): void
    {
        $eintraege = array_fill(0, 25, ['art' => 'sonstiges', 'beschreibung' => 'x']);

        self::assertCount(Bewerbungsvorbereitung::HOECHSTENS_MAENGEL, Bewerbungsvorbereitung::maengelAusAntwort(['bestanden' => false, 'maengel' => $eintraege]) ?? []);
    }

    public function testDasSchemaNenntJedeArt(): void
    {
        $schema = Bewerbungsvorbereitung::schemaPruefen();

        self::assertSame(['bestanden', 'maengel'], $schema['required']);
        self::assertStringContainsString(
            '"art":'.json_encode(['type' => 'string', 'enum' => array_keys(Bewerbungsvorbereitung::MANGELARTEN)], \JSON_THROW_ON_ERROR),
            json_encode($schema, \JSON_THROW_ON_ERROR),
        );
    }

    public function testBeiEinemEigenenTextVerlangtDasSchemaDieMeldungDerNachfrage(): void
    {
        $schema = Bewerbungsvorbereitung::schemaPruefen(nachfrageSelbstBeurteilen: true);

        self::assertSame(['bestanden', 'maengel', 'fragt_gehaltswunsch', 'fragt_startdatum'], $schema['required']);
        $json = json_encode($schema, \JSON_THROW_ON_ERROR);
        self::assertStringContainsString('"fragt_gehaltswunsch":{"type":"boolean"}', $json);
        self::assertStringContainsString('"fragt_startdatum":{"type":"boolean"}', $json);
        self::assertStringNotContainsString('fragt_', json_encode(Bewerbungsvorbereitung::schemaPruefen(), \JSON_THROW_ON_ERROR));
    }
}
