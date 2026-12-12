<?php

declare(strict_types=1);

namespace App\Tests\Service\Ba;

use App\Entity\Anzeige;
use App\Entity\Jobsuchender;
use App\Entity\QuellenLauf;
use App\Entity\QuellenLaufArt;
use App\Entity\Suchprofil;
use App\Message\BaAbfrageSuchen;
use App\Repository\AbfrageAnzeigeRepository;
use App\Repository\AnzeigeRepository;
use App\Repository\QuellenLaufRepository;
use App\Service\Ba\BaAbfrage;
use App\Service\Ba\BaJobsuche;
use App\Service\Ba\BaLauf;
use App\Service\Suchprofil\SuchprofilAngaben;
use App\Tests\BaFixturesAttrappe;
use App\Tests\BaJobsucheAttrappe;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Wöchentlicher BA-Voll-Abgleich (Konzept § 4.3, § 4.4 Punkt 4): jede Abfrage ohne Datumsgrenze;
 * Anzeigen der Abfrage, die dabei fehlen, verschwinden, aber nur nach einem vollständigen Abgleich.
 */
final class BaVollAbgleichTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use JobsuchendeAnlegen;
    use TestzustandZuruecksetzen;

    private const string JETZT = '2026-11-28 03:00:00';

    /** Die sechs Anzeigen aus suche-v6-normal.json mit Details; die übrigen zehn liefern 404 und werden übersprungen */
    private const array SECHS = BaFixturesAttrappe::MIT_DETAILS;

    private Jobsuchender $jobsuchender;
    private BaJobsucheAttrappe $jobsuche;

    /** @var \Closure(string): array{int, string, ?string} */
    private \Closure $antworten;

    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime(new \DateTimeImmutable(self::JETZT));
        $this->antworten = BaFixturesAttrappe::antworten();
        // Die Antworten lassen sich im Test austauschen, obwohl der Container die Attrappe nur einmal bekommt.
        $this->jobsuche = new BaJobsucheAttrappe(fn (string $pfad): array => ($this->antworten)($pfad));
        $this->jobsuchender = $this->jobsuchendenAnlegen('anna@example.org');
    }

    public function testStartenLegtFuerJedeAbfrageEinenOffenenVollAbgleichOhneDatumsgrenzeAn(): void
    {
        $this->suchprofilAnlegen(['PHP', 'Symfony']);

        $auftraege = $this->baLauf()->starten(QuellenLaufArt::VollAbgleich);

        self::assertCount(2, $auftraege);
        $laeufe = $this->laeufe();
        self::assertSame(['„PHP“ in München (25 km)', '„Symfony“ in München (25 km)'], array_map(static fn (QuellenLauf $l): ?string => $l->getAbfrage(), $laeufe));
        foreach ($laeufe as $i => $lauf) {
            self::assertNull($auftraege[$i]->veroeffentlichtseit);
            self::assertSame($lauf->getId(), $auftraege[$i]->quellenLaufId);
            self::assertSame(QuellenLaufArt::VollAbgleich, $lauf->getArt());
            self::assertSame($auftraege[$i]->abfrage->schluessel(), $lauf->getAbfrageSchluessel());
            self::assertFalse($lauf->istBeendet());
        }
    }

    public function testDerVollAbgleichFragtOhneVeroeffentlichtseitAb(): void
    {
        $lauf = $this->offenerLauf(self::php(), QuellenLaufArt::VollAbgleich);

        $this->baLauf()->suchen(new BaAbfrageSuchen((int) $lauf->getId(), self::php(), null));

        self::assertSame(['v6/jobs?was=PHP&wo=M%C3%BCnchen&umkreis=25&angebotsart=1&page=1&size=100'], $this->jobsuche->pfade);
    }

    public function testFehlendeAnzeigenDerAbfrageVerschwindenNachEinemVollstaendigenAbgleich(): void
    {
        $this->regulaererLauf(self::php(), '2026-11-20 10:00:00');
        $this->antworten = BaFixturesAttrappe::antworten(['PHP' => BaFixturesAttrappe::sucheMit(\array_slice(self::SECHS, 0, 4))]);

        $lauf = $this->vollAbgleich(self::php());

        self::assertSame([4, 0, 4, true, null, 2], self::zahlen($lauf));
        $anzeigen = $this->anzeigen();
        foreach (\array_slice(self::SECHS, 0, 4) as $nummer) {
            self::assertTrue($anzeigen[$nummer]->istAktiv(), $nummer);
            self::assertEquals(new \DateTimeImmutable(self::JETZT), $anzeigen[$nummer]->getZuletztGesehen(), $nummer);
            self::assertNull($anzeigen[$nummer]->getStelle()->getNichtMehrAusgeschriebenSeit(), $nummer);
        }
        foreach (\array_slice(self::SECHS, 4) as $nummer) {
            self::assertEquals(new \DateTimeImmutable(self::JETZT), $anzeigen[$nummer]->getVerschwundenSeit(), $nummer);
            // Jede der sechs Anzeigen hat ihre eigene Stelle (verschiedene Firmen)
            self::assertEquals(new \DateTimeImmutable(self::JETZT), $anzeigen[$nummer]->getStelle()->getNichtMehrAusgeschriebenSeit(), $nummer);
        }
    }

    public function testNeueAnzeigenLaufenWieImRegulaerenLaufDurchDetailsUndZuordnung(): void
    {
        $lauf = $this->vollAbgleich(self::php());

        // 16 gefunden, 6 mit Details neu zugeordnet, 10 übersprungen (Details 404)
        self::assertSame([16, 6, 0, true, null, 0], self::zahlen($lauf));
        $details = array_filter($this->jobsuche->pfade, static fn (string $pfad): bool => str_starts_with($pfad, 'v4/jobdetails/'));
        self::assertCount(16, $details);
        $anzeigen = $this->anzeigen();
        self::assertEqualsCanonicalizing(self::SECHS, array_keys($anzeigen));
        foreach ($anzeigen as $anzeige) {
            self::assertArrayHasKey('details', $anzeige->getRohdaten());
        }
    }

    /**
     * Jede Seite liefert dieselben vier Anzeigen, die BA meldet aber 50.000 Treffer: Das Blättern endet,
     * bevor alle Anzeigen da sind. Dann darf nichts verschwinden.
     */
    public function testErreichtDerVollAbgleichDasSeitenlimitWirdNichtsMarkiert(): void
    {
        $this->regulaererLauf(self::php(), '2026-11-20 10:00:00');
        $this->antworten = BaFixturesAttrappe::antworten(['PHP' => BaFixturesAttrappe::sucheMit(\array_slice(self::SECHS, 0, 4), 50000)]);
        $this->jobsuche->pfade = [];

        $lauf = $this->vollAbgleich(self::php());

        self::assertFalse($lauf->istVollstaendig());
        self::assertNull($lauf->getFehler());
        self::assertSame(0, $lauf->getVerschwunden());
        foreach ($this->anzeigen() as $nummer => $anzeige) {
            self::assertTrue($anzeige->istAktiv(), $nummer);
        }
        // Der Voll-Abgleich blättert weiter als der reguläre Lauf (BA_SEITENLIMIT=10): bis zur 10.000er-Grenze
        $suchen = array_filter($this->jobsuche->pfade, static fn (string $pfad): bool => str_starts_with($pfad, 'v6/jobs'));
        self::assertCount(100, $suchen);
    }

    /**
     * „PHP“ meldet 12.000 Treffer und wird nach `befristung` aufgeteilt. Die Anzeigen der Teilabfragen
     * gehören zur ursprünglichen Abfrage: Sie werden unter ihrem Schlüssel gemerkt, und was fehlt, verschwindet.
     */
    public function testAnzeigenAusTeilabfragenGehoerenZurUrspruenglichenAbfrage(): void
    {
        $this->regulaererLauf(self::php(), '2026-11-20 10:00:00');
        $this->antworten = self::aufgeteilt(
            ['1' => 6000, '2' => 6000],
            ['1' => [\array_slice(self::SECHS, 0, 3), 6000], '2' => [\array_slice(self::SECHS, 3, 2), 6000]],
        );

        $lauf = $this->vollAbgleich(self::php());

        self::assertSame([5, 0, 5, true, null, 1], self::zahlen($lauf));
        self::assertSame(2, $lauf->getTeilabfragen());
        self::assertSame(self::php()->schluessel(), $lauf->getAbfrageSchluessel());
        $anzeigen = $this->anzeigen();
        self::assertFalse($anzeigen[self::SECHS[5]]->istAktiv());
        foreach (\array_slice(self::SECHS, 0, 5) as $nummer) {
            self::assertTrue($anzeigen[$nummer]->istAktiv(), $nummer);
        }
        $schluessel = array_unique(array_map(
            static fn ($zuordnung): string => $zuordnung->getAbfrageSchluessel(),
            self::getContainer()->get(AbfrageAnzeigeRepository::class)->findAll(),
        ));
        self::assertSame([self::php()->schluessel()], array_values($schluessel));
    }

    public function testDecktDieAufteilungNichtAlleTrefferAbVerschwindetNichts(): void
    {
        $this->regulaererLauf(self::php(), '2026-11-20 10:00:00');
        // Die Facette verspricht 12.000, die Teilabfragen melden zusammen nur 11.999
        $this->antworten = self::aufgeteilt(
            ['1' => 6000, '2' => 6000],
            ['1' => [\array_slice(self::SECHS, 0, 3), 6000], '2' => [\array_slice(self::SECHS, 3, 2), 5999]],
        );

        $lauf = $this->vollAbgleich(self::php());

        self::assertSame([5, 0, 5, false, null, 0], self::zahlen($lauf));
        self::assertSame(2, $lauf->getTeilabfragen());
        foreach ($this->anzeigen() as $nummer => $anzeige) {
            self::assertTrue($anzeige->istAktiv(), $nummer);
        }
    }

    public function testDerRegulaereLaufTeiltNichtAuf(): void
    {
        $this->antworten = self::aufgeteilt(['1' => 6000, '2' => 6000], ['1' => [[], 6000], '2' => [[], 6000]]);
        $this->jobsuche->pfade = [];

        $lauf = $this->regulaererLauf(self::php(), self::JETZT);

        self::assertSame(0, $lauf->getTeilabfragen());
        self::assertSame([], array_filter($this->jobsuche->pfade, static fn (string $pfad): bool => str_contains($pfad, 'befristung=')));
    }

    public function testNachEinemFehlerDerSucheWirdNichtsMarkiert(): void
    {
        $this->regulaererLauf(self::php(), '2026-11-20 10:00:00');
        // Seite 1 liefert vier von 200 Anzeigen, Seite 2 scheitert
        $seite1 = BaFixturesAttrappe::sucheMit(\array_slice(self::SECHS, 0, 4), 200);
        $this->antworten = static function (string $pfad) use ($seite1): array {
            if (str_starts_with($pfad, 'v6/jobs')) {
                return str_contains($pfad, '&page=1&') ? $seite1 : [500, 'Interner Fehler', 'text/plain'];
            }

            return BaFixturesAttrappe::antworten()($pfad);
        };

        $lauf = $this->vollAbgleich(self::php());

        self::assertSame([4, 0, 4, false, 'Seite 2: HTTP 500', 0], self::zahlen($lauf));
        foreach ($this->anzeigen() as $nummer => $anzeige) {
            self::assertTrue($anzeige->istAktiv(), $nummer);
        }
    }

    /**
     * Die Anzeigen gehören nur zu „Symfony“. Der Abgleich der Abfrage „PHP“ findet sie nicht, lässt sie aber
     * auch nicht verschwinden: Das entscheidet der Abgleich von „Symfony“ oder, wenn „Symfony“ nicht mehr läuft,
     * der Abschluss des Voll-Abgleichs (BaVollAbgleichAbschlussTest).
     */
    public function testAnzeigenAndererAbfragenBleibenUnberuehrt(): void
    {
        $this->antworten = BaFixturesAttrappe::antworten(['Symfony' => 'suche-v6-normal.json']);
        $this->regulaererLauf(self::symfony(), '2026-11-20 10:00:00');
        $this->antworten = BaFixturesAttrappe::antworten(['PHP' => 'suche-v6-leer.json']);

        $lauf = $this->vollAbgleich(self::php());

        self::assertSame([0, 0, 0, true, null, 0], self::zahlen($lauf));
        self::assertCount(6, $this->anzeigen());
        foreach ($this->anzeigen() as $nummer => $anzeige) {
            self::assertTrue($anzeige->istAktiv(), $nummer);
        }
    }

    /**
     * Eine andere Abfrage (oder ein regulärer Lauf) hat die Anzeige gesehen, nachdem der Voll-Abgleich
     * begonnen hat: Es gibt sie also noch, auch wenn diese Abfrage sie nicht mehr findet.
     */
    public function testEineSeitBeginnDesAbgleichsGeseheneAnzeigeVerschwindetNicht(): void
    {
        $this->regulaererLauf(self::php(), '2026-11-20 10:00:00');
        $vollAbgleich = $this->offenerLauf(self::php(), QuellenLaufArt::VollAbgleich, self::JETZT);
        // Kurz nach dem Start sieht ein Lauf von „Symfony“ die fünfte Anzeige
        $this->antworten = BaFixturesAttrappe::antworten(['Symfony' => BaFixturesAttrappe::sucheMit([self::SECHS[4]])]);
        $this->regulaererLauf(self::symfony(), '2026-11-28 03:02:00');
        // Der Voll-Abgleich von „PHP“ findet nur die ersten vier
        $this->antworten = BaFixturesAttrappe::antworten(['PHP' => BaFixturesAttrappe::sucheMit(\array_slice(self::SECHS, 0, 4))]);
        self::mockTime(new \DateTimeImmutable('2026-11-28 03:05:00'));
        $baLauf = $this->baLauf();

        $baLauf->zuordnen($baLauf->suchen(new BaAbfrageSuchen((int) $vollAbgleich->getId(), self::php(), null)) ?? self::fail());

        self::assertSame(1, $this->lauf((int) $vollAbgleich->getId())->getVerschwunden());
        $anzeigen = $this->anzeigen();
        self::assertTrue($anzeigen[self::SECHS[4]]->istAktiv());
        self::assertFalse($anzeigen[self::SECHS[5]]->istAktiv());
    }

    public function testSchonVerschwundeneAnzeigenZaehlenNichtNochEinmal(): void
    {
        $this->regulaererLauf(self::php(), '2026-11-13 10:00:00');
        $this->antworten = BaFixturesAttrappe::antworten(['PHP' => BaFixturesAttrappe::sucheMit(\array_slice(self::SECHS, 0, 4))]);
        self::assertSame(2, $this->vollAbgleich(self::php(), '2026-11-21 03:00:00')->getVerschwunden());

        $lauf = $this->vollAbgleich(self::php());

        self::assertSame(0, $lauf->getVerschwunden());
        foreach (\array_slice(self::SECHS, 4) as $nummer) {
            self::assertEquals(new \DateTimeImmutable('2026-11-21 03:00:00'), $this->anzeigen()[$nummer]->getVerschwundenSeit(), $nummer);
        }
    }

    public function testEineWiederGefundeneAnzeigeIstWiederAktiv(): void
    {
        $this->regulaererLauf(self::php(), '2026-11-13 10:00:00');
        $this->antworten = BaFixturesAttrappe::antworten(['PHP' => BaFixturesAttrappe::sucheMit(\array_slice(self::SECHS, 0, 4))]);
        $this->vollAbgleich(self::php(), '2026-11-21 03:00:00');
        $this->antworten = BaFixturesAttrappe::antworten(['PHP' => BaFixturesAttrappe::sucheMit(self::SECHS)]);

        $lauf = $this->vollAbgleich(self::php());

        self::assertSame([6, 0, 6, true, null, 0], self::zahlen($lauf));
        foreach ($this->anzeigen() as $nummer => $anzeige) {
            self::assertTrue($anzeige->istAktiv(), $nummer);
            self::assertNull($anzeige->getStelle()->getNichtMehrAusgeschriebenSeit(), $nummer);
        }
    }

    public function testDerRegulaereLaufLaesstNieEtwasVerschwinden(): void
    {
        $this->regulaererLauf(self::php(), '2026-11-20 10:00:00');
        $this->antworten = BaFixturesAttrappe::antworten(['PHP' => BaFixturesAttrappe::sucheMit(\array_slice(self::SECHS, 0, 4))]);

        $lauf = $this->regulaererLauf(self::php(), self::JETZT);

        self::assertSame([4, 0, 4, true, null, 0], self::zahlen($lauf));
        foreach ($this->anzeigen() as $nummer => $anzeige) {
            self::assertTrue($anzeige->istAktiv(), $nummer);
        }
    }

    /**
     * Welche Anzeigen zu welcher Abfrage gehören, merken sich reguläre Läufe und Voll-Abgleich,
     * mit dem ersten und letzten Fund.
     */
    public function testDieLaeufeMerkenSichDieAnzeigenJederAbfrage(): void
    {
        $this->regulaererLauf(self::php(), '2026-11-20 10:00:00');
        $this->antworten = BaFixturesAttrappe::antworten([
            'PHP' => BaFixturesAttrappe::sucheMit(\array_slice(self::SECHS, 0, 4)),
            'Symfony' => BaFixturesAttrappe::sucheMit([self::SECHS[0]]),
        ]);
        $this->regulaererLauf(self::symfony(), '2026-11-21 10:00:00');

        $this->vollAbgleich(self::php());

        $zuordnungen = [];
        foreach (self::getContainer()->get(AbfrageAnzeigeRepository::class)->findAll() as $zuordnung) {
            $zuordnungen[] = [
                $zuordnung->getAbfrageSchluessel(),
                $zuordnung->getAnzeige()->getExterneId(),
                $zuordnung->getErstmalsGefunden()->format('Y-m-d H:i'),
                $zuordnung->getZuletztGefunden()->format('Y-m-d H:i'),
            ];
        }
        $erwartet = [];
        foreach (self::SECHS as $i => $nummer) {
            $erwartet[] = [self::php()->schluessel(), $nummer, '2026-11-20 10:00', $i < 4 ? '2026-11-28 03:00' : '2026-11-20 10:00'];
        }
        $erwartet[] = [self::symfony()->schluessel(), self::SECHS[0], '2026-11-21 10:00', '2026-11-21 10:00'];
        self::assertEqualsCanonicalizing($erwartet, $zuordnungen);
    }

    public function testZuordnungenVerschwindenMitIhrerAnzeige(): void
    {
        $this->regulaererLauf(self::php(), '2026-11-20 10:00:00');
        $em = self::getContainer()->get(EntityManagerInterface::class);

        $em->getConnection()->executeStatement('DELETE FROM anzeige WHERE externe_id = ?', [self::SECHS[1]]);

        self::assertCount(5, self::getContainer()->get(AbfrageAnzeigeRepository::class)->findAll());
    }

    private static function php(): BaAbfrage
    {
        return new BaAbfrage('PHP', 'München', 25, false);
    }

    private static function symfony(): BaAbfrage
    {
        return new BaAbfrage('Symfony', 'München', 25, false);
    }

    /**
     * Ersetzt die BA-Jobsuche durch $this->jobsuche, bevor der Container sie das erste Mal baut.
     */
    private function baLauf(): BaLauf
    {
        $container = self::getContainer();
        if (!$container->initialized(BaJobsuche::class)) {
            $container->set(BaJobsuche::class, $this->jobsuche);
        }

        return $container->get(BaLauf::class);
    }

    private function regulaererLauf(BaAbfrage $abfrage, string $zeit): QuellenLauf
    {
        return $this->durchlaufen($abfrage, QuellenLaufArt::Regulaer, $zeit, 14);
    }

    private function vollAbgleich(BaAbfrage $abfrage, string $zeit = self::JETZT): QuellenLauf
    {
        return $this->durchlaufen($abfrage, QuellenLaufArt::VollAbgleich, $zeit, null);
    }

    /**
     * Ein Lauf einer Abfrage wie im Worker: Lauf anlegen, suchen, zuordnen; zu $zeit.
     */
    private function durchlaufen(BaAbfrage $abfrage, QuellenLaufArt $art, string $zeit, ?int $veroeffentlichtseit): QuellenLauf
    {
        self::mockTime(new \DateTimeImmutable($zeit));
        $lauf = $this->offenerLauf($abfrage, $art, $zeit);
        $baLauf = $this->baLauf();

        $baLauf->zuordnen($baLauf->suchen(new BaAbfrageSuchen((int) $lauf->getId(), $abfrage, $veroeffentlichtseit)) ?? self::fail('Lauf nicht offen'));

        $lauf = $this->lauf((int) $lauf->getId());
        self::assertTrue($lauf->istBeendet());
        self::assertSame($art, $lauf->getArt());

        return $lauf;
    }

    private function offenerLauf(BaAbfrage $abfrage, QuellenLaufArt $art, string $gestartet = self::JETZT): QuellenLauf
    {
        $lauf = new QuellenLauf('ba', $art, $abfrage->bezeichnung(), new \DateTimeImmutable($gestartet), $abfrage->schluessel());
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist($lauf);
        $em->flush();

        return $lauf;
    }

    /**
     * @param list<string> $keywords
     */
    private function suchprofilAnlegen(array $keywords): void
    {
        $am = new \DateTimeImmutable(self::JETZT);
        $angaben = new SuchprofilAngaben();
        $angaben->name = implode(', ', $keywords);
        $angaben->keywords = $keywords;
        $angaben->umkreisKm = 25;
        $suchprofil = new Suchprofil($this->jobsuchender, $am);
        $suchprofil->aendern($angaben, $am);
        $this->jobsuchender->setWohnort('München', 48.137, 11.575);

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist($suchprofil);
        $em->flush();
    }

    private function lauf(int $id): QuellenLauf
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();

        return $em->find(QuellenLauf::class, $id) ?? self::fail('Lauf fehlt');
    }

    /**
     * @return list<QuellenLauf>
     */
    private function laeufe(): array
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        return self::getContainer()->get(QuellenLaufRepository::class)->findBy([], ['id' => 'ASC']);
    }

    /**
     * @return array<string, Anzeige> nach Referenznummer
     */
    private function anzeigen(): array
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $anzeigen = [];
        foreach (self::getContainer()->get(AnzeigeRepository::class)->findAll() as $anzeige) {
            $anzeigen[$anzeige->getExterneId()] = $anzeige;
        }

        return $anzeigen;
    }

    /**
     * BA, bei der die Abfrage ohne Filter mehr als 10.000 Treffer meldet (Summe der Facette `befristung`)
     * und auf Seite 1 die sechs Anzeigen liefert; jede Teilabfrage `befristung=<wert>` liefert ihre Anzeigen
     * mit eigener Trefferzahl. Weitere Seiten sind leer (mit derselben Trefferzahl), Details wie in den Fixtures.
     *
     * @param array<int|string, int>                      $facette Wert → Zählung der Facette `befristung`
     * @param array<int|string, array{list<string>, int}> $teile   Wert → Referenznummern und Trefferzahl der Teilabfrage
     *
     * @return \Closure(string): array{int, string, ?string}
     */
    private static function aufgeteilt(array $facette, array $teile): \Closure
    {
        return static function (string $pfad) use ($facette, $teile): array {
            if (!str_starts_with($pfad, 'v6/jobs')) {
                return BaFixturesAttrappe::antworten()($pfad);
            }
            parse_str((string) parse_url($pfad, \PHP_URL_QUERY), $parameter);
            $ersteSeite = '1' === ($parameter['page'] ?? null);
            $wert = $parameter['befristung'] ?? null;
            if (\is_string($wert)) {
                [$nummern, $maxErgebnisse] = $teile[$wert] ?? throw new \LogicException('Unerwartete Teilabfrage: '.$pfad);

                // Wie bei der BA: Hinter dem Ende fehlt die ergebnisliste, die Trefferzahl bleibt.
                return BaFixturesAttrappe::sucheMit($ersteSeite ? $nummern : [], $maxErgebnisse);
            }
            if (!$ersteSeite) {
                return BaFixturesAttrappe::sucheMit([], array_sum($facette));
            }
            [, $inhalt] = BaFixturesAttrappe::sucheMit(self::SECHS, array_sum($facette));
            $daten = json_decode($inhalt, true, flags: \JSON_THROW_ON_ERROR);
            \assert(\is_array($daten));
            $daten['facetten'] = ['befristung' => ['counts' => $facette, 'maxCount' => array_sum($facette)]];

            return [200, json_encode($daten, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE), 'application/json'];
        };
    }

    /**
     * @return array{int, int, int, bool, ?string, int}
     */
    private static function zahlen(QuellenLauf $lauf): array
    {
        return [$lauf->getAbgerufen(), $lauf->getNeu(), $lauf->getAktualisiert(), $lauf->istVollstaendig(), $lauf->getFehler(), $lauf->getVerschwunden()];
    }
}
