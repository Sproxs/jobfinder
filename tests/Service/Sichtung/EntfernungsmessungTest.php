<?php

declare(strict_types=1);

namespace App\Tests\Service\Sichtung;

use App\Entity\Jobsuchender;
use App\Entity\Stelle;
use App\Service\Ba\BaGehalt;
use App\Service\Ba\BaNormalisierung;
use App\Service\Sichtung\Entfernungsmessung;
use App\Service\Sichtung\OrtMitEntfernung;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Entfernung = Luftlinie vom Wohnort zum nächstgelegenen Ort der Stelle mit Koordinaten (Konzept § 4.5).
 * Die erwarteten Werte sind unabhängig vom Code nach der Haversine-Formel (Erdradius 6371 km) berechnet.
 */
final class EntfernungsmessungTest extends TestCase
{
    /** Neun Orte von Westerstede bis Cottbus, alle mit Koordinaten */
    private const string NEUN_ORTE = 'details-10001-1004048536-S.json';

    /**
     * @return iterable<string, array{float, float, int}>
     */
    public static function wohnorte(): iterable
    {
        // nächster Ort München (59,34 km), danach Mannheim (211 km)
        yield 'Augsburg → München' => [48.3705449, 10.8979522, 59];
        // nächster Ort Bremen (89,53 km), wird kaufmännisch gerundet
        yield 'Hamburg → Bremen' => [53.550341, 10.000654, 90];
        // nächster Ort Fulda (86,82 km)
        yield 'Kassel → Fulda' => [51.3154546, 9.4924096, 87];
    }

    #[DataProvider('wohnorte')]
    public function testLuftlinieZumNaechstgelegenenOrtMitEchtenKoordinaten(float $lat, float $lon, int $erwartet): void
    {
        $stelle = self::stelleAusFixture(self::NEUN_ORTE);

        self::assertCount(9, $stelle->getOrte());
        self::assertSame($erwartet, (new Entfernungsmessung())->ortslage(self::jobsuchender($lat, $lon), $stelle)->entfernungKm);
    }

    public function testEinzelnerOrtAusEinerEchtenAnzeige(): void
    {
        // München 80807, von Augsburg 54,97 km
        $stelle = self::stelleAusFixture('details-18700-103790X356472-S.json');

        self::assertSame(55, (new Entfernungsmessung())->ortslage(self::jobsuchender(48.3705449, 10.8979522), $stelle)->entfernungKm);
    }

    public function testGleicherOrtIstNullKilometerEntfernt(): void
    {
        $stelle = self::stelle();
        $stelle->ortHinzufuegen('München', '81673', 48.132639, 11.615427);

        $lage = (new Entfernungsmessung())->ortslage(self::jobsuchender(48.132639, 11.615427), $stelle);

        self::assertSame(0, $lage->entfernungKm);
    }

    public function testOrteOhneKoordinatenZaehlenNicht(): void
    {
        $stelle = self::stelle();
        $stelle->ortHinzufuegen('Augsburg', null, null, null);
        $stelle->ortHinzufuegen('München', '81673', 48.132639, 11.615427);

        $lage = (new Entfernungsmessung())->ortslage(self::jobsuchender(48.3705449, 10.8979522), $stelle);

        self::assertSame(59, $lage->entfernungKm);
        self::assertTrue($lage->stelleHatKoordinaten);
    }

    public function testOhneOrtMitKoordinatenBleibtDieEntfernungLeer(): void
    {
        $stelle = self::stelle();
        $stelle->ortHinzufuegen('Augsburg', '86150', null, null);

        $lage = (new Entfernungsmessung())->ortslage(self::jobsuchender(48.3705449, 10.8979522), $stelle);

        self::assertNull($lage->entfernungKm);
        self::assertTrue($lage->wohnortBekannt);
        self::assertFalse($lage->stelleHatKoordinaten);
        self::assertTrue($lage->istOrtOhneKoordinaten());
    }

    public function testStelleOhneOrtIstWieOhneKoordinaten(): void
    {
        $lage = (new Entfernungsmessung())->ortslage(self::jobsuchender(48.3705449, 10.8979522), self::stelle());

        self::assertNull($lage->entfernungKm);
        self::assertTrue($lage->istOrtOhneKoordinaten());
    }

    public function testOhneGefundenenWohnortBleibtDieEntfernungLeer(): void
    {
        $jobsuchender = new Jobsuchender('a@example.org', new \DateTimeImmutable('2026-11-28 10:00:00'));
        $jobsuchender->setWohnort('Irgendwo', null, null);

        $lage = (new Entfernungsmessung())->ortslage($jobsuchender, self::stelleAusFixture(self::NEUN_ORTE));

        self::assertNull($lage->entfernungKm);
        self::assertFalse($lage->wohnortBekannt);
        self::assertTrue($lage->stelleHatKoordinaten);
        self::assertFalse($lage->istOrtOhneKoordinaten());
    }

    public function testNaechsterOrtIstDerNaechstgelegeneMitKoordinaten(): void
    {
        $stelle = self::stelle();
        $stelle->ortHinzufuegen('Ohne Koordinaten', null, null, null);
        $stelle->ortHinzufuegen('Mannheim', '68161', 49.4874592, 8.4660395);
        $stelle->ortHinzufuegen('München', '81673', 48.132639, 11.615427);

        $ort = (new Entfernungsmessung())->naechsterOrt(self::jobsuchender(48.3705449, 10.8979522), $stelle);

        self::assertSame('München', $ort?->getLabel());
    }

    public function testNaechsterOrtOhneWohnortIstDerErsteOrt(): void
    {
        $stelle = self::stelle();
        $stelle->ortHinzufuegen('Mannheim', '68161', 49.4874592, 8.4660395);
        $stelle->ortHinzufuegen('München', '81673', 48.132639, 11.615427);

        $ort = (new Entfernungsmessung())->naechsterOrt(new Jobsuchender('a@example.org', new \DateTimeImmutable()), $stelle);

        self::assertSame('Mannheim', $ort?->getLabel());
    }

    public function testNaechsterOrtOhneKoordinatenIstDerErsteOrt(): void
    {
        $stelle = self::stelle();
        $stelle->ortHinzufuegen('Mannheim', null, null, null);
        $stelle->ortHinzufuegen('München', null, null, null);

        self::assertSame('Mannheim', (new Entfernungsmessung())->naechsterOrt(self::jobsuchender(48.3705449, 10.8979522), $stelle)?->getLabel());
    }

    public function testStelleOhneOrtHatKeinenNaechstenOrt(): void
    {
        self::assertNull((new Entfernungsmessung())->naechsterOrt(self::jobsuchender(48.3705449, 10.8979522), self::stelle()));
    }

    public function testAlleOrteMitEntfernungNaechstgelegenerZuerst(): void
    {
        $stelle = self::stelleAusFixture(self::NEUN_ORTE);

        $orte = (new Entfernungsmessung())->orteMitEntfernung(self::jobsuchender(48.3705449, 10.8979522), $stelle);

        self::assertCount(9, $orte);
        // von Augsburg: München 59,34 km, Mannheim 211 km (siehe wohnorte())
        self::assertSame('München', $orte[0]->ort->getLabel());
        self::assertSame(59, $orte[0]->entfernungKm);
        self::assertSame('Mannheim', $orte[1]->ort->getLabel());
        $entfernungen = array_map(static fn (OrtMitEntfernung $ort): ?int => $ort->entfernungKm, $orte);
        self::assertNotContains(null, $entfernungen);
        $sortiert = $entfernungen;
        sort($sortiert);
        self::assertSame($sortiert, $entfernungen);
    }

    public function testOrteOhneKoordinatenStehenOhneEntfernungAmEnde(): void
    {
        $stelle = self::stelle();
        $stelle->ortHinzufuegen('Hamburg', null, null, null);
        $stelle->ortHinzufuegen('Mannheim', '68161', 49.4874592, 8.4660395);
        $stelle->ortHinzufuegen('Berlin', null, null, null);
        $stelle->ortHinzufuegen('München', '81673', 48.132639, 11.615427);

        $orte = (new Entfernungsmessung())->orteMitEntfernung(self::jobsuchender(48.3705449, 10.8979522), $stelle);

        self::assertSame(
            // Mannheim mit diesen Koordinaten 216,75 km
            [['München', 59], ['Mannheim', 217], ['Hamburg', null], ['Berlin', null]],
            array_map(static fn (OrtMitEntfernung $ort): array => [$ort->ort->getLabel(), $ort->entfernungKm], $orte),
        );
    }

    public function testOhneWohnortAlleOrteOhneEntfernungInIhrerReihenfolge(): void
    {
        $stelle = self::stelle();
        $stelle->ortHinzufuegen('Mannheim', '68161', 49.4874592, 8.4660395);
        $stelle->ortHinzufuegen('München', '81673', 48.132639, 11.615427);

        $orte = (new Entfernungsmessung())->orteMitEntfernung(new Jobsuchender('a@example.org', new \DateTimeImmutable()), $stelle);

        self::assertSame(
            [['Mannheim', null], ['München', null]],
            array_map(static fn (OrtMitEntfernung $ort): array => [$ort->ort->getLabel(), $ort->entfernungKm], $orte),
        );
    }

    public function testStelleOhneOrtHatKeineOrteMitEntfernung(): void
    {
        self::assertSame([], (new Entfernungsmessung())->orteMitEntfernung(self::jobsuchender(48.3705449, 10.8979522), self::stelle()));
    }

    private static function jobsuchender(float $lat, float $lon): Jobsuchender
    {
        $jobsuchender = new Jobsuchender('a@example.org', new \DateTimeImmutable('2026-11-28 10:00:00'));
        $jobsuchender->setWohnort('Wohnort', $lat, $lon);

        return $jobsuchender;
    }

    private static function stelle(): Stelle
    {
        return new Stelle('Beispiel GmbH', 'PHP-Entwickler', new \DateTimeImmutable('2026-11-28 10:00:00'));
    }

    /**
     * Stelle mit den Orten einer echten BA-Anzeige, wie die Normalisierung sie liefert.
     */
    private static function stelleAusFixture(string $datei): Stelle
    {
        $inhalt = file_get_contents(__DIR__.'/../../Fixtures/ba/'.$datei);
        self::assertIsString($inhalt);
        $details = json_decode($inhalt, true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($details);
        /** @var array<string, mixed> $details */
        $anzeige = (new BaNormalisierung(new BaGehalt()))->normalisieren($details, $details);

        $stelle = self::stelle();
        foreach ($anzeige->orte as $ort) {
            $stelle->ortHinzufuegen($ort->label, $ort->plz, $ort->lat, $ort->lon);
        }

        return $stelle;
    }
}
