<?php

declare(strict_types=1);

namespace App\Tests\Service\Ba;

use App\Service\Ba\BaProbe;
use App\Service\Testdaten\Anonymisierung;
use App\Tests\BaJobsucheAttrappe;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;

final class BaProbeTest extends TestCase
{
    private const JSON = 'application/json';

    private string $ziel;

    protected function setUp(): void
    {
        $this->ziel = sys_get_temp_dir().'/jobfinder-ba-probe-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->ziel);
    }

    public function testLegtFuerJedeSucheEineDateiMitRohantwortAn(): void
    {
        $this->probe()->ausfuehren($this->ziel);

        $abrufe = $this->abrufe();
        self::assertSame('2026-11-24', $abrufe['abgerufenAm']);
        self::assertSame([
            'suche-v6-normal.json',
            'suche-v4-normal.txt',
            'suche-v6-homeoffice.json',
            'suche-v6-ohne-vermittler.json',
            'suche-v6-ohne-datumsgrenze.json',
            'suche-v6-leer.json',
            'suche-v6-seite-hinter-ende.json',
            'fehler-size-zu-gross.json',
        ], \array_slice(array_column($abrufe['dateien'], 'datei'), 0, 8));

        $normal = $this->eintrag('suche-v6-normal.json');
        self::assertSame(200, $normal['status']);
        self::assertSame(self::JSON, $normal['contentType']);
        self::assertSame('v6/jobs?was=PHP&wo=M%C3%BCnchen&umkreis=25&angebotsart=1&size=25&veroeffentlichtseit=28', $normal['pfad']);
        self::assertStringContainsString('arbeitszeit=ho', $this->eintrag('suche-v6-homeoffice.json')['pfad']);
        self::assertStringContainsString('zeitarbeit=false&pav=false', $this->eintrag('suche-v6-ohne-vermittler.json')['pfad']);
        self::assertStringNotContainsString('veroeffentlichtseit', $this->eintrag('suche-v6-ohne-datumsgrenze.json')['pfad']);
        self::assertStringStartsWith('v4/jobs?', $this->eintrag('suche-v4-normal.txt')['pfad']);
        self::assertSame(403, $this->eintrag('suche-v4-normal.txt')['status']);
        self::assertSame(' ', file_get_contents($this->ziel.'/suche-v4-normal.txt'));
        self::assertSame(400, $this->eintrag('fehler-size-zu-gross.json')['status']);
    }

    public function testRuftDetailsFuerDieErstenSechsVerschiedenenAnzeigenUndEineUnbekannteAb(): void
    {
        $this->probe()->ausfuehren($this->ziel);

        $details = array_values(array_filter(
            array_column($this->abrufe()['dateien'], 'datei'),
            static fn (string $datei): bool => str_starts_with($datei, 'details-'),
        ));
        self::assertSame([
            'details-A-1-S.json',
            'details-B-2-S.json',
            'details-C-3-S.json',
            'details-D-4-S.json',
            'details-E-5-S.json',
            'details-F-6-S.json',
            'details-unbekannt.txt',
        ], $details);
        self::assertSame(404, $this->eintrag('details-unbekannt.txt')['status']);
        self::assertSame('', file_get_contents($this->ziel.'/details-unbekannt.txt'));
        self::assertSame('v4/jobdetails/'.base64_encode('A-1-S'), $this->eintrag('details-A-1-S.json')['pfad']);
    }

    public function testAnonymisiertUndBehaeltJsonTypenBei(): void
    {
        $this->probe()->ausfuehren($this->ziel);

        $inhalt = (string) file_get_contents($this->ziel.'/details-A-1-S.json');
        self::assertStringNotContainsString('ela.temizsoy@firma.de', $inhalt);
        self::assertStringContainsString(Anonymisierung::MAIL, $inhalt);
        self::assertStringContainsString('"gehaltsspanneVon": 48000.0', $inhalt, 'Kommazahl bleibt Kommazahl');
        self::assertStringContainsString('"leer": {}', $inhalt, 'leeres Objekt bleibt Objekt');
        self::assertStringContainsString('"ort": "München"', $inhalt, 'Umlaute unmaskiert');
        self::assertStringEndsWith("}\n", $inhalt);
    }

    public function testSammeltVerschiedeneVerguetungsangabenMitHaeufigkeit(): void
    {
        $this->probe()->ausfuehren($this->ziel);

        $verguetung = json_decode((string) file_get_contents($this->ziel.'/verguetung.json'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($verguetung);
        self::assertIsArray($verguetung['abfragen'] ?? null);
        self::assertCount(5, $verguetung['abfragen']);
        self::assertSame([
            ['anzahl' => 10, 'angaben' => ['verguetungsangabe' => 'KEINE_ANGABEN']],
            ['anzahl' => 5, 'angaben' => ['verguetungsangabe' => 'JAHRESGEHALT', 'artDerVerguetung' => 'GEHALTSSPANNE', 'gehaltsspanneVon' => 48000.0, 'gehaltsspanneBis' => 60000]],
            ['anzahl' => 5, 'angaben' => ['verguetungsangabe' => 'STUNDENLOHN', 'artDerVerguetung' => 'FESTGEHALT', 'festgehalt' => 15.67]],
        ], $verguetung['werte'] ?? null);
        self::assertSame(['verguetung.json'], $this->abrufe()['auswertungen']);
    }

    public function testMeldetZuWenigeDetailsOderVerguetungswerte(): void
    {
        $ergebnis = $this->probe()->ausfuehren($this->ziel);

        self::assertSame([
            'Nur 3 verschiedene Vergütungsangaben gefunden, erwartet mindestens 20.',
        ], $ergebnis->warnungen);
        self::assertSame(6, $ergebnis->anzahlDetails);
    }

    public function testEntferntDateienDesLetztenLaufsUndLaesstAndereStehen(): void
    {
        $dateisystem = new Filesystem();
        $dateisystem->dumpFile($this->ziel.'/details-ALT-S.json', '{}');
        $dateisystem->dumpFile($this->ziel.'/abrufe.json', json_encode(['dateien' => [['datei' => 'details-ALT-S.json']]], \JSON_THROW_ON_ERROR));
        $dateisystem->dumpFile($this->ziel.'/README.md', 'bleibt');

        $this->probe()->ausfuehren($this->ziel);

        self::assertFileDoesNotExist($this->ziel.'/details-ALT-S.json');
        self::assertFileExists($this->ziel.'/README.md');
    }

    private function probe(): BaProbe
    {
        return new BaProbe(new BaJobsucheAttrappe(self::antwort(...)), new Anonymisierung(), new MockClock('2026-11-24 22:00:00'));
    }

    /**
     * @return array{int, string, ?string}
     */
    private static function antwort(string $pfad): array
    {
        if (str_starts_with($pfad, 'v4/jobs')) {
            return [403, ' ', 'text/plain'];
        }
        if (str_starts_with($pfad, 'v4/jobdetails/')) {
            $referenznummer = base64_decode(substr($pfad, \strlen('v4/jobdetails/')), true);
            if ('10000-0000000000-S' === $referenznummer) {
                return [404, '', null];
            }

            return [200, <<<JSON
                {"referenznummer":"{$referenznummer}","gehaltsspanneVon":48000.0,"leer":{},
                 "stellenlokationen":[{"adresse":{"ort":"M\\u00fcnchen"}}],
                 "stellenangebotsBeschreibung":"Bewerbung an ela.temizsoy@firma.de"}
                JSON, self::JSON];
        }
        if (str_contains($pfad, 'size=1000')) {
            return [400, '{"messages":[{"code":"EINGABEN_UNVOLLSTAENDIG_ODER_FEHLERHAFT","path":"size"}]}', self::JSON];
        }
        if (str_contains($pfad, 'size=100')) {
            return [200, self::ergebnisliste([
                ['verguetungsangabe' => 'KEINE_ANGABEN', 'referenznummer' => 'V-1'],
                ['verguetungsangabe' => 'JAHRESGEHALT', 'artDerVerguetung' => 'GEHALTSSPANNE', 'gehaltsspanneVon' => 48000.0, 'gehaltsspanneBis' => 60000, 'firma' => 'X'],
                ['verguetungsangabe' => 'KEINE_ANGABEN', 'referenznummer' => 'V-2'],
                ['verguetungsangabe' => 'STUNDENLOHN', 'artDerVerguetung' => 'FESTGEHALT', 'festgehalt' => 15.67],
            ]), self::JSON];
        }

        $referenznummern = match (true) {
            str_contains($pfad, 'arbeitszeit=ho') => [],
            str_contains($pfad, 'zeitarbeit=false') => ['C-3-S', 'D-4-S'],
            str_contains($pfad, 'veroeffentlichtseit=28') => ['A-1-S', 'B-2-S', 'C-3-S'],
            str_contains($pfad, 'page=') => [],
            str_contains($pfad, 'was=PHP') => ['A-1-S', 'E-5-S', 'F-6-S', 'G-7-S'],
            default => [],
        };

        return [200, self::ergebnisliste(array_map(
            static fn (string $referenznummer): array => ['referenznummer' => $referenznummer],
            $referenznummern,
        )), self::JSON];
    }

    /**
     * @param list<array<string, mixed>> $anzeigen
     */
    private static function ergebnisliste(array $anzeigen): string
    {
        $antwort = ['maxErgebnisse' => \count($anzeigen), 'page' => 1, 'size' => 25];
        if ([] !== $anzeigen) {
            $antwort['ergebnisliste'] = $anzeigen;
        }

        return json_encode($antwort, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * @return array{abgerufenAm: string, dateien: list<array{datei: string, pfad: string, status: int, contentType: ?string}>, auswertungen: list<string>}
     */
    private function abrufe(): array
    {
        /** @var array{abgerufenAm: string, dateien: list<array{datei: string, pfad: string, status: int, contentType: ?string}>, auswertungen: list<string>} $abrufe */
        $abrufe = json_decode((string) file_get_contents($this->ziel.'/abrufe.json'), true, flags: \JSON_THROW_ON_ERROR);

        return $abrufe;
    }

    /**
     * @return array{datei: string, pfad: string, status: int, contentType: ?string}
     */
    private function eintrag(string $datei): array
    {
        foreach ($this->abrufe()['dateien'] as $eintrag) {
            if ($eintrag['datei'] === $datei) {
                return $eintrag;
            }
        }

        self::fail("{$datei} fehlt in abrufe.json");
    }
}
