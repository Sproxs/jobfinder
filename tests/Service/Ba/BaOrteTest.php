<?php

declare(strict_types=1);

namespace App\Tests\Service\Ba;

use App\Service\Ba\BaOrte;
use App\Service\Geocoding\Geocodierung;
use App\Service\Geocoding\Ortssuche;
use App\Service\Zuordnung\NormalisierteAnzeige;
use App\Service\Zuordnung\NormalisierterOrt;
use App\Tests\GeocoderAttrappe;
use PHPUnit\Framework\TestCase;

/**
 * Orte einer BA-Anzeige ohne Koordinaten werden beim Abruf in Deutschland geocodiert (#245, Konzept § 4.3): mit der
 * Suchreihenfolge aus Ortssuche, über Ortscache und Drossel des Geocoders.
 */
final class BaOrteTest extends TestCase
{
    public function testOrteOhneKoordinatenWerdenInDeutschlandGeocodiert(): void
    {
        $geocoder = new GeocoderAttrappe(nachOrt: [
            '82377 Penzberg' => Geocodierung::gefunden(47.75, 11.37),
            'Weilheim' => Geocodierung::gefunden(47.84, 11.14),
        ]);
        $anzeige = self::anzeige([
            new NormalisierterOrt('Penzberg', '82377'),
            new NormalisierterOrt('Weilheim'),
        ]);

        $geocodiert = (new BaOrte(new Ortssuche($geocoder)))->geocodiert($anzeige);

        self::assertEquals([
            new NormalisierterOrt('Penzberg', '82377', 47.75, 11.37),
            new NormalisierterOrt('Weilheim', null, 47.84, 11.14),
        ], $geocodiert->orte);
        self::assertSame(['82377 Penzberg', 'Weilheim'], $geocoder->anfragen);
        self::assertSame([], $geocoder->weltweit);
        // Alles andere bleibt
        self::assertEquals(self::anzeige($geocodiert->orte), $geocodiert);
    }

    public function testOrteMitKoordinatenDerBaWerdenNichtAngefragt(): void
    {
        $geocoder = new GeocoderAttrappe(Geocodierung::gefunden(1.0, 2.0));
        $anzeige = self::anzeige([new NormalisierterOrt('München', '81673', 48.13, 11.61)]);

        $geocodiert = (new BaOrte(new Ortssuche($geocoder)))->geocodiert($anzeige);

        self::assertSame([], $geocoder->anfragen);
        self::assertEquals($anzeige, $geocodiert);
    }

    public function testOhneTrefferBleibtDerOrtOhneKoordinaten(): void
    {
        $geocoder = new GeocoderAttrappe(Geocodierung::keinTreffer());

        $geocodiert = (new BaOrte(new Ortssuche($geocoder)))->geocodiert(self::anzeige([new NormalisierterOrt('Nirgendwo', '99999')]));

        self::assertEquals([new NormalisierterOrt('Nirgendwo', '99999')], $geocodiert->orte);
        self::assertSame(['99999 Nirgendwo', '99999', 'Nirgendwo'], $geocoder->anfragen);
    }

    /** Scheitert das Geocoding technisch, bleibt der Ort vorerst ohne Koordinaten; die Anzeige wird trotzdem übernommen. */
    public function testEinTechnischerFehlerLaesstDenOrtOhneKoordinaten(): void
    {
        $geocoder = new GeocoderAttrappe(Geocodierung::fehler(), ['Weilheim' => Geocodierung::gefunden(47.84, 11.14)]);

        $geocodiert = (new BaOrte(new Ortssuche($geocoder)))->geocodiert(self::anzeige([
            new NormalisierterOrt('Penzberg', '82377'),
            new NormalisierterOrt('Weilheim'),
        ]));

        self::assertEquals([
            new NormalisierterOrt('Penzberg', '82377'),
            new NormalisierterOrt('Weilheim', null, 47.84, 11.14),
        ], $geocodiert->orte);
    }

    /**
     * @param list<NormalisierterOrt> $orte
     */
    private static function anzeige(array $orte): NormalisierteAnzeige
    {
        return new NormalisierteAnzeige(
            quelle: 'ba',
            externeId: '10001-1-S',
            firma: 'Beispiel GmbH',
            titel: 'PHP-Entwickler (m/w/d)',
            orte: $orte,
            url: 'https://example.org/1',
            rohdaten: ['suche' => ['referenznummer' => '10001-1-S']],
            veroeffentlichtAm: new \DateTimeImmutable('2026-12-01'),
            beschreibung: 'Text',
            gehaltMin: 50000,
            gehaltMax: 60000,
            istVermittlerstelle: false,
        );
    }
}
