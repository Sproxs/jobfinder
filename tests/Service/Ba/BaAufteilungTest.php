<?php

declare(strict_types=1);

namespace App\Tests\Service\Ba;

use App\Service\Ba\BaAbfrage;
use App\Service\Ba\BaAufteilung;
use App\Service\Ba\BaSuche;
use App\Tests\BaJobsucheAttrappe;
use PHPUnit\Framework\TestCase;

/**
 * Voll-Abgleich von Abfragen mit mehr als 10.000 Treffern (Konzept § 4.3, docs/quellen.md „Facetten zum Aufteilen“):
 * Die Abfrage wird anhand der Facetten der ersten Seite in Teilabfragen zerlegt, die zusammen alle Treffer abdecken.
 *
 * Die BA ist hier nachgebaut: Jede (Teil-)Abfrage hat eine Trefferzahl, Facetten und ein paar Anzeigen auf Seite 1;
 * Seite 2 ist leer, die Teilabfrage ist damit vollständig gelesen.
 */
final class BaAufteilungTest extends TestCase
{
    private BaJobsucheAttrappe $jobsuche;

    /** @var array<string, array{int, array<string, array<int|string, int>>, list<string>}|array{int, string}> Filter → Trefferzahl, Facetten, Referenznummern; oder HTTP-Status und Inhalt */
    private array $welt = [];

    protected function setUp(): void
    {
        $this->jobsuche = new BaJobsucheAttrappe(function (string $pfad): array {
            parse_str((string) parse_url($pfad, \PHP_URL_QUERY), $parameter);
            $filter = array_diff_key($parameter, array_flip(['was', 'wo', 'umkreis', 'angebotsart', 'zeitarbeit', 'pav', 'page', 'size']));
            $schluessel = http_build_query($filter);
            $antwort = $this->welt[$schluessel] ?? throw new \LogicException('Unerwartete Abfrage: '.$pfad);
            if (2 === \count($antwort)) {
                return [$antwort[0], $antwort[1], 'text/plain'];
            }
            [$maxErgebnisse, $facetten, $nummern] = $antwort;
            $daten = ['maxErgebnisse' => $maxErgebnisse, 'facetten' => array_map(static fn (array $counts): array => ['counts' => $counts, 'maxCount' => $maxErgebnisse], $facetten)];
            if ('1' === ($parameter['page'] ?? null) && [] !== $nummern) {
                $daten['ergebnisliste'] = array_map(static fn (string $nummer): array => ['referenznummer' => $nummer], $nummern);
            }

            return [200, json_encode($daten, \JSON_THROW_ON_ERROR), 'application/json'];
        });
    }

    public function testEineAbfrageBisZehntausendTrefferWirdNichtAufgeteilt(): void
    {
        $this->welt[''] = [10000, ['befristung' => ['1' => 4000, '2' => 6000]], ['a', 'b']];

        $ergebnis = $this->aufteilung()->suchen(self::abfrage(), 100);

        self::assertSame(['v6/jobs?was=Mitarbeiter&angebotsart=1&page=1&size=100', 'v6/jobs?was=Mitarbeiter&angebotsart=1&page=2&size=100'], $this->jobsuche->pfade);
        self::assertSame(['a', 'b'], self::nummern($ergebnis->anzeigen));
        self::assertTrue($ergebnis->vollstaendig);
        self::assertSame(0, $ergebnis->teilabfragen);
    }

    public function testEineAbfrageUeberZehntausendTrefferWirdNachDerErstenFacetteZerlegt(): void
    {
        $this->welt[''] = [25000, ['befristung' => ['1' => 8000, '2' => 9000, '3' => 8000], 'berufsfeld' => ['A' => 20000, 'B' => 5000]], ['x', 'y']];
        $this->welt['befristung=1'] = [8000, [], ['a', 'b']];
        $this->welt['befristung=2'] = [9000, [], ['c']];
        $this->welt['befristung=3'] = [8000, [], ['d', 'e']];

        $ergebnis = $this->aufteilung()->suchen(self::abfrage(), 100);

        // Nur die erste Seite der ganzen Abfrage, dann jede Teilabfrage bis zur leeren Seite
        self::assertSame([
            'v6/jobs?was=Mitarbeiter&angebotsart=1&page=1&size=100',
            'v6/jobs?was=Mitarbeiter&angebotsart=1&befristung=1&page=1&size=100',
            'v6/jobs?was=Mitarbeiter&angebotsart=1&befristung=1&page=2&size=100',
            'v6/jobs?was=Mitarbeiter&angebotsart=1&befristung=2&page=1&size=100',
            'v6/jobs?was=Mitarbeiter&angebotsart=1&befristung=2&page=2&size=100',
            'v6/jobs?was=Mitarbeiter&angebotsart=1&befristung=3&page=1&size=100',
            'v6/jobs?was=Mitarbeiter&angebotsart=1&befristung=3&page=2&size=100',
        ], $this->jobsuche->pfade);
        self::assertSame(['a', 'b', 'c', 'd', 'e'], self::nummern($ergebnis->anzeigen));
        self::assertSame(25000, $ergebnis->maxErgebnisse);
        self::assertSame(7, $ergebnis->abgerufeneSeiten);
        self::assertTrue($ergebnis->vollstaendig);
        self::assertNull($ergebnis->unvollstaendigWeil());
        self::assertSame(3, $ergebnis->teilabfragen);
        self::assertEquals(self::abfrage(), $ergebnis->abfrage);
        self::assertSame([], $ergebnis->filter);
    }

    public function testEineZuGrosseTeilabfrageWirdNachEinerWeiterenFacetteZerlegt(): void
    {
        $this->welt[''] = [25000, ['befristung' => ['1' => 10000, '2' => 15000]], []];
        $this->welt['befristung=1'] = [10000, [], ['a']];
        $this->welt['befristung=2'] = [15000, ['befristung' => ['2' => 15000], 'berufsfeld' => ['Informatik' => 9000, 'Erziehung, Sozialarbeit' => 6000]], []];
        $this->welt['befristung=2&berufsfeld=Informatik'] = [9000, [], ['b']];
        $this->welt['befristung=2&berufsfeld=Erziehung%2C+Sozialarbeit'] = [6000, [], ['c']];

        $ergebnis = $this->aufteilung()->suchen(self::abfrage(), 100);

        self::assertContains('v6/jobs?was=Mitarbeiter&angebotsart=1&befristung=2&berufsfeld=Erziehung%2C%20Sozialarbeit&page=1&size=100', $this->jobsuche->pfade);
        self::assertSame(['a', 'b', 'c'], self::nummern($ergebnis->anzeigen));
        self::assertTrue($ergebnis->vollstaendig);
        self::assertSame(25000, $ergebnis->maxErgebnisse);
        self::assertSame(4, $ergebnis->teilabfragen);
    }

    public function testEineFacetteMitNurEinemWertTeiltNichtUndWirdUebersprungen(): void
    {
        $this->welt[''] = [12000, ['befristung' => ['2' => 12000], 'berufsfeld' => ['A' => 7000, 'B' => 5000, 'C' => 0]], []];
        $this->welt['berufsfeld=A'] = [7000, [], ['a']];
        $this->welt['berufsfeld=B'] = [5000, [], ['b']];

        $ergebnis = $this->aufteilung()->suchen(self::abfrage(), 100);

        self::assertSame(['a', 'b'], self::nummern($ergebnis->anzeigen));
        self::assertTrue($ergebnis->vollstaendig);
        self::assertSame(2, $ergebnis->teilabfragen);
    }

    /**
     * Ohne weitere Facette wird die zu große Teilabfrage wie bisher bis zur 10.000er-Grenze durchgeblättert;
     * die Abfrage bleibt unvollständig.
     */
    public function testLaesstSichEineTeilabfrageNichtWeiterZerlegenBleibtDieAbfrageUnvollstaendig(): void
    {
        $this->welt[''] = [25000, ['befristung' => ['1' => 10000, '2' => 15000]], []];
        $this->welt['befristung=1'] = [10000, [], ['a']];
        $this->welt['befristung=2'] = [15000, ['befristung' => ['2' => 15000]], ['b']];

        $ergebnis = $this->aufteilung()->suchen(self::abfrage(), 100);

        self::assertSame(['a', 'b'], self::nummern($ergebnis->anzeigen));
        self::assertFalse($ergebnis->vollstaendig);
        self::assertNull($ergebnis->fehler);
        self::assertSame('Teilabfrage befristung=2: mehr als 10.000 Treffer (15000), lässt sich nicht weiter aufteilen', $ergebnis->unvollstaendigWeil());
        self::assertSame(2, $ergebnis->teilabfragen);
    }

    public function testOhneFacettenBleibtEineZuGrosseAbfrageUnvollstaendig(): void
    {
        $this->welt[''] = [25000, [], ['a']];

        $ergebnis = $this->aufteilung()->suchen(self::abfrage(), 100);

        self::assertFalse($ergebnis->vollstaendig);
        self::assertSame('mehr als 10.000 Treffer (25000), lässt sich nicht weiter aufteilen', $ergebnis->unvollstaendigWeil());
        self::assertSame(0, $ergebnis->teilabfragen);
        self::assertSame(['a'], self::nummern($ergebnis->anzeigen));
    }

    /**
     * Die Facette verspricht 25.000, die Teilabfragen liefern zusammen nur 24.000 Treffer: Mindestens eine
     * Anzeige ist durch keine Teilabfrage erfasst, also darf im Voll-Abgleich nichts verschwinden.
     */
    public function testEineLueckeZwischenDenTeilabfragenMachtDieAbfrageUnvollstaendig(): void
    {
        $this->welt[''] = [25000, ['befristung' => ['1' => 8000, '2' => 9000, '3' => 8000]], []];
        $this->welt['befristung=1'] = [8000, [], ['a']];
        $this->welt['befristung=2'] = [9000, [], ['b']];
        $this->welt['befristung=3'] = [7000, [], ['c']];

        $ergebnis = $this->aufteilung()->suchen(self::abfrage(), 100);

        self::assertSame(['a', 'b', 'c'], self::nummern($ergebnis->anzeigen));
        self::assertFalse($ergebnis->vollstaendig);
        self::assertNull($ergebnis->fehler);
        self::assertSame('Die Teilabfragen nach befristung decken nur 24000 von 25000 Treffern ab', $ergebnis->unvollstaendigWeil());
    }

    public function testDieFacettenDeckenNichtAlleTrefferAb(): void
    {
        // Die Facette zählt nur 20.000 von 25.000; die Teilabfragen bestätigen die Lücke
        $this->welt[''] = [25000, ['befristung' => ['1' => 10000, '2' => 10000]], []];
        $this->welt['befristung=1'] = [10000, [], ['a']];
        $this->welt['befristung=2'] = [10000, [], ['b']];

        $ergebnis = $this->aufteilung()->suchen(self::abfrage(), 100);

        self::assertFalse($ergebnis->vollstaendig);
        self::assertSame('Die Teilabfragen nach befristung decken nur 20000 von 25000 Treffern ab', $ergebnis->unvollstaendigWeil());
    }

    public function testEinFehlerInEinerTeilabfrageMachtDieAbfrageUnvollstaendig(): void
    {
        $this->welt[''] = [25000, ['befristung' => ['1' => 8000, '2' => 9000, '3' => 8000]], []];
        $this->welt['befristung=1'] = [8000, [], ['a']];
        $this->welt['befristung=2'] = [500, 'Interner Fehler'];
        $this->welt['befristung=3'] = [8000, [], ['c']];

        $ergebnis = $this->aufteilung()->suchen(self::abfrage(), 100);

        self::assertSame(['a', 'c'], self::nummern($ergebnis->anzeigen));
        self::assertFalse($ergebnis->vollstaendig);
        self::assertSame('Teilabfrage befristung=2: Seite 1: HTTP 500', $ergebnis->fehler);
        self::assertSame(3, $ergebnis->teilabfragen);
    }

    public function testEinFehlerAufDerErstenSeiteBeendetDieSuche(): void
    {
        $this->welt[''] = [500, 'Interner Fehler'];

        $ergebnis = $this->aufteilung()->suchen(self::abfrage(), 100);

        self::assertFalse($ergebnis->vollstaendig);
        self::assertSame('Seite 1: HTTP 500', $ergebnis->fehler);
        self::assertCount(1, $this->jobsuche->pfade);
    }

    public function testEineAnzeigeAusMehrerenTeilabfragenKommtNurEinmal(): void
    {
        // Verschiebt sich eine Anzeige während des Abgleichs zwischen zwei Teilabfragen, liefern beide sie.
        $this->welt[''] = [12000, ['befristung' => ['1' => 6000, '2' => 6000]], []];
        $this->welt['befristung=1'] = [6000, [], ['a', 'b']];
        $this->welt['befristung=2'] = [6000, [], ['b', 'c']];

        $ergebnis = $this->aufteilung()->suchen(self::abfrage(), 100);

        self::assertSame(['a', 'b', 'c'], self::nummern($ergebnis->anzeigen));
        self::assertTrue($ergebnis->vollstaendig);
    }

    public function testDasSeitenlimitGiltFuerJedeTeilabfrage(): void
    {
        $this->welt[''] = [12000, ['befristung' => ['1' => 6000, '2' => 6000]], []];
        $this->welt['befristung=1'] = [6000, [], ['a']];
        $this->welt['befristung=2'] = [6000, [], ['b']];

        $ergebnis = $this->aufteilung()->suchen(self::abfrage(), 1);

        self::assertSame(['a', 'b'], self::nummern($ergebnis->anzeigen));
        self::assertFalse($ergebnis->vollstaendig);
        self::assertSame('Teilabfrage befristung=1: Seitenlimit von 1 Seiten erreicht (1 von 6000 Anzeigen)', $ergebnis->unvollstaendigWeil());
    }

    private function aufteilung(): BaAufteilung
    {
        return new BaAufteilung(new BaSuche($this->jobsuche, 10, 100));
    }

    private static function abfrage(): BaAbfrage
    {
        return BaAbfrage::deutschlandweit('Mitarbeiter', false);
    }

    /**
     * @param list<array<mixed>> $anzeigen
     *
     * @return list<mixed>
     */
    private static function nummern(array $anzeigen): array
    {
        return array_map(static fn (array $anzeige): mixed => $anzeige['referenznummer'] ?? null, $anzeigen);
    }
}
