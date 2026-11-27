<?php

declare(strict_types=1);

namespace App\Tests\Service\Ba;

use App\Service\Ba\BaAbfrage;
use App\Service\Ba\BaAntwort;
use App\Service\Ba\BaJobsuche;
use App\Service\Ba\BaSuche;
use App\Service\Ba\BaSuchergebnis;
use App\Tests\BaJobsucheAttrappe;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TimeoutException;

final class BaSucheTest extends TestCase
{
    private const string FIXTURES = __DIR__.'/../../Fixtures/ba/';

    public function testFragtJedeSeiteMitDenParameternDerAbfrageAb(): void
    {
        $jobsuche = self::seiten(['suche-v6-normal.json']);

        $ergebnis = (new BaSuche($jobsuche, 10, 25))->suchen(new BaAbfrage('PHP', 'München', 25, true), 28);

        self::assertSame(
            ['v6/jobs?was=PHP&wo=M%C3%BCnchen&umkreis=25&angebotsart=1&zeitarbeit=false&pav=false&veroeffentlichtseit=28&page=1&size=25'],
            $jobsuche->pfade,
        );
        self::assertCount(16, $ergebnis->anzeigen);
        self::assertSame(16, $ergebnis->maxErgebnisse);
        self::assertSame(1, $ergebnis->abgerufeneSeiten);
        self::assertTrue($ergebnis->vollstaendig);
        self::assertNull($ergebnis->fehler);
        self::assertSame('10001-1004048536-S', $ergebnis->anzeigen[0]['referenznummer'] ?? null);
    }

    public function testOhneVeroeffentlichtseitFragtOhneDatumsgrenzeAb(): void
    {
        $jobsuche = self::seiten(['suche-v6-normal.json']);

        (new BaSuche($jobsuche, 10, 25))->suchen(BaAbfrage::deutschlandweit('PHP', false));

        self::assertSame(['v6/jobs?was=PHP&angebotsart=1&page=1&size=25'], $jobsuche->pfade);
    }

    public function testBlaettertBisZurLeerenSeite(): void
    {
        // Seite 1 und 2: je 25 von 83 Anzeigen, Seite 3: hinter dem Ende (200 ohne `ergebnisliste`)
        $jobsuche = self::seiten(['suche-v6-ohne-datumsgrenze.json', 'suche-v6-ohne-datumsgrenze.json', 'suche-v6-seite-hinter-ende.json']);

        $ergebnis = (new BaSuche($jobsuche, 10, 25))->suchen(new BaAbfrage('PHP', 'München', 25, false));

        self::assertCount(3, $jobsuche->pfade);
        self::assertStringEndsWith('&page=3&size=25', $jobsuche->pfade[2]);
        self::assertCount(50, $ergebnis->anzeigen);
        self::assertSame(3, $ergebnis->abgerufeneSeiten);
        self::assertTrue($ergebnis->vollstaendig);
        self::assertNull($ergebnis->fehler);
    }

    public function testOhneTrefferIstDasErgebnisLeerUndVollstaendig(): void
    {
        $jobsuche = self::seiten(['suche-v6-leer.json']);

        $ergebnis = (new BaSuche($jobsuche, 10, 25))->suchen(BaAbfrage::deutschlandweit('xqzvbnmlkj', false));

        self::assertSame([], $ergebnis->anzeigen);
        self::assertSame(0, $ergebnis->maxErgebnisse);
        self::assertSame(1, $ergebnis->abgerufeneSeiten);
        self::assertTrue($ergebnis->vollstaendig);
    }

    public function testHoertAufSobaldAlleTrefferDaSind(): void
    {
        // 16 von 16 auf Seite 1: keine weitere Anfrage nötig
        $jobsuche = self::seiten(['suche-v6-normal.json', 'suche-v6-seite-hinter-ende.json']);

        $ergebnis = (new BaSuche($jobsuche, 10, 25))->suchen(new BaAbfrage('PHP', 'München', 25, false));

        self::assertCount(1, $jobsuche->pfade);
        self::assertTrue($ergebnis->vollstaendig);
    }

    public function testSeitenlimitMachtDasErgebnisUnvollstaendig(): void
    {
        $jobsuche = self::seiten(['suche-v6-ohne-datumsgrenze.json', 'suche-v6-ohne-datumsgrenze.json', 'suche-v6-ohne-datumsgrenze.json']);

        $ergebnis = (new BaSuche($jobsuche, 2, 25))->suchen(BaAbfrage::deutschlandweit('PHP', false));

        self::assertCount(2, $jobsuche->pfade);
        self::assertCount(50, $ergebnis->anzeigen);
        self::assertSame(83, $ergebnis->maxErgebnisse);
        self::assertFalse($ergebnis->vollstaendig);
        self::assertNull($ergebnis->fehler);
        self::assertSame('Seitenlimit von 2 Seiten erreicht (50 von 83 Anzeigen)', $ergebnis->unvollstaendigWeil());
    }

    public function testSeitenlimitLaesstSichProAufrufUeberschreiben(): void
    {
        $jobsuche = self::seiten(['suche-v6-ohne-datumsgrenze.json', 'suche-v6-ohne-datumsgrenze.json', 'suche-v6-ohne-datumsgrenze.json', 'suche-v6-seite-hinter-ende.json']);

        $ergebnis = (new BaSuche($jobsuche, 2, 25))->suchen(BaAbfrage::deutschlandweit('PHP', false), seitenlimit: 5);

        self::assertCount(4, $jobsuche->pfade);
        self::assertTrue($ergebnis->vollstaendig);
    }

    public function testSeitenlimitGenauAufDerLetztenSeiteIstVollstaendig(): void
    {
        $jobsuche = self::seiten(['suche-v6-normal.json']);

        $ergebnis = (new BaSuche($jobsuche, 1, 25))->suchen(new BaAbfrage('PHP', 'München', 25, false));

        self::assertTrue($ergebnis->vollstaendig);
    }

    public function testMehrAls10000AnzeigenSindNichtErreichbar(): void
    {
        // size=500: Seite 20 ist die letzte, die die BA noch liefert (page × size ≤ 10.000)
        $volleSeite = self::volleSeite(500, 25000);
        $jobsuche = new BaJobsucheAttrappe(static fn (): array => [200, $volleSeite, 'application/json']);

        $ergebnis = (new BaSuche($jobsuche, 100, 500))->suchen(BaAbfrage::deutschlandweit('Entwickler', false));

        self::assertCount(20, $jobsuche->pfade);
        self::assertCount(10000, $ergebnis->anzeigen);
        self::assertFalse($ergebnis->vollstaendig);
        self::assertSame('Die BA liefert höchstens 10.000 Anzeigen pro Abfrage (10000 von 25000 Anzeigen)', $ergebnis->unvollstaendigWeil());
    }

    public function testHttpFehlerErgibtUnvollstaendigMitFehlertext(): void
    {
        $jobsuche = new BaJobsucheAttrappe(static fn (): array => [400, self::fixture('fehler-size-zu-gross.json'), 'application/json']);

        $ergebnis = (new BaSuche($jobsuche, 10, 25))->suchen(BaAbfrage::deutschlandweit('PHP', false));

        self::assertSame([], $ergebnis->anzeigen);
        self::assertFalse($ergebnis->vollstaendig);
        self::assertSame('Seite 1: HTTP 400 (EINGABEN_UNVOLLSTAENDIG_ODER_FEHLERHAFT: size)', $ergebnis->fehler);
        self::assertSame($ergebnis->fehler, $ergebnis->unvollstaendigWeil());
    }

    public function testFehlerAufEinerSpaeterenSeiteBehaeltDieBisherigenAnzeigen(): void
    {
        $seiten = [
            [200, self::fixture('suche-v6-ohne-datumsgrenze.json'), 'application/json'],
            [403, ' ', 'text/plain'],
        ];
        $jobsuche = new BaJobsucheAttrappe(static function () use (&$seiten): array {
            return array_shift($seiten) ?? throw new \LogicException('Keine weitere Seite erwartet');
        });

        $ergebnis = (new BaSuche($jobsuche, 10, 25))->suchen(BaAbfrage::deutschlandweit('PHP', false));

        self::assertCount(25, $ergebnis->anzeigen);
        self::assertFalse($ergebnis->vollstaendig);
        self::assertSame('Seite 2: HTTP 403', $ergebnis->fehler);
    }

    public function testKaputteAntwortErgibtUnvollstaendig(): void
    {
        $jobsuche = new BaJobsucheAttrappe(static fn (): array => [200, '<html>Wartung</html>', 'text/html']);

        $ergebnis = (new BaSuche($jobsuche, 10, 25))->suchen(BaAbfrage::deutschlandweit('PHP', false));

        self::assertFalse($ergebnis->vollstaendig);
        self::assertSame('Seite 1: Antwort ist kein gültiges JSON', $ergebnis->fehler);
    }

    public function testErgebnislisteOhneListeErgibtUnvollstaendig(): void
    {
        $jobsuche = new BaJobsucheAttrappe(static fn (): array => [200, '{"maxErgebnisse":3,"ergebnisliste":"kaputt"}', 'application/json']);

        $ergebnis = (new BaSuche($jobsuche, 10, 25))->suchen(BaAbfrage::deutschlandweit('PHP', false));

        self::assertFalse($ergebnis->vollstaendig);
        self::assertSame('Seite 1: `ergebnisliste` ist keine Liste', $ergebnis->fehler);
    }

    public function testTimeoutErgibtUnvollstaendigStattAbsturz(): void
    {
        $jobsuche = new class implements BaJobsuche {
            public function suche(array $parameter, string $version = 'v6'): BaAntwort
            {
                throw new TimeoutException('Idle timeout reached for "https://rest.arbeitsagentur.de/…".');
            }

            public function details(string $referenznummer): BaAntwort
            {
                throw new \LogicException('nicht benutzt');
            }
        };

        $ergebnis = (new BaSuche($jobsuche, 10, 25))->suchen(BaAbfrage::deutschlandweit('PHP', false));

        self::assertSame([], $ergebnis->anzeigen);
        self::assertSame(0, $ergebnis->abgerufeneSeiten);
        self::assertFalse($ergebnis->vollstaendig);
        self::assertSame('Seite 1: Idle timeout reached for "https://rest.arbeitsagentur.de/…".', $ergebnis->fehler);
    }

    public function testSeitengroesseUndSeitenlimitWerdenGeprueft(): void
    {
        $jobsuche = self::seiten([]);

        foreach ([[0, 25], [10, 0], [10, 501]] as [$seitenlimit, $seitengroesse]) {
            try {
                new BaSuche($jobsuche, $seitenlimit, $seitengroesse);
                self::fail(\sprintf('Seitenlimit %d / Seitengröße %d hätte abgelehnt werden müssen', $seitenlimit, $seitengroesse));
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testLiestDieFacettenDerErstenSeite(): void
    {
        $jobsuche = self::seiten(['suche-v6-ohne-datumsgrenze.json', 'suche-v6-seite-hinter-ende.json']);

        $ergebnis = (new BaSuche($jobsuche, 10, 100))->suchen(new BaAbfrage('PHP', 'München', 25, false));

        self::assertSame([['wert' => '1', 'anzahl' => 1], ['wert' => '2', 'anzahl' => 75], ['wert' => '3', 'anzahl' => 7]], $ergebnis->facetten['befristung'] ?? null);
        self::assertCount(30, $ergebnis->facetten['berufsfeld'] ?? []);
        self::assertSame(['wert' => 'Informatik', 'anzahl' => 5], ($ergebnis->facetten['berufsfeld'] ?? [])[11] ?? null);
        self::assertSame(83, array_sum(array_column($ergebnis->facetten['berufsfeld'] ?? [], 'anzahl')));
    }

    public function testOhneFacettenSindDieFacettenLeer(): void
    {
        $jobsuche = new BaJobsucheAttrappe(static fn (): array => [200, '{"maxErgebnisse": 1, "facetten": {"befristung": {"counts": "kaputt"}}, "ergebnisliste": [{"referenznummer": "a"}]}', 'application/json']);

        $ergebnis = (new BaSuche($jobsuche, 10, 100))->suchen(BaAbfrage::deutschlandweit('PHP', false));

        self::assertSame([], $ergebnis->facetten);
    }

    public function testFilterKommenZuDenParameternDerAbfrage(): void
    {
        $jobsuche = self::seiten(['suche-v6-normal.json']);

        $ergebnis = (new BaSuche($jobsuche, 10, 25))->suchen(BaAbfrage::deutschlandweit('PHP', true), filter: ['befristung' => '2', 'berufsfeld' => 'Informatik']);

        self::assertSame(['v6/jobs?was=PHP&angebotsart=1&zeitarbeit=false&pav=false&befristung=2&berufsfeld=Informatik&page=1&size=25'], $jobsuche->pfade);
        self::assertSame(['befristung' => '2', 'berufsfeld' => 'Informatik'], $ergebnis->filter);
    }

    public function testSetztEinUnvollstaendigesErgebnisFort(): void
    {
        $jobsuche = self::seiten(['suche-v6-ohne-datumsgrenze.json', 'suche-v6-ohne-datumsgrenze.json', 'suche-v6-seite-hinter-ende.json']);
        $suche = new BaSuche($jobsuche, 10, 25);
        $erste = $suche->suchen(BaAbfrage::deutschlandweit('PHP', false), seitenlimit: 1, filter: ['befristung' => '2']);
        self::assertFalse($erste->vollstaendig);

        $ergebnis = $suche->fortsetzen($erste, 10);

        self::assertCount(3, $jobsuche->pfade);
        self::assertStringEndsWith('&befristung=2&page=2&size=25', $jobsuche->pfade[1]);
        self::assertStringEndsWith('&befristung=2&page=3&size=25', $jobsuche->pfade[2]);
        self::assertCount(50, $ergebnis->anzeigen);
        self::assertSame(3, $ergebnis->abgerufeneSeiten);
        self::assertSame(83, $ergebnis->maxErgebnisse);
        self::assertTrue($ergebnis->vollstaendig);
        self::assertSame($erste->facetten, $ergebnis->facetten);
        self::assertSame(['befristung' => '2'], $ergebnis->filter);
    }

    public function testEinVollstaendigesOderFehlerhaftesErgebnisWirdNichtFortgesetzt(): void
    {
        $jobsuche = self::seiten(['suche-v6-normal.json']);
        $suche = new BaSuche($jobsuche, 10, 25);
        $vollstaendig = $suche->suchen(BaAbfrage::deutschlandweit('PHP', false));
        $fehler = new BaSuchergebnis(BaAbfrage::deutschlandweit('PHP', false), [], null, 0, false, 'Seite 1: HTTP 500');

        self::assertSame($vollstaendig, $suche->fortsetzen($vollstaendig, 10));
        self::assertSame($fehler, $suche->fortsetzen($fehler, 10));
        self::assertCount(1, $jobsuche->pfade);
    }

    /**
     * Liefert die Fixtures der Reihe nach als Seiten 1, 2, 3 usw.
     *
     * @param list<string> $dateien
     */
    private static function seiten(array $dateien): BaJobsucheAttrappe
    {
        return new BaJobsucheAttrappe(static function (string $pfad) use ($dateien): array {
            if (1 !== preg_match('/[?&]page=(\d+)/', $pfad, $treffer)) {
                throw new \LogicException('Ohne page abgefragt: '.$pfad);
            }
            $datei = $dateien[(int) $treffer[1] - 1] ?? throw new \LogicException('Unerwartete Seite: '.$pfad);

            return [200, self::fixture($datei), 'application/json'];
        });
    }

    private static function fixture(string $datei): string
    {
        $inhalt = file_get_contents(self::FIXTURES.$datei);
        self::assertIsString($inhalt);

        return $inhalt;
    }

    private static function volleSeite(int $groesse, int $maxErgebnisse): string
    {
        $anzeigen = [];
        for ($i = 0; $i < $groesse; ++$i) {
            $anzeigen[] = ['referenznummer' => 'test-'.$i];
        }

        return json_encode(['maxErgebnisse' => $maxErgebnisse, 'ergebnisliste' => $anzeigen], \JSON_THROW_ON_ERROR);
    }
}
