<?php

declare(strict_types=1);

namespace App\Tests\Service\Arbeitnow;

use App\Entity\Anzeige;
use App\Entity\Jobsuchender;
use App\Entity\Stelle;
use App\Entity\Suchprofil;
use App\Message\ArbeitnowLaufzeitPruefen;
use App\Repository\AnzeigeRepository;
use App\Repository\QuellenLaufRepository;
use App\Repository\SuchprofilRepository;
use App\Service\Arbeitnow\ArbeitnowLauf;
use App\Service\Arbeitnow\ArbeitnowLaufzeit;
use App\Service\Arbeitnow\ArbeitnowNormalisierung;
use App\Service\Geocoding\Geocodierung;
use App\Service\Suchprofil\SuchprofilAngaben;
use App\Service\Zuordnung\VerschwundeneAnzeigen;
use App\Service\Zuordnung\Zuordnung;
use App\Tests\ArbeitnowFeedAttrappe;
use App\Tests\GeocoderAttrappe;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LogLevel;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

/**
 * Laufzeit von Arbeitnow-Anzeigen (Konzept § 4.3 „Verschwunden“, #232): Eine Arbeitnow-Anzeige gilt
 * ARBEITNOW_LAUFZEIT_TAGE (Standard 30) Tage nach ihrem ersten Erscheinen im Feed als verschwunden, auch wenn sie noch
 * im Feed steht. Taucht sie danach wieder auf, ist sie wieder aktiv und die Laufzeit beginnt neu.
 */
final class ArbeitnowLaufzeitTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use JobsuchendeAnlegen;
    use TestzustandZuruecksetzen;

    private const string ERSTES_ERSCHEINEN = '2026-11-01 07:15:00';

    private Jobsuchender $jobsuchender;

    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime(new \DateTimeImmutable(self::ERSTES_ERSCHEINEN));
        $this->jobsuchender = $this->jobsuchendenAnlegen('anna@example.org');
        $this->wohnortSetzen($this->jobsuchender, 'München', 48.1371, 11.5754);
        $this->suchprofilAnlegen();
    }

    public function testDieLaufzeitBetraegtStandardmaessig30Tage(): void
    {
        $this->feedLauf(self::eintrag('php'));

        self::mockTime('2026-12-01 07:14:59');
        self::assertSame(0, $this->pruefen());
        self::assertTrue($this->anzeige('php')->istAktiv());

        self::mockTime('2026-12-01 07:15:01');
        self::assertSame(1, $this->pruefen());
        $anzeige = $this->anzeige('php');
        self::assertEquals(new \DateTimeImmutable('2026-12-01 07:15:01'), $anzeige->getVerschwundenSeit());
        // Keine andere aktive Anzeige: Die Stelle ist nicht mehr ausgeschrieben (§ 4.4 Punkt 4)
        self::assertEquals(new \DateTimeImmutable('2026-12-01 07:15:01'), $anzeige->getStelle()->getNichtMehrAusgeschriebenSeit());
    }

    /** Die Laufzeit zählt ab dem ersten Erscheinen, nicht ab dem letzten: Wer noch im Feed steht, verschwindet trotzdem. */
    public function testDieLaufzeitZaehltAbDemErstenErscheinenAuchWennDieAnzeigeNochImFeedSteht(): void
    {
        $this->feedLauf(self::eintrag('php'));
        self::mockTime('2026-11-28 07:15:00');
        $this->feedLauf(self::eintrag('php'));
        self::assertEquals(new \DateTimeImmutable('2026-11-28 07:15:00'), $this->anzeige('php')->getZuletztGesehen());

        self::mockTime('2026-12-01 08:00:00');

        self::assertSame(1, $this->pruefen());
        self::assertFalse($this->anzeige('php')->istAktiv());
    }

    public function testDieStelleBleibtAusgeschriebenWennSieNochEineAndereAktiveAnzeigeHat(): void
    {
        $this->feedLauf(self::eintrag('php'));
        $ba = new Anzeige($this->anzeige('php')->getStelle(), 'ba', 'BA-1', new \DateTimeImmutable('2026-11-02 10:00:00'));
        $this->em()->persist($ba);
        $this->em()->flush();

        self::mockTime('2026-12-02 08:00:00');

        self::assertSame(1, $this->pruefen());
        self::assertFalse($this->anzeige('php')->istAktiv());
        self::assertNull($this->anzeige('php')->getStelle()->getNichtMehrAusgeschriebenSeit());
    }

    /** Anzeigen anderer Quellen haben keine Laufzeit: Die BA verschwindet nur über den Voll-Abgleich, manuelle nie. */
    public function testAnzeigenAndererQuellenBleibenAktiv(): void
    {
        $stelle = new Stelle('Beispiel GmbH', 'Entwickler', new \DateTimeImmutable('2026-01-01 10:00:00'));
        $this->em()->persist($stelle);
        $this->em()->persist(new Anzeige($stelle, 'ba', 'BA-ALT', new \DateTimeImmutable('2026-01-01 10:00:00')));
        $this->em()->persist(new Anzeige($stelle, Anzeige::QUELLE_MANUELL, 'manuell-alt', new \DateTimeImmutable('2026-01-01 10:00:00'), $this->jobsuchender));
        $this->em()->flush();

        self::mockTime('2026-12-20 08:00:00');

        self::assertSame(0, $this->pruefen());
        $this->em()->clear();
        foreach (self::getContainer()->get(AnzeigeRepository::class)->findAll() as $anzeige) {
            self::assertTrue($anzeige->istAktiv(), $anzeige->getExterneId());
        }
    }

    /** Eine schon verschwundene Anzeige behält ihren Zeitpunkt und zählt nicht noch einmal. */
    public function testEineVerschwundeneAnzeigeZaehltNichtNochEinmal(): void
    {
        $this->feedLauf(self::eintrag('php'));
        self::mockTime('2026-12-02 08:00:00');
        self::assertSame(1, $this->pruefen());

        self::mockTime('2026-12-03 08:00:00');

        self::assertSame(0, $this->pruefen());
        self::assertEquals(new \DateTimeImmutable('2026-12-02 08:00:00'), $this->anzeige('php')->getVerschwundenSeit());
    }

    /** Taucht die Anzeige wieder im Feed auf, ist sie wieder aktiv, die Stelle wieder ausgeschrieben, und die Laufzeit beginnt neu. */
    public function testTauchtDieAnzeigeWiederAufBeginntDieLaufzeitNeu(): void
    {
        $this->feedLauf(self::eintrag('php'));
        self::mockTime('2026-12-02 08:00:00');
        self::assertSame(1, $this->pruefen());

        self::mockTime('2026-12-10 07:15:00');
        $this->feedLauf(self::eintrag('php'));
        $anzeige = $this->anzeige('php');
        self::assertTrue($anzeige->istAktiv());
        self::assertNull($anzeige->getStelle()->getNichtMehrAusgeschriebenSeit());
        self::assertEquals(new \DateTimeImmutable(self::ERSTES_ERSCHEINEN), $anzeige->getAbgerufenAm(), 'Das erste Abrufen bleibt');

        self::mockTime('2027-01-09 07:14:59');
        self::assertSame(0, $this->pruefen());
        self::assertTrue($this->anzeige('php')->istAktiv());

        self::mockTime('2027-01-09 07:15:01');
        self::assertSame(1, $this->pruefen());
        self::assertEquals(new \DateTimeImmutable('2027-01-09 07:15:01'), $this->anzeige('php')->getVerschwundenSeit());
    }

    /** Wird eine aktive Anzeige erneut gesehen, beginnt die Laufzeit nicht neu. */
    public function testErneutGesehenOhneVerschwundenZuSeinVerlaengertDieLaufzeitNicht(): void
    {
        $this->feedLauf(self::eintrag('php'));
        self::mockTime('2026-11-20 07:15:00');
        $this->feedLauf(self::eintrag('php'));

        self::assertEquals(new \DateTimeImmutable(self::ERSTES_ERSCHEINEN), $this->anzeige('php')->getAktivSeit());
    }

    public function testDieLaufzeitIstEinstellbar(): void
    {
        $this->feedLauf(self::eintrag('php'));

        self::mockTime('2026-11-08 07:15:01');

        self::assertSame(1, $this->laufzeit(7)->pruefen());
        self::assertFalse($this->anzeige('php')->istAktiv());
    }

    public function testEineLaufzeitUnterEinemTagIstEinFehler(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('ARBEITNOW_LAUFZEIT_TAGE');

        $this->laufzeit(0);
    }

    public function testDerJobZaehltDieVerschwundenenAnzeigenImLog(): void
    {
        $this->feedLauf(self::eintrag('php'), self::eintrag('symfony', 'Symfony PHP Developer'));
        self::mockTime('2026-12-02 08:00:00');
        $logger = new BufferingLogger();

        self::assertSame(2, $this->laufzeit(30, $logger)->pruefen());

        $logs = $logger->cleanLogs();
        self::assertCount(1, $logs);
        self::assertIsArray($logs[0]);
        [$level, $nachricht, $kontext] = $logs[0];
        self::assertSame(LogLevel::INFO, $level);
        self::assertSame('Arbeitnow-Laufzeit geprüft: {anzahl} Anzeigen verschwunden (älter als {tage} Tage)', $nachricht);
        self::assertSame(['anzahl' => 2, 'tage' => 30], $kontext);
    }

    /** Auch ohne abgelaufene Anzeige steht die Prüfung mit 0 im Log. */
    public function testOhneAbgelaufeneAnzeigeStehtNullImLog(): void
    {
        $logger = new BufferingLogger();

        self::assertSame(0, $this->laufzeit(30, $logger)->pruefen());

        $logs = $logger->cleanLogs();
        self::assertCount(1, $logs);
        self::assertIsArray($logs[0]);
        self::assertSame(['anzahl' => 0, 'tage' => 30], $logs[0][2]);
    }

    /** Der Scheduler schickt die Message an den Worker; dort prüft der Handler die Laufzeit. */
    public function testDieMessagePrueftDieLaufzeit(): void
    {
        $this->feedLauf(self::eintrag('php'));
        self::mockTime('2026-12-02 08:00:00');

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ArbeitnowLaufzeitPruefen(), [new ReceivedStamp('async')]);

        self::assertFalse($this->anzeige('php')->istAktiv());
    }

    private function pruefen(): int
    {
        return self::getContainer()->get(ArbeitnowLaufzeit::class)->pruefen();
    }

    private function laufzeit(int $tage, ?BufferingLogger $logger = null): ArbeitnowLaufzeit
    {
        $container = self::getContainer();

        return new ArbeitnowLaufzeit(
            $container->get(AnzeigeRepository::class),
            $container->get(VerschwundeneAnzeigen::class),
            $container->get(ClockInterface::class),
            $tage,
            $logger ?? new BufferingLogger(),
        );
    }

    /**
     * Ein Arbeitnow-Lauf zur aktuellen Zeit mit diesen Einträgen auf der ersten Seite.
     *
     * @param array<string, mixed> ...$eintraege
     */
    private function feedLauf(array ...$eintraege): void
    {
        $container = self::getContainer();
        $lauf = new ArbeitnowLauf(
            new ArbeitnowFeedAttrappe([array_values($eintraege)]),
            new ArbeitnowNormalisierung(),
            new GeocoderAttrappe(nachOrt: ['München' => Geocodierung::gefunden(48.1371, 11.5754)]),
            $container->get(Zuordnung::class),
            $container->get(SuchprofilRepository::class),
            $container->get(QuellenLaufRepository::class),
            $this->em(),
            $container->get(ClockInterface::class),
            10,
        );
        $lauf->abrufen($lauf->starten());
        self::assertNull($container->get(QuellenLaufRepository::class)->findOneBy([], ['id' => 'DESC'])?->getFehler());
        $this->em()->clear();
    }

    private function suchprofilAnlegen(): void
    {
        $am = new \DateTimeImmutable(self::ERSTES_ERSCHEINEN);
        $angaben = new SuchprofilAngaben();
        $angaben->name = 'PHP';
        $angaben->keywords = ['PHP'];
        $angaben->umkreisKm = 40;
        $suchprofil = new Suchprofil($this->jobsuchender, $am);
        $suchprofil->aendern($angaben, $am);
        $this->em()->persist($suchprofil);
        $this->em()->flush();
    }

    /**
     * @return array<string, mixed>
     */
    private static function eintrag(string $slug, string $titel = 'PHP Developer'): array
    {
        $jetzt = self::getContainer()->get(ClockInterface::class)->now();

        return [
            'slug' => $slug,
            'company_name' => 'Beispiel',
            'title' => $titel,
            'description' => '<p>Text</p>',
            'remote' => false,
            'url' => 'https://www.arbeitnow.com/jobs/companies/beispiel/'.$slug,
            'tags' => [],
            'job_types' => [],
            'location' => 'München',
            'created_at' => $jetzt->modify('-1 hour')->getTimestamp(),
        ];
    }

    private function anzeige(string $slug): Anzeige
    {
        $this->em()->clear();
        $anzeige = self::getContainer()->get(AnzeigeRepository::class)->findOneBy(['quelle' => Anzeige::QUELLE_ARBEITNOW, 'externeId' => $slug]);
        self::assertInstanceOf(Anzeige::class, $anzeige);

        return $anzeige;
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
