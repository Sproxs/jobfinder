<?php

declare(strict_types=1);

namespace App\Tests\Service\Ba;

use App\Entity\Anzeige;
use App\Entity\Jobsuchender;
use App\Entity\QuellenLauf;
use App\Entity\QuellenLaufArt;
use App\Entity\Stelle;
use App\Entity\Suchprofil;
use App\Repository\AnzeigeRepository;
use App\Repository\QuellenLaufRepository;
use App\Service\Ba\BaAbfragen;
use App\Service\Ba\BaJobsuche;
use App\Service\Ba\BaLauf;
use App\Service\Ba\BaVollAbgleichAbschluss;
use App\Service\Suchprofil\SuchprofilAngaben;
use App\Service\Zuordnung\VerschwundeneAnzeigen;
use App\Tests\BaFixturesAttrappe;
use App\Tests\BaJobsucheAttrappe;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LogLevel;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\ErrorHandler\BufferingLogger;

/**
 * Abschluss des BA-Voll-Abgleichs (Konzept § 4.3, #159): Anzeigen, deren Abfragen alle nicht mehr laufen,
 * gelten nach einem vollständigen Voll-Abgleich als verschwunden.
 */
final class BaVollAbgleichAbschlussTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use JobsuchendeAnlegen;
    use TestzustandZuruecksetzen;

    private const string FRUEHER = '2026-11-20 10:00:00';
    private const string JETZT = '2026-11-28 03:00:00';

    /** Die sechs Anzeigen aus suche-v6-normal.json mit Details */
    private const array SECHS = BaFixturesAttrappe::MIT_DETAILS;

    private Jobsuchender $jobsuchender;
    private BaJobsucheAttrappe $jobsuche;

    /** @var \Closure(string): array{int, string, ?string} */
    private \Closure $antworten;

    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime(new \DateTimeImmutable(self::FRUEHER));
        $this->antworten = BaFixturesAttrappe::antworten();
        $this->jobsuche = new BaJobsucheAttrappe(fn (string $pfad): array => ($this->antworten)($pfad));
        self::getContainer()->set(BaJobsuche::class, $this->jobsuche);
        $this->jobsuchender = $this->jobsuchendenAnlegen('anna@example.org');
        $this->jobsuchender->setWohnort('München', 48.137, 11.575);
    }

    public function testNachDemLoeschenDesSuchprofilsVerschwindenSeineAnzeigen(): void
    {
        $symfony = $this->suchprofilAnlegen(['Symfony']);
        $this->suchprofilAnlegen(['PHP']);
        $this->antworten = BaFixturesAttrappe::antworten(['Symfony' => 'suche-v6-normal.json', 'PHP' => 'suche-v6-leer.json']);
        $this->lauf(QuellenLaufArt::Regulaer, self::FRUEHER);
        $em = $this->em();
        $em->remove($symfony);
        $em->flush();

        $verschwunden = $this->lauf(QuellenLaufArt::VollAbgleich, self::JETZT);

        self::assertSame(6, $verschwunden);
        $anzeigen = $this->anzeigen();
        self::assertCount(6, $anzeigen);
        foreach ($anzeigen as $nummer => $anzeige) {
            self::assertEquals(new \DateTimeImmutable(self::JETZT), $anzeige->getVerschwundenSeit(), $nummer);
            // Keine andere aktive Anzeige hält die Stelle: nicht mehr ausgeschrieben
            self::assertEquals(new \DateTimeImmutable(self::JETZT), $anzeige->getStelle()->getNichtMehrAusgeschriebenSeit(), $nummer);
        }
        // Die Zahl steht nicht im QuellenLauf der noch laufenden Abfrage „PHP“
        $laeufe = self::getContainer()->get(QuellenLaufRepository::class)->findBy(['art' => QuellenLaufArt::VollAbgleich]);
        self::assertCount(1, $laeufe);
        self::assertSame(0, $laeufe[0]->getVerschwunden());
        self::assertTrue($laeufe[0]->istVollstaendig());
    }

    public function testNachDemAendernDesSuchprofilsVerschwindenDieAnzeigenDerAltenAbfrage(): void
    {
        $suchprofil = $this->suchprofilAnlegen(['Symfony']);
        $this->antworten = BaFixturesAttrappe::antworten(['Symfony' => 'suche-v6-normal.json', 'PHP' => 'suche-v6-leer.json']);
        $this->lauf(QuellenLaufArt::Regulaer, self::FRUEHER);
        $suchprofil->aendern(self::angaben(['PHP']), new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();

        $verschwunden = $this->lauf(QuellenLaufArt::VollAbgleich, self::JETZT);

        self::assertSame(6, $verschwunden);
        foreach ($this->anzeigen() as $nummer => $anzeige) {
            self::assertFalse($anzeige->istAktiv(), $nummer);
        }
    }

    /**
     * Ohne ein einziges aktives Suchprofil gibt es keine Abfrage und keinen QuellenLauf; die Regel greift trotzdem.
     */
    public function testNachDemDeaktivierenDesEinzigenSuchprofilsVerschwindenSeineAnzeigen(): void
    {
        $suchprofil = $this->suchprofilAnlegen(['PHP']);
        $this->lauf(QuellenLaufArt::Regulaer, self::FRUEHER);
        $suchprofil->aktivSetzen(false, new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();

        $verschwunden = $this->lauf(QuellenLaufArt::VollAbgleich, self::JETZT);

        self::assertSame(6, $verschwunden);
        self::assertSame([], self::getContainer()->get(QuellenLaufRepository::class)->findBy(['art' => QuellenLaufArt::VollAbgleich]));
        foreach ($this->anzeigen() as $nummer => $anzeige) {
            self::assertFalse($anzeige->istAktiv(), $nummer);
            self::assertNotNull($anzeige->getStelle()->getNichtMehrAusgeschriebenSeit(), $nummer);
        }
    }

    public function testNachDemDeaktivierenNebenEinemAktivenSuchprofilVerschwindenSeineAnzeigen(): void
    {
        $symfony = $this->suchprofilAnlegen(['Symfony']);
        $this->suchprofilAnlegen(['PHP']);
        $this->antworten = BaFixturesAttrappe::antworten(['Symfony' => 'suche-v6-normal.json', 'PHP' => 'suche-v6-leer.json']);
        $this->lauf(QuellenLaufArt::Regulaer, self::FRUEHER);
        $symfony->aktivSetzen(false, new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();

        self::assertSame(6, $this->lauf(QuellenLaufArt::VollAbgleich, self::JETZT));
    }

    /**
     * Anzeigen, die zu gar keiner Abfrage gehören (z. B. weil ihre Einträge in `abfrage_anzeige` mit einem
     * Konto gelöscht wurden, Konzept § 8), haben ebenfalls keine laufende Abfrage.
     */
    public function testEineBaAnzeigeOhneAbfrageVerschwindet(): void
    {
        $this->suchprofilAnlegen(['PHP']);
        $this->antworten = BaFixturesAttrappe::antworten(['PHP' => 'suche-v6-leer.json']);
        $this->anzeigeAnlegen('ba', 'OHNE-ABFRAGE');

        self::assertSame(1, $this->lauf(QuellenLaufArt::VollAbgleich, self::JETZT));
        self::assertFalse($this->anzeigen()['OHNE-ABFRAGE']->istAktiv());
    }

    /**
     * Die Anzeigen gehören zur gelöschten Abfrage „Symfony“ und zur laufenden Abfrage „PHP“: Es gilt die
     * bisherige Regel. Der vollständige Abgleich von „PHP“ liefert vier der sechs, nur die zwei fehlenden
     * verschwinden, gezählt im QuellenLauf von „PHP“.
     */
    public function testGehoertDieAnzeigeNochZuEinerLaufendenAbfrageGiltDieBisherigeRegel(): void
    {
        $symfony = $this->suchprofilAnlegen(['Symfony']);
        $this->suchprofilAnlegen(['PHP']);
        $this->antworten = BaFixturesAttrappe::antworten(['Symfony' => 'suche-v6-normal.json', 'PHP' => 'suche-v6-normal.json']);
        $this->lauf(QuellenLaufArt::Regulaer, self::FRUEHER);
        $em = $this->em();
        $em->remove($symfony);
        $em->flush();
        $this->antworten = BaFixturesAttrappe::antworten(['PHP' => BaFixturesAttrappe::sucheMit(\array_slice(self::SECHS, 0, 4))]);

        $verschwunden = $this->lauf(QuellenLaufArt::VollAbgleich, self::JETZT);

        self::assertSame(0, $verschwunden);
        $laeufe = self::getContainer()->get(QuellenLaufRepository::class)->findBy(['art' => QuellenLaufArt::VollAbgleich]);
        self::assertCount(1, $laeufe);
        self::assertSame(2, $laeufe[0]->getVerschwunden());
        $anzeigen = $this->anzeigen();
        foreach (self::SECHS as $i => $nummer) {
            self::assertSame($i < 4, $anzeigen[$nummer]->istAktiv(), $nummer);
        }
    }

    /**
     * Die laufende Abfrage „PHP“ erreicht das Seitenlimit: Ihre eigenen Anzeigen bleiben (bisherige Regel),
     * und auch die Anzeigen der gelöschten Abfrage „Symfony“ verschwinden nicht.
     */
    public function testNachEinemUnvollstaendigenVollAbgleichVerschwindetNichts(): void
    {
        $symfony = $this->suchprofilAnlegen(['Symfony']);
        $this->suchprofilAnlegen(['PHP']);
        $this->antworten = BaFixturesAttrappe::antworten(['Symfony' => 'suche-v6-normal.json', 'PHP' => 'suche-v6-leer.json']);
        $this->lauf(QuellenLaufArt::Regulaer, self::FRUEHER);
        $em = $this->em();
        $em->remove($symfony);
        $em->flush();
        // Die BA meldet 50.000 Treffer, jede Seite liefert dieselbe eine Anzeige: Das Seitenlimit wird erreicht.
        $this->antworten = BaFixturesAttrappe::antworten(['PHP' => BaFixturesAttrappe::sucheMit([self::SECHS[0]], 50000)]);

        $verschwunden = $this->lauf(QuellenLaufArt::VollAbgleich, self::JETZT);

        self::assertNull($verschwunden);
        $laeufe = self::getContainer()->get(QuellenLaufRepository::class)->findBy(['art' => QuellenLaufArt::VollAbgleich]);
        self::assertCount(1, $laeufe);
        self::assertTrue($laeufe[0]->istBeendet());
        self::assertFalse($laeufe[0]->istVollstaendig());
        foreach ($this->anzeigen() as $nummer => $anzeige) {
            self::assertTrue($anzeige->istAktiv(), $nummer);
        }
    }

    public function testNachEinemFehlerBeiEinerAbfrageVerschwindetNichts(): void
    {
        $symfony = $this->suchprofilAnlegen(['Symfony']);
        $this->suchprofilAnlegen(['PHP', 'Kaputt']);
        $this->antworten = BaFixturesAttrappe::antworten(['Symfony' => 'suche-v6-normal.json', 'PHP' => 'suche-v6-leer.json', 'Kaputt' => 'suche-v6-leer.json']);
        $this->lauf(QuellenLaufArt::Regulaer, self::FRUEHER);
        $em = $this->em();
        $em->remove($symfony);
        $em->flush();
        $this->antworten = BaFixturesAttrappe::antworten(['PHP' => 'suche-v6-leer.json', 'Kaputt' => [500, 'Interner Fehler', 'text/plain']]);

        $verschwunden = $this->lauf(QuellenLaufArt::VollAbgleich, self::JETZT);

        self::assertNull($verschwunden);
        $laeufe = self::getContainer()->get(QuellenLaufRepository::class)->findBy(['art' => QuellenLaufArt::VollAbgleich], ['id' => 'ASC']);
        self::assertSame([true, false], array_map(static fn (QuellenLauf $lauf): bool => $lauf->istVollstaendig(), $laeufe));
        self::assertNotNull($laeufe[1]->getFehler());
        foreach ($this->anzeigen() as $nummer => $anzeige) {
            self::assertTrue($anzeige->istAktiv(), $nummer);
        }
    }

    /**
     * Im Worker ist die Zeile im Log der einzige Hinweis, dass die Regel wegen eines unvollständigen
     * Voll-Abgleichs nicht angewendet wurde.
     */
    public function testEinUnvollstaendigerVollAbgleichStehtImLog(): void
    {
        $this->suchprofilAnlegen(['PHP', 'Kaputt']);
        $this->antworten = BaFixturesAttrappe::antworten(['PHP' => 'suche-v6-leer.json', 'Kaputt' => [500, 'Interner Fehler', 'text/plain']]);
        $this->anzeigeAnlegen('ba', 'OHNE-ABFRAGE');
        $logger = new BufferingLogger();
        $container = self::getContainer();
        $abschluss = new BaVollAbgleichAbschluss(
            $container->get(BaAbfragen::class),
            $container->get(QuellenLaufRepository::class),
            $container->get(AnzeigeRepository::class),
            $container->get(VerschwundeneAnzeigen::class),
            $container->get(ClockInterface::class),
            $logger,
        );
        self::mockTime(new \DateTimeImmutable(self::JETZT));
        $baLauf = $container->get(BaLauf::class);
        [$erster, $zweiter] = $baLauf->starten(QuellenLaufArt::VollAbgleich);

        // Solange eine Abfrage offen ist, steht noch nichts fest: kein Eintrag
        $baLauf->zuordnen($baLauf->suchen($erster) ?? self::fail());
        self::assertNull($abschluss->nachLauf($erster->quellenLaufId));
        $vorher = $logger->cleanLogs();
        self::assertSame([], $vorher);

        $baLauf->zuordnen($baLauf->suchen($zweiter) ?? self::fail());
        self::assertNull($abschluss->nachLauf($zweiter->quellenLaufId));

        $logs = $logger->cleanLogs();
        self::assertCount(1, $logs);
        self::assertIsArray($logs[0]);
        [$level, $nachricht, $kontext] = $logs[0];
        self::assertSame(LogLevel::INFO, $level);
        self::assertIsString($nachricht);
        self::assertStringStartsWith('BA-Voll-Abgleich unvollständig', $nachricht);
        self::assertSame(['unvollstaendig' => 1, 'abfragen' => 2], $kontext);
        self::assertTrue($this->anzeigen()['OHNE-ABFRAGE']->istAktiv());
    }

    /**
     * Solange eine Abfrage des Voll-Abgleichs noch offen ist, steht nicht fest, ob er vollständig wird.
     */
    public function testSolangeEinLaufDesVollAbgleichsOffenIstVerschwindetNichts(): void
    {
        $this->suchprofilAnlegen(['PHP', 'Java']);
        $this->antworten = BaFixturesAttrappe::antworten(['PHP' => 'suche-v6-leer.json', 'Java' => 'suche-v6-leer.json']);
        $this->anzeigeAnlegen('ba', 'OHNE-ABFRAGE');
        self::mockTime(new \DateTimeImmutable(self::JETZT));
        $baLauf = self::getContainer()->get(BaLauf::class);
        $abschluss = self::getContainer()->get(BaVollAbgleichAbschluss::class);
        [$erster, $zweiter] = $baLauf->starten(QuellenLaufArt::VollAbgleich);

        $baLauf->zuordnen($baLauf->suchen($erster) ?? self::fail());
        self::assertNull($abschluss->nachLauf($erster->quellenLaufId));
        self::assertTrue($this->anzeigen()['OHNE-ABFRAGE']->istAktiv());

        $baLauf->zuordnen($baLauf->suchen($zweiter) ?? self::fail());
        self::assertSame(1, $abschluss->nachLauf($zweiter->quellenLaufId));
        self::assertFalse($this->anzeigen()['OHNE-ABFRAGE']->istAktiv());
        // Ein zweiter Aufruf (z. B. erneut zugestellte Message) findet nichts mehr
        self::assertSame(0, $abschluss->nachLauf($erster->quellenLaufId));
    }

    /**
     * Ein Suchprofil, das während des Voll-Abgleichs entsteht, hat noch keinen Lauf in diesem Voll-Abgleich;
     * seine Abfrage läuft aber, ihre Anzeigen bleiben.
     */
    public function testAnzeigenEinerAbfrageDieErstNachDemStartLaeuftBleiben(): void
    {
        $symfony = $this->suchprofilAnlegen(['Symfony']);
        $this->suchprofilAnlegen(['PHP']);
        $this->antworten = BaFixturesAttrappe::antworten(['Symfony' => 'suche-v6-normal.json', 'PHP' => 'suche-v6-leer.json']);
        $this->lauf(QuellenLaufArt::Regulaer, self::FRUEHER);
        $symfony->aktivSetzen(false, new \DateTimeImmutable(self::FRUEHER));
        $this->em()->flush();
        self::mockTime(new \DateTimeImmutable(self::JETZT));
        $baLauf = self::getContainer()->get(BaLauf::class);
        [$php] = $baLauf->starten(QuellenLaufArt::VollAbgleich);
        $symfony->aktivSetzen(true, new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();

        $baLauf->zuordnen($baLauf->suchen($php) ?? self::fail());

        self::assertSame(0, self::getContainer()->get(BaVollAbgleichAbschluss::class)->nachLauf($php->quellenLaufId));
        foreach ($this->anzeigen() as $nummer => $anzeige) {
            self::assertTrue($anzeige->istAktiv(), $nummer);
        }
    }

    /**
     * Hat irgendein Lauf die Anzeige seit dem Start des Voll-Abgleichs gesehen, gibt es sie noch.
     */
    public function testEineSeitDemStartGeseheneAnzeigeBleibt(): void
    {
        $this->suchprofilAnlegen(['PHP']);
        $this->antworten = BaFixturesAttrappe::antworten(['PHP' => 'suche-v6-leer.json']);
        $this->anzeigeAnlegen('ba', 'VORHER');
        $this->anzeigeAnlegen('ba', 'SEITHER', '2026-11-28 03:01:00');

        self::assertSame(1, $this->lauf(QuellenLaufArt::VollAbgleich, self::JETZT));
        $anzeigen = $this->anzeigen();
        self::assertFalse($anzeigen['VORHER']->istAktiv());
        self::assertTrue($anzeigen['SEITHER']->istAktiv());
    }

    public function testDerRegulaereLaufLoestDieRegelNichtAus(): void
    {
        $this->suchprofilAnlegen(['PHP']);
        $this->antworten = BaFixturesAttrappe::antworten(['PHP' => 'suche-v6-leer.json']);
        $this->anzeigeAnlegen('ba', 'OHNE-ABFRAGE');

        self::assertNull($this->lauf(QuellenLaufArt::Regulaer, self::JETZT));
        self::assertTrue($this->anzeigen()['OHNE-ABFRAGE']->istAktiv());
    }

    /**
     * Die Abfrage läuft wieder (Suchprofil wieder aktiv) und der nächste Lauf liefert die Anzeigen:
     * Sie sind wieder aktiv, ihre Stellen wieder ausgeschrieben.
     */
    public function testEineSpaeterWiederGefundeneAnzeigeIstWiederAktiv(): void
    {
        $suchprofil = $this->suchprofilAnlegen(['PHP']);
        $this->lauf(QuellenLaufArt::Regulaer, self::FRUEHER);
        $suchprofil->aktivSetzen(false, new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();
        self::assertSame(6, $this->lauf(QuellenLaufArt::VollAbgleich, self::JETZT));
        $suchprofil = $this->em()->find(Suchprofil::class, $suchprofil->getId()) ?? self::fail();
        $suchprofil->aktivSetzen(true, new \DateTimeImmutable('2026-11-29 09:00:00'));
        $this->em()->flush();

        $this->lauf(QuellenLaufArt::Regulaer, '2026-11-29 10:00:00');

        $anzeigen = $this->anzeigen();
        self::assertCount(6, $anzeigen);
        foreach ($anzeigen as $nummer => $anzeige) {
            self::assertTrue($anzeige->istAktiv(), $nummer);
            self::assertNull($anzeige->getStelle()->getNichtMehrAusgeschriebenSeit(), $nummer);
        }
    }

    /**
     * Manuelle Anzeigen gehören zu keiner Abfrage und verschwinden nie von selbst (Konzept § 4.3). Ihre Stelle
     * bleibt für den ausgeschrieben, der sie hinzugefügt hat (§ 4.4 Punkt 4, #140).
     */
    public function testManuelleAnzeigenSindNichtBetroffen(): void
    {
        $this->suchprofilAnlegen(['PHP']);
        $this->antworten = BaFixturesAttrappe::antworten(['PHP' => 'suche-v6-leer.json']);
        $this->anzeigeAnlegen('manuell', 'M-1');
        $this->anzeigeAnlegen('ba', 'OHNE-ABFRAGE');

        self::assertSame(1, $this->lauf(QuellenLaufArt::VollAbgleich, self::JETZT));

        $anzeigen = $this->anzeigen();
        self::assertTrue($anzeigen['M-1']->istAktiv());
        self::assertTrue($anzeigen['M-1']->getStelle()->fuer($this->jobsuchender)->istAusgeschrieben());
        self::assertFalse($anzeigen['OHNE-ABFRAGE']->istAktiv());
    }

    /**
     * Verschwindet die BA-Anzeige, hält eine manuelle Anzeige die Stelle nur noch für den ausgeschrieben, der sie
     * hinzugefügt hat; für alle anderen ist sie nicht mehr ausgeschrieben (§ 4.4 Punkt 4, B2, #140).
     */
    public function testEineManuelleAnzeigeHaeltDieStelleNurFuerIhrenJobsuchendenAusgeschrieben(): void
    {
        $this->suchprofilAnlegen(['PHP']);
        $this->antworten = BaFixturesAttrappe::antworten(['PHP' => 'suche-v6-leer.json']);
        $stelle = $this->anzeigeAnlegen('ba', 'OHNE-ABFRAGE')->getStelle();
        $em = $this->em();
        $em->persist(new Anzeige($stelle, 'manuell', 'M-1', new \DateTimeImmutable(self::FRUEHER), $this->jobsuchender));
        $em->flush();

        self::assertSame(1, $this->lauf(QuellenLaufArt::VollAbgleich, self::JETZT));

        $anzeigen = $this->anzeigen();
        self::assertFalse($anzeigen['OHNE-ABFRAGE']->istAktiv());
        $stelle = $anzeigen['OHNE-ABFRAGE']->getStelle();
        self::assertNotNull($stelle->getNichtMehrAusgeschriebenSeit());
        self::assertTrue($stelle->fuer($this->jobsuchender)->istAusgeschrieben());
    }

    /**
     * Ein ganzer Lauf wie im Worker zu $zeit: starten, jede Abfrage suchen und zuordnen, danach der Abschluss.
     *
     * @return int|null Ergebnis des Abschlusses: Zahl der Anzeigen, die verschwunden sind, weil ihre Abfragen
     *                  alle nicht mehr laufen; null, wenn die Regel nicht angewendet wurde
     */
    private function lauf(QuellenLaufArt $art, string $zeit): ?int
    {
        self::mockTime(new \DateTimeImmutable($zeit));
        $baLauf = self::getContainer()->get(BaLauf::class);
        $abschluss = self::getContainer()->get(BaVollAbgleichAbschluss::class);

        $auftraege = $baLauf->starten($art);
        if ([] === $auftraege) {
            return QuellenLaufArt::VollAbgleich === $art ? $abschluss->ohneAbfragen() : null;
        }
        $ergebnis = null;
        foreach ($auftraege as $auftrag) {
            $baLauf->zuordnen($baLauf->suchen($auftrag) ?? self::fail('Lauf nicht offen'));
            $ergebnis = $abschluss->nachLauf($auftrag->quellenLaufId);
        }

        return $ergebnis;
    }

    /**
     * @param list<string> $keywords
     */
    private function suchprofilAnlegen(array $keywords): Suchprofil
    {
        $am = new \DateTimeImmutable(self::FRUEHER);
        $suchprofil = new Suchprofil($this->jobsuchender, $am);
        $suchprofil->aendern(self::angaben($keywords), $am);
        $em = $this->em();
        $em->persist($suchprofil);
        $em->flush();

        return $suchprofil;
    }

    /**
     * @param list<string> $keywords
     */
    private static function angaben(array $keywords): SuchprofilAngaben
    {
        $angaben = new SuchprofilAngaben();
        $angaben->name = implode(', ', $keywords);
        $angaben->keywords = $keywords;
        $angaben->umkreisKm = 25;

        return $angaben;
    }

    /**
     * Anzeige mit eigener Stelle, die zu keiner Abfrage gehört.
     */
    private function anzeigeAnlegen(string $quelle, string $externeId, string $gesehen = self::FRUEHER): Anzeige
    {
        $am = new \DateTimeImmutable($gesehen);
        $stelle = new Stelle('Firma '.$externeId, 'Titel '.$externeId, $am);
        $manuell = Anzeige::QUELLE_MANUELL === $quelle;
        $anzeige = new Anzeige($stelle, $quelle, $externeId, $am, $manuell ? $this->jobsuchender : null);
        if ($manuell) {
            // wie in der Zuordnung: Eine Stelle nur mit manuellen Anzeigen ist für alle anderen nicht ausgeschrieben
            $stelle->alsNichtMehrAusgeschriebenMarkieren($am);
        }
        $em = $this->em();
        $em->persist($stelle);
        $em->persist($anzeige);
        $em->flush();

        return $anzeige;
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    /**
     * @return array<string, Anzeige> nach externer ID
     */
    private function anzeigen(): array
    {
        $this->em()->clear();
        $anzeigen = [];
        foreach (self::getContainer()->get(AnzeigeRepository::class)->findAll() as $anzeige) {
            $anzeigen[$anzeige->getExterneId()] = $anzeige;
        }

        return $anzeigen;
    }
}
