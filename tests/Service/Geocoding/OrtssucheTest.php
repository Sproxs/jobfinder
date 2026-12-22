<?php

declare(strict_types=1);

namespace App\Tests\Service\Geocoding;

use App\Service\Geocoding\Geocodierung;
use App\Service\Geocoding\Ortssuche;
use App\Tests\GeocoderAttrappe;
use PHPUnit\Framework\TestCase;

/**
 * Suchreihenfolge für Orte ohne Koordinaten (#245, docs/quellen.md „Geocoding“): mit PLZ erst „PLZ Ort“, dann nur die
 * PLZ, dann nur der Ortsname; ohne PLZ nur der Ortsname. Der erste Treffer zählt.
 */
final class OrtssucheTest extends TestCase
{
    public function testMitPlzZaehltDerTrefferFuerPlzUndOrt(): void
    {
        $geocoder = new GeocoderAttrappe(nachOrt: ['82377 Penzberg' => Geocodierung::gefunden(47.75, 11.37)]);

        $ergebnis = (new Ortssuche($geocoder))->suchen('Penzberg', '82377');

        self::assertEquals(Geocodierung::gefunden(47.75, 11.37), $ergebnis);
        self::assertSame(['82377 Penzberg'], $geocoder->anfragen);
        self::assertSame([], $geocoder->weltweit);
    }

    public function testOhneTrefferFuerPlzUndOrtWirdDiePlzGesucht(): void
    {
        $geocoder = new GeocoderAttrappe(nachOrt: ['82377' => Geocodierung::gefunden(47.76, 11.38)]);

        $ergebnis = (new Ortssuche($geocoder))->suchen('Penzbg.', '82377');

        self::assertEquals(Geocodierung::gefunden(47.76, 11.38), $ergebnis);
        self::assertSame(['82377 Penzbg.', '82377'], $geocoder->anfragen);
    }

    public function testOhneTrefferFuerDiePlzWirdDerOrtsnameGesucht(): void
    {
        $geocoder = new GeocoderAttrappe(nachOrt: ['Penzberg' => Geocodierung::gefunden(47.75, 11.37)]);

        $ergebnis = (new Ortssuche($geocoder))->suchen(' Penzberg ', ' 00000 ');

        self::assertEquals(Geocodierung::gefunden(47.75, 11.37), $ergebnis);
        self::assertSame(['00000 Penzberg', '00000', 'Penzberg'], $geocoder->anfragen);
    }

    public function testOhnePlzWirdNurDerOrtsnameGesucht(): void
    {
        $geocoder = new GeocoderAttrappe(Geocodierung::gefunden(48.13, 11.57));

        (new Ortssuche($geocoder))->suchen('München', null);
        (new Ortssuche($geocoder))->suchen('München', '  ');

        self::assertSame(['München', 'München'], $geocoder->anfragen);
    }

    public function testFindetKeineSucheEtwasBleibtDerOrtOhneKoordinaten(): void
    {
        $geocoder = new GeocoderAttrappe(Geocodierung::keinTreffer());

        $ergebnis = (new Ortssuche($geocoder))->suchen('Nirgendwo', '99999');

        self::assertEquals(Geocodierung::keinTreffer(), $ergebnis);
        self::assertSame(['99999 Nirgendwo', '99999', 'Nirgendwo'], $geocoder->anfragen);
    }

    /** Ein technischer Fehler beendet die Suche: Eine gröbere Suche danach könnte einen schlechteren Treffer liefern. */
    public function testEinTechnischerFehlerBeendetDieSucheMitFehler(): void
    {
        $geocoder = new GeocoderAttrappe(Geocodierung::gefunden(1.0, 2.0), [
            '82377 Penzberg' => Geocodierung::keinTreffer(),
            '82377' => Geocodierung::fehler(),
        ]);

        $ergebnis = (new Ortssuche($geocoder))->suchen('Penzberg', '82377');

        self::assertTrue($ergebnis->istFehler);
        self::assertSame(['82377 Penzberg', '82377'], $geocoder->anfragen);
    }

    /** Weltweit (Orte, die nur Arbeitnow-Anzeigen nennen) wird wie beim Arbeitnow-Abruf nur der Ortsname gesucht. */
    public function testWeltweitWirdNurDerOrtsnameGesucht(): void
    {
        $geocoder = new GeocoderAttrappe(Geocodierung::gefunden(51.5, -0.12));

        $ergebnis = (new Ortssuche($geocoder))->suchen('London', 'EC1A', weltweit: true);

        self::assertEquals(Geocodierung::gefunden(51.5, -0.12), $ergebnis);
        self::assertSame(['London'], $geocoder->weltweit);
        self::assertSame(['London'], $geocoder->anfragen);
    }

    public function testAnfragenNenntDieReihenfolge(): void
    {
        self::assertSame(['82377 Penzberg', '82377', 'Penzberg'], Ortssuche::anfragen('Penzberg', '82377'));
        self::assertSame(['Penzberg'], Ortssuche::anfragen('Penzberg', null));
        self::assertSame(['London'], Ortssuche::anfragen('London', '82377', weltweit: true));
    }
}
