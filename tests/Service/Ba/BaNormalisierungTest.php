<?php

declare(strict_types=1);

namespace App\Tests\Service\Ba;

use App\Entity\Arbeitsmodell;
use App\Service\Ba\BaGehalt;
use App\Service\Ba\BaNormalisierung;
use App\Service\Ba\UnbrauchbareBaAnzeige;
use App\Service\Zuordnung\NormalisierterOrt;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BaNormalisierungTest extends TestCase
{
    private const string FIXTURES = __DIR__.'/../../Fixtures/ba/';

    public function testSucheUndDetailsErgebenEineNormalisierteAnzeige(): void
    {
        $suche = self::ausSuche('10001-1004048536-S');
        $details = self::details('10001-1004048536-S');

        $anzeige = self::normalisierung()->normalisieren($suche, $details);

        self::assertSame('ba', $anzeige->quelle);
        self::assertSame('10001-1004048536-S', $anzeige->externeId);
        self::assertSame('AVENDIS GmbH', $anzeige->firma);
        self::assertSame('Senior PHP Fullstack Developer (w/m/d)', $anzeige->titel);
        self::assertSame($details['stellenangebotsBeschreibung'], $anzeige->beschreibung);
        self::assertStringStartsWith('Wir, die AVENDIS GmbH, sind aktuell auf der Suche', (string) $anzeige->beschreibung);
        self::assertSame('https://www.arbeitsagentur.de/jobsuche/jobdetail/10001-1004048536-S', $anzeige->url);
        self::assertEquals(new \DateTimeImmutable('2026-11-20 00:00:00'), $anzeige->veroeffentlichtAm);
        self::assertSame(['suche' => $suche, 'details' => $details], $anzeige->rohdaten);
        self::assertNull($anzeige->branche);
        self::assertSame([48000, 60000, false], [$anzeige->gehaltMin, $anzeige->gehaltMax, $anzeige->gehaltHochgerechnet]);
        self::assertSame(Arbeitsmodell::HomeofficeMoeglich, $anzeige->arbeitsmodell);
        // Beide Vermittler-Flags fehlen in diesen Details.
        self::assertNull($anzeige->istVermittlerstelle);
    }

    public function testAlleOrteKommenAusDenDetailsMitKoordinaten(): void
    {
        // Die Suche mit `wo` liefert nur den Ort in der Nähe (München), die Details alle neun.
        $suche = self::ausSuche('10001-1004048536-S');
        self::assertCount(1, self::liste($suche['stellenlokationen']));

        $anzeige = self::normalisierung()->normalisieren($suche, self::details('10001-1004048536-S'));

        self::assertCount(9, $anzeige->orte);
        self::assertEquals(new NormalisierterOrt('Westerstede', '26655', 53.253290394, 7.928812358), $anzeige->orte[0]);
        self::assertEquals(new NormalisierterOrt('München', '81673', 48.132639, 11.615427), $anzeige->orte[2]);
        self::assertEquals(new NormalisierterOrt('Greven, Westfalen', '48268', 52.129602, 7.6943475), $anzeige->orte[7]);
    }

    public function testOrteOhnePlzBehaltenIhreKoordinaten(): void
    {
        $anzeige = self::normalisierung()->normalisieren(self::ausSuche('10001-1004064778-S'), self::details('10001-1004064778-S'));

        self::assertCount(5, $anzeige->orte);
        self::assertEquals(new NormalisierterOrt('Münster, Westfalen', null, 51.951311107, 7.62349267), $anzeige->orte[4]);
    }

    public function testOrtOhneKoordinatenOderOhneOrtsnamen(): void
    {
        $suche = self::ausSuche('18700-103790X356472-S');
        $details = self::details('18700-103790X356472-S');
        $details['stellenlokationen'] = [
            ['adresse' => ['plz' => '80807', 'ort' => 'München']],
            ['adresse' => ['plz' => '12345', 'region' => 'BAYERN'], 'breite' => 48.1, 'laenge' => 11.5],
            ['adresse' => ['ort' => '  '], 'breite' => 48.1, 'laenge' => 11.5],
            'kaputt',
            ['adresse' => ['ort' => 'Penzberg', 'plz' => 82377], 'breite' => 47, 'laenge' => '11.3'],
        ];

        $anzeige = self::normalisierung()->normalisieren($suche, $details);

        self::assertEquals([
            new NormalisierterOrt('München', '80807', null, null),
            // Koordinaten nur, wenn beide Zahlen sind
            new NormalisierterOrt('Penzberg', null, null, null),
        ], $anzeige->orte);
    }

    public function testExterneUrlHatVorrangVorDemLinkZurJobboerse(): void
    {
        $details = self::details('19157-6sa2fhdmcq-S');
        $details['externeURL'] = 'https://karriere.example.org/stellen/4711';

        $anzeige = self::normalisierung()->normalisieren(self::ausSuche('19157-6sa2fhdmcq-S'), $details);

        self::assertSame('https://karriere.example.org/stellen/4711', $anzeige->url);
    }

    public function testLeereExterneUrlErgibtDenLinkZurJobboerse(): void
    {
        $details = self::details('19157-6sa2fhdmcq-S');
        $details['externeURL'] = ' ';

        $anzeige = self::normalisierung()->normalisieren(self::ausSuche('19157-6sa2fhdmcq-S'), $details);

        self::assertSame('https://www.arbeitsagentur.de/jobsuche/jobdetail/19157-6sa2fhdmcq-S', $anzeige->url);
    }

    public function testVeroeffentlichungIstDieErsteVeroeffentlichung(): void
    {
        // Wieder veröffentlicht: erste Veröffentlichung 28.10., aktueller Zeitraum ab 12.11.
        $anzeige = self::normalisierung()->normalisieren(self::ausSuche('16947-979710724-S'), self::details('16947-979710724-S'));

        self::assertEquals(new \DateTimeImmutable('2026-10-28 00:00:00'), $anzeige->veroeffentlichtAm);
    }

    public function testOhneErsteVeroeffentlichungZaehltDerVeroeffentlichungszeitraum(): void
    {
        $details = self::details('16947-979710724-S');
        unset($details['datumErsteVeroeffentlichung']);
        $suche = self::ausSuche('16947-979710724-S');
        unset($suche['datumErsteVeroeffentlichung']);

        $anzeige = self::normalisierung()->normalisieren($suche, $details);

        self::assertEquals(new \DateTimeImmutable('2026-11-12 00:00:00'), $anzeige->veroeffentlichtAm);
    }

    public function testUngueltigesDatumErgibtKeineVeroeffentlichung(): void
    {
        $suche = ['referenznummer' => 'X-1', 'firma' => 'Muster GmbH', 'stellenangebotsTitel' => 'Entwickler', 'datumErsteVeroeffentlichung' => '20.11.2026'];

        self::assertNull(self::normalisierung()->normalisieren($suche, null)->veroeffentlichtAm);
    }

    public function testGehaltKommtAusDemParser(): void
    {
        $details = self::details('19157-6sa2fhdmcq-S');
        $details['verguetungsangabe'] = 'STUNDENLOHN';
        $details['artDerVerguetung'] = 'FESTGEHALT';
        $details['festgehalt'] = 15.0;

        $anzeige = self::normalisierung()->normalisieren(self::ausSuche('19157-6sa2fhdmcq-S'), $details);

        self::assertSame([31200, 31200, true], [$anzeige->gehaltMin, $anzeige->gehaltMax, $anzeige->gehaltHochgerechnet]);
    }

    public function testKeineGehaltsangabeErgibtUnbekanntesGehalt(): void
    {
        $anzeige = self::normalisierung()->normalisieren(self::ausSuche('19157-6sa2fhdmcq-S'), self::details('19157-6sa2fhdmcq-S'));

        self::assertSame([null, null, false], [$anzeige->gehaltMin, $anzeige->gehaltMax, $anzeige->gehaltHochgerechnet]);
    }

    /**
     * @param array<mixed> $homeoffice Felder, die in die Details gemischt werden
     */
    #[DataProvider('homeoffice')]
    public function testArbeitsmodellAusHomeofficemoeglich(array $homeoffice, Arbeitsmodell $erwartet): void
    {
        $details = self::details('18700-103790X356472-S');
        unset($details['homeofficemoeglich']);
        $suche = self::ausSuche('18700-103790X356472-S');
        unset($suche['homeofficemoeglich']);

        $anzeige = self::normalisierung()->normalisieren($suche, $homeoffice + $details);

        self::assertSame($erwartet, $anzeige->arbeitsmodell);
    }

    /**
     * @return iterable<string, array{array<mixed>, Arbeitsmodell}>
     */
    public static function homeoffice(): iterable
    {
        yield 'true' => [['homeofficemoeglich' => true], Arbeitsmodell::HomeofficeMoeglich];
        yield 'false' => [['homeofficemoeglich' => false], Arbeitsmodell::Unbekannt];
        yield 'fehlt' => [[], Arbeitsmodell::Unbekannt];
        yield 'kein Wahrheitswert' => [['homeofficemoeglich' => 'true'], Arbeitsmodell::Unbekannt];
    }

    public function testArbeitsmodellAusDenFixtures(): void
    {
        $n = self::normalisierung();

        self::assertSame(Arbeitsmodell::Unbekannt, $n->normalisieren(self::ausSuche('18700-103790X356472-S'), self::details('18700-103790X356472-S'))->arbeitsmodell);
        self::assertSame(Arbeitsmodell::Unbekannt, $n->normalisieren(self::ausSuche('19157-6sa2fhdmcq-S'), self::details('19157-6sa2fhdmcq-S'))->arbeitsmodell);
        self::assertSame(Arbeitsmodell::HomeofficeMoeglich, $n->normalisieren(self::ausSuche('16947-979710724-S'), self::details('16947-979710724-S'))->arbeitsmodell);
    }

    /**
     * @param array<mixed> $flags Vermittler-Flags, die in die Details gemischt werden
     */
    #[DataProvider('vermittlerFlags')]
    public function testVermittlerstelleAusDenFlagsDerDetails(array $flags, ?bool $erwartet): void
    {
        $details = self::details('19157-6sa2fhdmcq-S');
        unset($details['istArbeitnehmerUeberlassung'], $details['istPrivateArbeitsvermittlung']);

        $anzeige = self::normalisierung()->normalisieren(self::ausSuche('19157-6sa2fhdmcq-S'), $flags + $details);

        self::assertSame($erwartet, $anzeige->istVermittlerstelle);
    }

    /**
     * @return iterable<string, array{array<mixed>, ?bool}>
     */
    public static function vermittlerFlags(): iterable
    {
        yield 'Arbeitnehmerüberlassung' => [['istArbeitnehmerUeberlassung' => true, 'istPrivateArbeitsvermittlung' => false], true];
        yield 'private Arbeitsvermittlung' => [['istArbeitnehmerUeberlassung' => false, 'istPrivateArbeitsvermittlung' => true], true];
        yield 'beide true' => [['istArbeitnehmerUeberlassung' => true, 'istPrivateArbeitsvermittlung' => true], true];
        yield 'true, das andere fehlt' => [['istPrivateArbeitsvermittlung' => true], true];
        yield 'beide false' => [['istArbeitnehmerUeberlassung' => false, 'istPrivateArbeitsvermittlung' => false], false];
        yield 'beide fehlen' => [[], null];
        yield 'false, das andere fehlt' => [['istArbeitnehmerUeberlassung' => false], null];
        yield 'kein Wahrheitswert zählt als fehlend' => [['istArbeitnehmerUeberlassung' => 'true', 'istPrivateArbeitsvermittlung' => false], null];
    }

    public function testVermittlerFlagsAusDenFixtures(): void
    {
        $n = self::normalisierung();

        // nur `istPrivateArbeitsvermittlung: true`
        self::assertTrue($n->normalisieren(self::ausSuche('10001-1004064778-S'), self::details('10001-1004064778-S'))->istVermittlerstelle);
        // beide false
        self::assertFalse($n->normalisieren(self::ausSuche('16947-979710724-S'), self::details('16947-979710724-S'))->istVermittlerstelle);
        // beide fehlen
        self::assertNull($n->normalisieren(self::ausSuche('10001-1004048536-S'), self::details('10001-1004048536-S'))->istVermittlerstelle);
    }

    public function testOhneDetailsNurAusDerSuche(): void
    {
        $suche = self::ausSuche('10001-1004048536-S');

        $anzeige = self::normalisierung()->normalisieren($suche, null);

        self::assertSame('10001-1004048536-S', $anzeige->externeId);
        self::assertSame('AVENDIS GmbH', $anzeige->firma);
        self::assertSame('Senior PHP Fullstack Developer (w/m/d)', $anzeige->titel);
        self::assertNull($anzeige->beschreibung);
        self::assertNull($anzeige->istVermittlerstelle);
        self::assertEquals([new NormalisierterOrt('München', '81673', 48.132639, 11.615427)], $anzeige->orte);
        self::assertSame(['suche' => $suche], $anzeige->rohdaten);
        self::assertSame([48000, 60000], [$anzeige->gehaltMin, $anzeige->gehaltMax]);
        self::assertSame(Arbeitsmodell::HomeofficeMoeglich, $anzeige->arbeitsmodell);
        self::assertEquals(new \DateTimeImmutable('2026-11-20 00:00:00'), $anzeige->veroeffentlichtAm);
    }

    public function testDetailsHabenVorrangVorDerSuche(): void
    {
        $suche = self::ausSuche('19157-6sa2fhdmcq-S');
        $suche['firma'] = 'Alte Firma GmbH';
        $suche['stellenangebotsTitel'] = 'Alter Titel';
        $details = self::details('19157-6sa2fhdmcq-S');

        $anzeige = self::normalisierung()->normalisieren($suche, $details);

        self::assertSame($details['firma'], $anzeige->firma);
        self::assertSame($details['stellenangebotsTitel'], $anzeige->titel);
    }

    public function testFehlendeFelderDerDetailsKommenAusDerSuche(): void
    {
        $suche = self::ausSuche('19157-6sa2fhdmcq-S');
        $details = ['referenznummer' => '19157-6sa2fhdmcq-S', 'stellenangebotsBeschreibung' => 'Text'];

        $anzeige = self::normalisierung()->normalisieren($suche, $details);

        self::assertSame($suche['firma'], $anzeige->firma);
        self::assertSame($suche['stellenangebotsTitel'], $anzeige->titel);
        self::assertSame('Text', $anzeige->beschreibung);
        self::assertCount(1, $anzeige->orte);
    }

    /**
     * @param array<mixed> $suche
     */
    #[DataProvider('unbrauchbar')]
    public function testOhneReferenznummerFirmaOderTitelIstDieAnzeigeUnbrauchbar(array $suche, string $meldung): void
    {
        $this->expectException(UnbrauchbareBaAnzeige::class);
        $this->expectExceptionMessage($meldung);

        self::normalisierung()->normalisieren($suche, null);
    }

    /**
     * @return iterable<string, array{array<mixed>, string}>
     */
    public static function unbrauchbar(): iterable
    {
        $gut = ['referenznummer' => 'X-1', 'firma' => 'Muster GmbH', 'stellenangebotsTitel' => 'Entwickler'];

        yield 'ohne Referenznummer' => [array_diff_key($gut, ['referenznummer' => 1]), 'ohne Referenznummer'];
        yield 'leere Referenznummer' => [['referenznummer' => ' '] + $gut, 'ohne Referenznummer'];
        yield 'ohne Firma' => [array_diff_key($gut, ['firma' => 1]), 'X-1: ohne Firma'];
        yield 'ohne Titel' => [['stellenangebotsTitel' => ''] + $gut, 'X-1: ohne Titel'];
        yield 'Titel keine Zeichenkette' => [['stellenangebotsTitel' => 42] + $gut, 'X-1: ohne Titel'];
    }

    private static function normalisierung(): BaNormalisierung
    {
        return new BaNormalisierung(new BaGehalt());
    }

    /**
     * @return array<mixed>
     */
    private static function ausSuche(string $referenznummer): array
    {
        foreach (['suche-v6-normal.json', 'suche-v6-ohne-datumsgrenze.json'] as $datei) {
            $suche = self::json($datei);
            foreach (self::liste($suche['ergebnisliste']) as $eintrag) {
                self::assertIsArray($eintrag);
                if (($eintrag['referenznummer'] ?? null) === $referenznummer) {
                    return $eintrag;
                }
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

    /**
     * @return list<mixed>
     */
    private static function liste(mixed $wert): array
    {
        self::assertIsArray($wert);
        self::assertTrue(array_is_list($wert));

        return $wert;
    }
}
