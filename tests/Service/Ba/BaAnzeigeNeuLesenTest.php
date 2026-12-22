<?php

declare(strict_types=1);

namespace App\Tests\Service\Ba;

use App\Entity\Anzeige;
use App\Entity\Stelle;
use App\Repository\AnzeigeRepository;
use App\Service\Ba\BaAnzeigeNeuLesen;
use App\Service\Ba\BaNormalisierung;
use App\Service\Geocoding\Geocoder;
use App\Service\Geocoding\Geocodierung;
use App\Service\Zuordnung\NormalisierteAnzeige;
use App\Service\Zuordnung\NormalisierterOrt;
use App\Service\Zuordnung\Zuordnung;
use App\Tests\GeocoderAttrappe;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Eine gespeicherte BA-Anzeige wird aus ihren Rohdaten genauso gelesen wie beim Einsammeln (#233). Die Rohdaten
 * stammen aus echten Antworten in tests/Fixtures/ba/ und gehen über die Zuordnung in die Datenbank, so wie im Lauf.
 * Orte ohne Koordinaten geocodiert er wie der Abruf in Deutschland (BaOrte, #245).
 */
final class BaAnzeigeNeuLesenTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use TestzustandZuruecksetzen;

    private const string FIXTURES = __DIR__.'/../../Fixtures/ba/';

    private GeocoderAttrappe $geocoder;

    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime(new \DateTimeImmutable('2026-12-01 08:00:00'));
        $this->geocoder = new GeocoderAttrappe(Geocodierung::keinTreffer());
        self::getContainer()->set(Geocoder::class, $this->geocoder);
    }

    public function testMitDetailsWieBeimEinsammeln(): void
    {
        $eingesammelt = $this->normalisieren(self::ausSuche('10001-1004048536-S'), self::details('10001-1004048536-S'));
        $this->zuordnen($eingesammelt);

        $gelesen = $this->neuLesen($this->gespeichert('10001-1004048536-S'));

        self::assertEquals($eingesammelt, $gelesen);
        // Angaben, die nur die Details liefern, sind dabei
        self::assertNotNull($gelesen);
        self::assertNotNull($gelesen->beschreibung);
        self::assertCount(9, $gelesen->orte);
    }

    public function testOhneDetailsWieBeimEinsammeln(): void
    {
        // Für diese Anzeige wurden keine Details geholt; es zählt nur der Eintrag der Suche.
        $eingesammelt = $this->normalisieren(self::ausSuche('13247-44854-84171687359-0-S'), null);
        $this->zuordnen($eingesammelt);

        $gelesen = $this->neuLesen($this->gespeichert('13247-44854-84171687359-0-S'));

        self::assertEquals($eingesammelt, $gelesen);
        self::assertNotNull($gelesen);
        self::assertNull($gelesen->istVermittlerstelle);
    }

    public function testDetailsAusEinemFrueherenLaufMitNeuerSuche(): void
    {
        // Erster Lauf: neue Anzeige, Suche und Details
        $suche = self::ausSuche('16947-979710724-S');
        $details = self::details('16947-979710724-S');
        $this->zuordnen($this->normalisieren($suche, $details));

        // Späterer Lauf: bekannte Anzeige, nur ein neuer Eintrag der Suche; die Details bleiben in den Rohdaten
        self::mockTime(new \DateTimeImmutable('2026-12-08 08:00:00'));
        $neueSuche = $suche;
        $neueSuche['veroeffentlichungszeitraum'] = ['von' => '2026-12-05'];
        $neueSuche['aenderungsdatum'] = '2026-12-05T10:15:00.000';
        $neueSuche['entfernung'] = 3;
        $this->zuordnen($this->normalisieren($neueSuche, null));

        $anzeige = $this->gespeichert('16947-979710724-S');
        self::assertSame(['suche' => $neueSuche, 'details' => $details], $anzeige->getRohdaten());

        $gelesen = $this->neuLesen($anzeige);

        self::assertEquals($this->normalisieren($neueSuche, $details), $gelesen);
        // Was nur aus den Details kommt, ist noch da
        self::assertNotNull($gelesen);
        self::assertSame($details['stellenangebotsBeschreibung'], $gelesen->beschreibung);
        self::assertFalse($gelesen->istVermittlerstelle);
    }

    /**
     * Liefert die BA einen Ort ohne Koordinaten, geocodiert das Neulesen ihn wie der Abruf in Deutschland („PLZ Ort“
     * zuerst); Orte mit Koordinaten der BA fragt es nicht an (#245).
     */
    public function testOrteOhneKoordinatenWerdenWieBeimAbrufGeocodiert(): void
    {
        $this->geocoder->nachOrt = [
            '26655 Westerstede' => Geocodierung::gefunden(53.25, 7.93),
            '40468 Düsseldorf' => Geocodierung::gefunden(51.27, 6.77),
        ];
        $rohdaten = self::ohneKoordinaten(['suche' => self::ausSuche('10001-1004048536-S'), 'details' => self::details('10001-1004048536-S')], 2);
        $ohneGeocoding = $this->normalisieren($rohdaten['suche'], $rohdaten['details']);

        $gelesen = $this->neuLesen(self::anzeige($rohdaten));

        self::assertNotNull($gelesen);
        self::assertSame(['26655 Westerstede', '40468 Düsseldorf'], $this->geocoder->anfragen);
        self::assertSame([], $this->geocoder->weltweit);
        $orte = $ohneGeocoding->orte;
        self::assertEquals(new NormalisierterOrt('Westerstede', '26655'), $orte[0]);
        self::assertEquals(new NormalisierterOrt('Düsseldorf', '40468'), $orte[1]);
        $orte[0] = new NormalisierterOrt('Westerstede', '26655', 53.25, 7.93);
        $orte[1] = new NormalisierterOrt('Düsseldorf', '40468', 51.27, 6.77);
        self::assertEquals($ohneGeocoding->mitOrten($orte), $gelesen);
    }

    /**
     * Scheitert das Geocoding technisch, liest er die Anzeige trotzdem, ihre Orte vorerst ohne Koordinaten (wie beim
     * Abruf; der tägliche Nachhol-Job versucht es erneut).
     */
    public function testEinTechnischerFehlerDesGeocodingsLaesstDieOrteOhneKoordinaten(): void
    {
        $this->geocoder->ergebnis = Geocodierung::fehler();
        $rohdaten = self::ohneKoordinaten(['suche' => self::ausSuche('10001-1004048536-S'), 'details' => self::details('10001-1004048536-S')], 2);

        $gelesen = $this->neuLesen(self::anzeige($rohdaten));

        self::assertEquals($this->normalisieren($rohdaten['suche'], $rohdaten['details']), $gelesen);
        self::assertNotNull($gelesen);
        self::assertNull($gelesen->orte[0]->lat);
        self::assertNull($gelesen->orte[1]->lat);
        self::assertNotNull($gelesen->orte[2]->lat);
        // Die Suche endet beim Fehler, statt gröber weiterzusuchen.
        self::assertSame(['26655 Westerstede', '40468 Düsseldorf'], $this->geocoder->anfragen);
    }

    /**
     * @param array<mixed> $rohdaten
     */
    #[DataProvider('unbrauchbareRohdaten')]
    public function testUnbrauchbareRohdatenErgebenNichts(array $rohdaten): void
    {
        $anzeige = new Anzeige(new Stelle('Muster GmbH', 'PHP-Entwickler (m/w/d)', new \DateTimeImmutable()), BaNormalisierung::QUELLE, '10001-1004048536-S', new \DateTimeImmutable());
        $anzeige->setRohdaten($rohdaten);

        self::assertNull($this->neuLesen($anzeige));
    }

    /**
     * @return iterable<string, array{array<mixed>}>
     */
    public static function unbrauchbareRohdaten(): iterable
    {
        $suche = self::ausSuche('10001-1004048536-S');
        $details = self::details('10001-1004048536-S');

        yield 'keine Rohdaten' => [[]];
        yield 'nur Details' => [['details' => $details]];
        yield 'Suche ist kein Array' => [['suche' => 'kaputt', 'details' => $details]];
        yield 'Details sind kein Array' => [['suche' => $suche, 'details' => 'kaputt']];
        $ohneFirma = $suche;
        unset($ohneFirma['firma']);
        yield 'ohne Firma (UnbrauchbareBaAnzeige)' => [['suche' => $ohneFirma]];
        $ohneReferenznummer = $suche;
        unset($ohneReferenznummer['referenznummer']);
        yield 'ohne Referenznummer (UnbrauchbareBaAnzeige)' => [['suche' => $ohneReferenznummer]];
    }

    /**
     * @param array<mixed> $rohdaten
     */
    private static function anzeige(array $rohdaten): Anzeige
    {
        $anzeige = new Anzeige(new Stelle('Muster GmbH', 'PHP-Entwickler (m/w/d)', new \DateTimeImmutable()), BaNormalisierung::QUELLE, '10001-1004048536-S', new \DateTimeImmutable());
        $anzeige->setRohdaten($rohdaten);

        return $anzeige;
    }

    /**
     * Die Rohdaten, bei den ersten $anzahl Orten der Details ohne Koordinaten (breite, laenge).
     *
     * @param array{suche: array<mixed>, details: array<mixed>} $rohdaten
     *
     * @return array{suche: array<mixed>, details: array<mixed>}
     */
    private static function ohneKoordinaten(array $rohdaten, int $anzahl): array
    {
        $lokationen = $rohdaten['details']['stellenlokationen'] ?? null;
        self::assertIsArray($lokationen);
        self::assertGreaterThan($anzahl, \count($lokationen));
        for ($i = 0; $i < $anzahl; ++$i) {
            $lokation = $lokationen[$i];
            self::assertIsArray($lokation);
            unset($lokation['breite'], $lokation['laenge']);
            $lokationen[$i] = $lokation;
        }
        $rohdaten['details']['stellenlokationen'] = $lokationen;

        return $rohdaten;
    }

    private function neuLesen(Anzeige $anzeige): ?NormalisierteAnzeige
    {
        return self::getContainer()->get(BaAnzeigeNeuLesen::class)->neuLesen($anzeige);
    }

    /**
     * @param array<mixed>      $suche
     * @param array<mixed>|null $details
     */
    private function normalisieren(array $suche, ?array $details): NormalisierteAnzeige
    {
        return self::getContainer()->get(BaNormalisierung::class)->normalisieren($suche, $details);
    }

    private function zuordnen(NormalisierteAnzeige $anzeige): void
    {
        self::getContainer()->get(Zuordnung::class)->zuordnen($anzeige);
    }

    /**
     * Die Anzeige frisch aus der Datenbank, so wie Trennen sie liest.
     */
    private function gespeichert(string $referenznummer): Anzeige
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $anzeige = self::getContainer()->get(AnzeigeRepository::class)->findOneBy(['quelle' => BaNormalisierung::QUELLE, 'externeId' => $referenznummer]);
        self::assertInstanceOf(Anzeige::class, $anzeige);

        return $anzeige;
    }

    /**
     * @return array<mixed>
     */
    private static function ausSuche(string $referenznummer): array
    {
        $suche = self::json('suche-v6-normal.json');
        self::assertIsArray($suche['ergebnisliste'] ?? null);
        foreach ($suche['ergebnisliste'] as $eintrag) {
            if (\is_array($eintrag) && ($eintrag['referenznummer'] ?? null) === $referenznummer) {
                return $eintrag;
            }
        }
        self::fail('Nicht in den Such-Fixtures: '.$referenznummer);
    }

    /**
     * @return array<mixed>
     */
    private static function details(string $referenznummer): array
    {
        return self::json('details-'.$referenznummer.'.json');
    }

    /**
     * @return array<mixed>
     */
    private static function json(string $datei): array
    {
        $inhalt = file_get_contents(self::FIXTURES.$datei);
        self::assertIsString($inhalt);
        $daten = json_decode($inhalt, true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($daten);

        return $daten;
    }
}
