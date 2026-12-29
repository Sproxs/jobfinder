<?php

declare(strict_types=1);

namespace App\Tests\Service\Ba;

use App\Repository\AnzeigeRepository;
use App\Repository\StelleRepository;
use App\Service\Ba\BaAntwort;
use App\Service\Ba\BaDetails;
use App\Service\Ba\BaGehalt;
use App\Service\Ba\BaJobsuche;
use App\Service\Ba\BaNormalisierung;
use App\Service\Ba\HttpBaJobsuche;
use App\Service\Bewerbungsadresse\Bewerbungsadressenablage;
use App\Service\Zuordnung\NormalisierteAnzeige;
use App\Service\Zuordnung\Zuordnung;
use App\Tests\BaJobsucheAttrappe;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\Exception\TimeoutException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class BaDetailsTest extends KernelTestCase
{
    use TestzustandZuruecksetzen;

    private const string FIXTURES = __DIR__.'/../../Fixtures/ba/';

    /** Referenznummern mit gespeicherten Details */
    private const array MIT_DETAILS = [
        '10001-1004048536-S',
        '10001-1004064778-S',
        '16947-979710724-S',
        '18700-103790X356472-S',
        '19157-6sa2fhdmcq-S',
        '20208-7893b1db22ca47d1859-S',
    ];

    public function testHoltDetailsNurFuerNochUnbekannteAnzeigen(): void
    {
        $this->anzeigeAnlegen('ba', '16947-979710724-S');
        // Gleiche externe ID bei einer anderen Quelle zählt nicht.
        $this->anzeigeAnlegen('arbeitnow', '19157-6sa2fhdmcq-S');
        $jobsuche = self::jobsuche();

        $ergebnis = $this->baDetails($jobsuche)->holen(self::ausSuche('16947-979710724-S', '19157-6sa2fhdmcq-S', '10001-1004064778-S'));

        self::assertSame([
            'v4/jobdetails/'.base64_encode('19157-6sa2fhdmcq-S'),
            'v4/jobdetails/'.base64_encode('10001-1004064778-S'),
        ], $jobsuche->pfade);
        self::assertSame(['16947-979710724-S', '19157-6sa2fhdmcq-S', '10001-1004064778-S'], self::externeIds($ergebnis->anzeigen));
        self::assertSame(2, $ergebnis->detailsGeholt);
        self::assertSame(1, $ergebnis->bekannt);
        self::assertSame(0, $ergebnis->uebersprungen);
    }

    public function testBekannteAnzeigeKommtNurAusDerSuche(): void
    {
        $this->anzeigeAnlegen('ba', '16947-979710724-S');
        $suche = self::ausSuche('16947-979710724-S');

        $ergebnis = $this->baDetails(self::jobsuche())->holen($suche);

        self::assertCount(1, $ergebnis->anzeigen);
        self::assertSame(['suche' => $suche[0]], $ergebnis->anzeigen[0]->rohdaten);
        self::assertNull($ergebnis->anzeigen[0]->beschreibung);
    }

    public function testNeueAnzeigeEnthaeltSucheUndDetails(): void
    {
        $suche = self::ausSuche('10001-1004064778-S');

        $ergebnis = $this->baDetails(self::jobsuche())->holen($suche);

        self::assertCount(1, $ergebnis->anzeigen);
        $anzeige = $ergebnis->anzeigen[0];
        self::assertSame(['suche', 'details'], array_keys($anzeige->rohdaten));
        self::assertSame($suche[0], $anzeige->rohdaten['suche']);
        self::assertNotNull($anzeige->beschreibung);
        self::assertTrue($anzeige->istVermittlerstelle);
        self::assertCount(5, $anzeige->orte);
    }

    public function testNichtMehrVorhandeneAnzeigeWirdUebersprungenUndGezaehlt(): void
    {
        $jobsuche = self::jobsuche([
            '10001-1004048536-S' => [404, self::datei('details-unbekannt.json'), 'application/json'],
            '10001-1004064778-S' => [404, '', null],
        ]);

        $ergebnis = $this->baDetails($jobsuche)->holen(self::ausSuche('10001-1004048536-S', '18700-103790X356472-S', '10001-1004064778-S'));

        self::assertSame(['18700-103790X356472-S'], self::externeIds($ergebnis->anzeigen));
        self::assertSame(1, $ergebnis->detailsGeholt);
        self::assertSame(2, $ergebnis->uebersprungen);
        self::assertSame([
            '10001-1004048536-S: Details HTTP 404 (STELLENANGEBOT_NICHT_GEFUNDEN)',
            '10001-1004064778-S: Details HTTP 404',
        ], $ergebnis->gruende);
    }

    public function testFehlerBeimDetailabrufWerdenUebersprungenStattAbzustuerzen(): void
    {
        $jobsuche = new class implements BaJobsuche {
            public function suche(array $parameter, string $version = 'v6'): BaAntwort
            {
                throw new \LogicException('nicht erwartet');
            }

            public function details(string $referenznummer): BaAntwort
            {
                $pfad = 'v4/jobdetails/'.base64_encode($referenznummer);

                return match ($referenznummer) {
                    '10001-1004048536-S' => throw new TimeoutException('Idle timeout reached'),
                    '10001-1004064778-S' => new BaAntwort($pfad, 500, 'text/html', '<html>'),
                    '16947-979710724-S' => new BaAntwort($pfad, 200, 'application/json', '{kaputt'),
                    '18700-103790X356472-S' => new BaAntwort($pfad, 200, 'application/json', '[1, 2]'),
                    default => new BaAntwort($pfad, 200, 'application/json', (string) file_get_contents(__DIR__.'/../../Fixtures/ba/details-'.$referenznummer.'.json')),
                };
            }
        };

        $ergebnis = $this->baDetails($jobsuche)->holen(self::ausSuche(
            '10001-1004048536-S',
            '10001-1004064778-S',
            '16947-979710724-S',
            '18700-103790X356472-S',
            '19157-6sa2fhdmcq-S',
        ));

        self::assertSame(['19157-6sa2fhdmcq-S'], self::externeIds($ergebnis->anzeigen));
        self::assertSame(4, $ergebnis->uebersprungen);
        self::assertSame([
            '10001-1004048536-S: Details nicht abrufbar (Idle timeout reached)',
            '10001-1004064778-S: Details HTTP 500',
            '16947-979710724-S: Details sind kein gültiges JSON',
            '18700-103790X356472-S: Details sind keine Anzeige',
        ], $ergebnis->gruende);
    }

    public function testUnbrauchbarerEintragDerSucheWirdUebersprungenUndGezaehlt(): void
    {
        $eintraege = self::ausSuche('18700-103790X356472-S');
        $ohneReferenz = $eintraege[0];
        unset($ohneReferenz['referenznummer']);
        $ohneTitel = self::ausSuche('19157-6sa2fhdmcq-S')[0];
        unset($ohneTitel['stellenangebotsTitel']);
        $jobsuche = self::jobsuche(['19157-6sa2fhdmcq-S' => [200, '{"referenznummer": "19157-6sa2fhdmcq-S"}', 'application/json']]);

        $ergebnis = $this->baDetails($jobsuche)->holen([$ohneReferenz, ...$eintraege, $ohneTitel]);

        self::assertSame(['18700-103790X356472-S'], self::externeIds($ergebnis->anzeigen));
        self::assertSame(2, $ergebnis->uebersprungen);
        // Ohne Referenznummer gibt es keinen Abruf; ohne Titel in Suche und Details ist die Anzeige unbrauchbar.
        self::assertCount(2, $jobsuche->pfade);
        self::assertSame(['Anzeige ohne Referenznummer', '19157-6sa2fhdmcq-S: ohne Titel'], $ergebnis->gruende);
    }

    public function testDoppelteAnzeigeImSelbenLaufWirdNurEinmalAbgerufen(): void
    {
        $jobsuche = self::jobsuche();

        $ergebnis = $this->baDetails($jobsuche)->holen(self::ausSuche('18700-103790X356472-S', '18700-103790X356472-S'));

        self::assertCount(1, $jobsuche->pfade);
        self::assertSame(['18700-103790X356472-S'], self::externeIds($ergebnis->anzeigen));
        self::assertSame(1, $ergebnis->detailsGeholt);
    }

    public function testOhneEintraegeGibtEsKeinenAbruf(): void
    {
        $jobsuche = self::jobsuche();

        $ergebnis = $this->baDetails($jobsuche)->holen([]);

        self::assertSame([], $jobsuche->pfade);
        self::assertSame([], $ergebnis->anzeigen);
        self::assertSame([0, 0, 0], [$ergebnis->detailsGeholt, $ergebnis->bekannt, $ergebnis->uebersprungen]);
    }

    public function testDetailabrufeSindGedrosselt(): void
    {
        $uhr = new MockClock('2026-11-25 12:00:00');
        $antworten = array_map(
            static fn (string $nr): MockResponse => new MockResponse(self::datei('details-'.$nr.'.json'), ['response_headers' => ['content-type' => 'application/json']]),
            ['18700-103790X356472-S', '19157-6sa2fhdmcq-S', '20208-7893b1db22ca47d1859-S'],
        );
        // Dieselbe Drossel wie die Suche (BA_ABSTAND_SEKUNDEN, hier 1,5 s)
        $jobsuche = new HttpBaJobsuche(new MockHttpClient($antworten), $uhr, 1.5);

        $ergebnis = $this->baDetails($jobsuche)->holen(self::ausSuche('18700-103790X356472-S', '19157-6sa2fhdmcq-S', '20208-7893b1db22ca47d1859-S'));

        self::assertSame(3, $ergebnis->detailsGeholt);
        self::assertSame('2026-11-25 12:00:03', $uhr->now()->format('Y-m-d H:i:s'));
    }

    private function baDetails(BaJobsuche $jobsuche): BaDetails
    {
        return new BaDetails($jobsuche, new BaNormalisierung(new BaGehalt()), self::getContainer()->get(AnzeigeRepository::class));
    }

    private function anzeigeAnlegen(string $quelle, string $externeId): void
    {
        $zuordnung = new Zuordnung(
            self::getContainer()->get(EntityManagerInterface::class),
            self::getContainer()->get(AnzeigeRepository::class),
            self::getContainer()->get(StelleRepository::class),
            new MockClock('2026-11-25 08:00:00'),
            self::getContainer()->get(Bewerbungsadressenablage::class),
        );
        $zuordnung->zuordnen(new NormalisierteAnzeige($quelle, $externeId, 'Muster GmbH', 'Entwickler '.$externeId));
    }

    /**
     * Details aus den Fixtures; für die übrigen Referenznummern 404 wie bei der BA.
     *
     * @param array<string, array{int, string, ?string}> $sonderfaelle
     */
    private static function jobsuche(array $sonderfaelle = []): BaJobsucheAttrappe
    {
        return new BaJobsucheAttrappe(static function (string $pfad) use ($sonderfaelle): array {
            self::assertStringStartsWith('v4/jobdetails/', $pfad);
            $nr = base64_decode(substr($pfad, \strlen('v4/jobdetails/')), true);
            self::assertIsString($nr);
            if (isset($sonderfaelle[$nr])) {
                return $sonderfaelle[$nr];
            }
            if (\in_array($nr, self::MIT_DETAILS, true)) {
                return [200, self::datei('details-'.$nr.'.json'), 'application/json'];
            }

            return [404, self::datei('details-unbekannt.json'), 'application/json'];
        });
    }

    /**
     * Einträge aus `suche-v6-normal.json` in der angegebenen Reihenfolge.
     *
     * @return list<array<mixed>>
     */
    private static function ausSuche(string ...$referenznummern): array
    {
        $suche = json_decode(self::datei('suche-v6-normal.json'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($suche);
        self::assertIsArray($suche['ergebnisliste']);
        $nachNummer = [];
        foreach ($suche['ergebnisliste'] as $eintrag) {
            self::assertIsArray($eintrag);
            self::assertIsString($eintrag['referenznummer']);
            $nachNummer[$eintrag['referenznummer']] = $eintrag;
        }

        return array_values(array_map(static fn (string $nr): array => $nachNummer[$nr] ?? self::fail('Nicht in der Suche: '.$nr), $referenznummern));
    }

    /**
     * @param list<NormalisierteAnzeige> $anzeigen
     *
     * @return list<string>
     */
    private static function externeIds(array $anzeigen): array
    {
        return array_map(static fn (NormalisierteAnzeige $a): string => $a->externeId, $anzeigen);
    }

    private static function datei(string $name): string
    {
        $inhalt = file_get_contents(self::FIXTURES.$name);
        self::assertIsString($inhalt);

        return $inhalt;
    }
}
