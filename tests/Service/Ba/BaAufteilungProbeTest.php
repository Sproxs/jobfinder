<?php

declare(strict_types=1);

namespace App\Tests\Service\Ba;

use App\Service\Ba\BaAufteilungProbe;
use App\Service\Testdaten\Anonymisierung;
use App\Tests\BaJobsucheAttrappe;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Live-Prüfung, ob sich eine Abfrage über 10.000 Treffer nach den Facetten aufteilen lässt (`app:ba:probe-aufteilung`).
 * Hier gegen eine nachgebaute BA: `befristung` teilt sauber, `berufsfeld` verliert bei einem Wert mit Komma Treffer.
 */
final class BaAufteilungProbeTest extends TestCase
{
    private string $ziel;
    private BaJobsucheAttrappe $jobsuche;

    protected function setUp(): void
    {
        $this->ziel = sys_get_temp_dir().'/jobfinder-ba-aufteilung-'.bin2hex(random_bytes(4));
        $this->jobsuche = new BaJobsucheAttrappe(static function (string $pfad): array {
            parse_str((string) parse_url($pfad, \PHP_URL_QUERY), $p);
            $b = \is_string($p['befristung'] ?? null) ? $p['befristung'] : null;
            $f = \is_string($p['berufsfeld'] ?? null) ? $p['berufsfeld'] : null;
            $befristung = ['1' => 2000, '2' => 15000, '3' => 8000];
            $berufsfeld = ['Informatik' => 20000, 'Erziehung, Sozialarbeit' => 5000];
            $max = match (true) {
                null !== $b && null !== $f => 12000,
                null !== $b => $befristung[$b] ?? 0,
                // Wert mit Komma: die BA liest ihn als zwei Werte und findet weniger
                null !== $f => 'Informatik' === $f ? 20000 : 1000,
                default => 25000,
            };
            $facetten = ['befristung' => ['counts' => $befristung], 'berufsfeld' => ['counts' => $berufsfeld]];
            if (null !== $b) {
                $facetten = ['befristung' => ['counts' => [$b => $max]], 'berufsfeld' => ['counts' => ['Informatik' => 12000, 'Erziehung, Sozialarbeit' => $max - 12000]]];
            }
            $daten = [
                'maxErgebnisse' => $max,
                'facetten' => $facetten,
                'ergebnisliste' => [['referenznummer' => 'r-1', 'firma' => 'Beispiel GmbH', 'beschreibung' => 'Ansprechpartnerin Frau Petra Schmidt, petra.schmidt@example.com']],
            ];

            return [200, json_encode($daten, \JSON_THROW_ON_ERROR), 'application/json'];
        });
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->ziel);
    }

    public function testFragtJedenWertDerFacettenAlsTeilabfrageAbUndVergleichtDieTrefferzahlen(): void
    {
        $ergebnis = $this->probe()->ausfuehren($this->ziel, 'Mitarbeiter');

        self::assertSame('v6/jobs?was=Mitarbeiter&angebotsart=1&size=1', $this->jobsuche->pfade[0]);
        self::assertContains('v6/jobs?was=Mitarbeiter&angebotsart=1&size=1&befristung=2', $this->jobsuche->pfade);
        self::assertContains('v6/jobs?was=Mitarbeiter&angebotsart=1&size=1&berufsfeld=Erziehung%2C%20Sozialarbeit', $this->jobsuche->pfade);
        // Kombiniert: größter Wert von befristung, darin der größte von berufsfeld
        self::assertContains('v6/jobs?was=Mitarbeiter&angebotsart=1&size=1&befristung=2&berufsfeld=Informatik', $this->jobsuche->pfade);
        self::assertCount(1 + 3 + 2 + 1, $this->jobsuche->pfade);

        self::assertSame(25000, $ergebnis->maxErgebnisse);
        self::assertSame(['befristung' => [25000, 25000, true], 'berufsfeld' => [25000, 21000, false]], $ergebnis->facetten);

        $bericht = self::json($this->ziel.'/aufteilung.json');
        self::assertSame('2026-11-27', $bericht['abgerufenAm']);
        self::assertSame('Mitarbeiter', $bericht['was']);
        self::assertSame(25000, $bericht['maxErgebnisse']);
        self::assertSame(['befristung', 'berufsfeld'], array_keys(self::feld($bericht, 'facetten')));
        $befristung = self::feld($bericht, 'facetten', 'befristung');
        self::assertSame([25000, 25000, true], [$befristung['summeFacette'] ?? null, $befristung['summeTeilabfragen'] ?? null, $befristung['teiltGenau'] ?? null]);
        self::assertSame(
            ['wert' => 'Erziehung, Sozialarbeit', 'facette' => 5000, 'teilabfrage' => 1000, 'datei' => 'teil-berufsfeld-2.json'],
            self::feld($bericht, 'facetten', 'berufsfeld', 'werte', 1),
        );
        self::assertFalse(self::feld($bericht, 'facetten', 'berufsfeld')['teiltGenau'] ?? null);
        self::assertSame(['filter' => ['befristung' => '2', 'berufsfeld' => 'Informatik'], 'facette' => 12000, 'teilabfrage' => 12000, 'datei' => 'kombiniert.json'], $bericht['kombiniert']);
        self::assertSame([], $ergebnis->warnungen);
    }

    public function testLegtJedeAntwortAnonymisiertAbUndListetSie(): void
    {
        $this->probe()->ausfuehren($this->ziel, 'Mitarbeiter');

        $bericht = self::json($this->ziel.'/aufteilung.json');
        $dateien = array_column(self::feld($bericht, 'dateien'), 'datei');
        self::assertSame(['gesamt.json', 'teil-befristung-1.json', 'teil-befristung-2.json', 'teil-befristung-3.json', 'teil-berufsfeld-1.json', 'teil-berufsfeld-2.json', 'kombiniert.json'], $dateien);
        foreach ($dateien as $datei) {
            self::assertFileExists($this->ziel.'/'.$datei);
        }
        self::assertSame(['datei' => 'teil-befristung-2.json', 'pfad' => 'v6/jobs?was=Mitarbeiter&angebotsart=1&size=1&befristung=2', 'status' => 200, 'contentType' => 'application/json'], self::feld($bericht, 'dateien', 2));

        $inhalt = (string) file_get_contents($this->ziel.'/gesamt.json');
        self::assertStringNotContainsString('Petra', $inhalt);
        self::assertStringNotContainsString('petra.schmidt@example.com', $inhalt);
        self::assertStringContainsString('Beispiel GmbH', $inhalt);
    }

    public function testWarntBeiZuWenigTrefferUndEntferntDenLetztenLauf(): void
    {
        $this->probe()->ausfuehren($this->ziel, 'Mitarbeiter');
        file_put_contents($this->ziel.'/eigene-notiz.txt', 'bleibt');
        $this->jobsuche = new BaJobsucheAttrappe(static fn (): array => [200, '{"maxErgebnisse": 83, "facetten": {"befristung": {"counts": {"2": 83}}}, "ergebnisliste": [{"referenznummer": "r-1"}]}', 'application/json']);

        $ergebnis = $this->probe()->ausfuehren($this->ziel, 'PHP');

        self::assertSame(['Die Abfrage hat nur 83 Treffer; für die Prüfung braucht es mehr als 10.000 (Option --was).'], $ergebnis->warnungen);
        self::assertFileDoesNotExist($this->ziel.'/teil-berufsfeld-2.json');
        self::assertFileExists($this->ziel.'/eigene-notiz.txt');
    }

    public function testWarntBeiFehlerhaftenAntworten(): void
    {
        $this->jobsuche = new BaJobsucheAttrappe(static function (string $pfad): array {
            if (str_contains($pfad, 'befristung=')) {
                return [400, '{"messages": [{"code": "EINGABEN_UNVOLLSTAENDIG_ODER_FEHLERHAFT", "path": "befristung"}]}', 'application/json'];
            }

            return [200, '{"maxErgebnisse": 25000, "facetten": {"befristung": {"counts": {"1": 25000}}}}', 'application/json'];
        });

        $ergebnis = $this->probe()->ausfuehren($this->ziel, 'Mitarbeiter');

        self::assertSame(['Teilabfrage befristung=1: HTTP 400'], $ergebnis->warnungen);
        self::assertSame(['befristung' => [25000, 0, false], 'berufsfeld' => [0, 0, false]], $ergebnis->facetten);
    }

    private function probe(): BaAufteilungProbe
    {
        return new BaAufteilungProbe($this->jobsuche, new Anonymisierung(), new MockClock('2026-11-27 04:00:00'));
    }

    /**
     * @return array<mixed>
     */
    private static function json(string $datei): array
    {
        $daten = json_decode((string) file_get_contents($datei), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($daten);

        return $daten;
    }

    /**
     * Verschachteltes Feld, das selbst ein Array sein muss.
     *
     * @param array<mixed> $daten
     *
     * @return array<mixed>
     */
    private static function feld(array $daten, string|int ...$schluessel): array
    {
        foreach ($schluessel as $s) {
            $daten = $daten[$s] ?? null;
            self::assertIsArray($daten, (string) $s);
        }

        return $daten;
    }
}
