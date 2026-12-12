<?php

declare(strict_types=1);

namespace App\Tests\MessageHandler;

use App\Entity\Anzeige;
use App\Entity\Bewerbungsstand;
use App\Entity\Jobsuchender;
use App\Entity\QuellenLauf;
use App\Entity\QuellenLaufArt;
use App\Entity\Sichtung;
use App\Entity\StandVerlauf;
use App\Entity\Stelle;
use App\Entity\Suchprofil;
use App\Message\BaAbfrageSuchen;
use App\Message\BaLaufStarten;
use App\Repository\AnzeigeRepository;
use App\Repository\QuellenLaufRepository;
use App\Repository\SichtungRepository;
use App\Repository\StelleRepository;
use App\Service\Ba\BaJobsuche;
use App\Service\Suchprofil\SuchprofilAngaben;
use App\Tests\BaFixturesAttrappe;
use App\Tests\BaJobsucheAttrappe;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;
use Symfony\Component\Messenger\Worker;

/**
 * Kompletter regulärer BA-Lauf über den Messenger: Die Messages laufen wie im Container `worker`
 * durch den Transport async (Doctrine), mit Wiederholungen und Failure-Transport, bis zum Sichten.
 * Die BA antwortet mit den gespeicherten echten Antworten aus tests/Fixtures/ba/.
 */
final class BaLaufPipelineTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use JobsuchendeAnlegen;
    use TestzustandZuruecksetzen;

    /** Referenznummern aus suche-v6-normal.json mit gespeicherten Details; die übrigen 10 liefern 404 */
    private const array ZUGEORDNET = BaFixturesAttrappe::MIT_DETAILS;

    private BaJobsucheAttrappe $jobsuche;

    protected function setUp(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-11-24 10:00:00'));
        $this->jobsuche = BaFixturesAttrappe::jobsuche();
    }

    public function testKompletterLaufErzeugtStellenAnzeigenUndQuellenlaeufeUndEinZweiterKeineDuplikate(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->suchprofilAnlegen($anna, ['PHP', 'xqzvbnmlkj']);

        $this->laufStarten();

        $anzeigen = $this->anzeigen();
        self::assertEqualsCanonicalizing(self::ZUGEORDNET, array_map(static fn (Anzeige $a): string => $a->getExterneId(), $anzeigen));
        foreach ($anzeigen as $anzeige) {
            self::assertSame('ba', $anzeige->getQuelle());
            self::assertArrayHasKey('details', $anzeige->getRohdaten());
        }
        $stellen = $this->stellen();
        self::assertCount(\count(array_unique(array_map(static fn (Stelle $s): string => $s->getFingerprint(), $stellen))), $stellen);
        self::assertNotEmpty($stellen);
        $anzahlStellen = \count($stellen);
        $laeufe = $this->laeufe();
        self::assertSame([
            ['„PHP“ in München (25 km)', 16, 6, 0, true, null],
            ['„xqzvbnmlkj“ in München (25 km)', 0, 0, 0, true, null],
        ], self::zusammenfassung($laeufe));
        foreach ($laeufe as $lauf) {
            self::assertSame('regulaer', $lauf->getArt()->value);
            self::assertTrue($lauf->istBeendet());
        }
        self::assertStringContainsString('veroeffentlichtseit=14', $this->jobsuche->pfade[0]);

        // Zweiter Lauf am nächsten Tag mit denselben Antworten der BA
        self::mockTime(new \DateTimeImmutable('2026-11-25 09:00:00'));
        $this->jobsuche->pfade = [];
        $this->laufStarten();

        self::assertCount(\count(self::ZUGEORDNET), $this->anzeigen());
        self::assertCount($anzahlStellen, $this->stellen());
        self::assertSame([
            ['„PHP“ in München (25 km)', 16, 6, 0, true, null],
            ['„xqzvbnmlkj“ in München (25 km)', 0, 0, 0, true, null],
            ['„PHP“ in München (25 km)', 16, 0, 6, true, null],
            ['„xqzvbnmlkj“ in München (25 km)', 0, 0, 0, true, null],
        ], self::zusammenfassung($this->laeufe()));
        self::assertStringContainsString('veroeffentlichtseit=2', $this->jobsuche->pfade[0]);
        foreach ($this->anzeigen() as $anzeige) {
            self::assertEquals(new \DateTimeImmutable('2026-11-25 09:00:00'), $anzeige->getZuletztGesehen());
        }
    }

    public function testNachDemZuordnenWerdenDieStellenUeberDenWorkerGesichtet(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $bert = $this->jobsuchendenAnlegen('bert@example.org');
        $this->suchprofilAnlegen($anna, ['PHP']);
        $this->suchprofilAnlegen($bert, ['PHP'], aktiv: false);

        $this->laufStarten();

        // Anna hat für jede Stelle eine Sichtung, Bert ohne aktives Suchprofil keine
        $stellen = $this->stellen();
        self::assertNotEmpty($stellen);
        $sichtungen = $this->sichtungen();
        self::assertEqualsCanonicalizing(
            array_map(static fn (Stelle $s): ?int => $s->getId(), $stellen),
            array_map(static fn (Sichtung $s): ?int => $s->getStelle()->getId(), $sichtungen),
        );
        foreach ($sichtungen as $sichtung) {
            self::assertSame($anna->getId(), $sichtung->getJobsuchender()->getId());
            self::assertEquals(new \DateTimeImmutable('2026-11-24 10:00:00'), $sichtung->getGesichtetAm());
        }
        $treffer = array_values(array_filter($sichtungen, static fn (Sichtung $s): bool => $s->istTreffer()));
        self::assertNotEmpty($treffer);
        foreach ($treffer as $sichtung) {
            self::assertSame(Bewerbungsstand::Neu, $sichtung->getBewerbungsstand());
        }
        $verlauf = self::getContainer()->get(EntityManagerInterface::class)->getRepository(StandVerlauf::class)->count([]);
        self::assertSame(\count($treffer), $verlauf);

        // Zweiter Lauf mit denselben Antworten: Die Stellen ändern sich nicht, also wird nichts neu gesichtet
        self::mockTime(new \DateTimeImmutable('2026-11-25 09:00:00'));
        $this->laufStarten();

        $nachher = $this->sichtungen();
        self::assertCount(\count($sichtungen), $nachher);
        foreach ($nachher as $sichtung) {
            self::assertEquals(new \DateTimeImmutable('2026-11-24 10:00:00'), $sichtung->getGesichtetAm());
        }
        self::assertSame($verlauf, self::getContainer()->get(EntityManagerInterface::class)->getRepository(StandVerlauf::class)->count([]));
    }

    public function testEineFehlgeschlageneAbfrageBlockiertDieAnderenNicht(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->suchprofilAnlegen($anna, [BaFixturesAttrappe::ABSTURZ, 'PHP', 'Kaputt']);
        $this->jobsuche = BaFixturesAttrappe::jobsuche([
            'PHP' => 'suche-v6-normal.json',
            'Kaputt' => [503, 'Service Unavailable', 'text/html'],
        ]);

        $this->laufStarten();

        self::assertSame([
            ['„Absturz“ in München (25 km)', 0, 0, 0, false, 'Abgebrochen: Absichtlicher Absturz der Suche'],
            ['„PHP“ in München (25 km)', 16, 6, 0, true, null],
            ['„Kaputt“ in München (25 km)', 0, 0, 0, false, 'Seite 1: HTTP 503'],
        ], self::zusammenfassung($this->laeufe()));
        self::assertCount(\count(self::ZUGEORDNET), $this->anzeigen());

        // Die abgestürzte Abfrage wurde dreimal wiederholt und liegt im Failure-Transport.
        $absturzVersuche = array_filter($this->jobsuche->pfade, static fn (string $p): bool => str_contains($p, 'was=Absturz'));
        self::assertCount(4, $absturzVersuche);
        $failed = self::getContainer()->get('messenger.transport.failed');
        self::assertInstanceOf(ListableReceiverInterface::class, $failed);
        $gescheitert = [...$failed->all()];
        self::assertCount(1, $gescheitert);
        self::assertInstanceOf(BaAbfrageSuchen::class, $gescheitert[0]->getMessage());
    }

    public function testVollAbgleichUeberDenWorkerLaesstVerschwundeneAnzeigenVerschwinden(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->suchprofilAnlegen($anna, ['PHP']);
        $this->laufStarten();
        // Eine Woche später findet die BA ohne Datumsgrenze nur noch vier der sechs Anzeigen
        self::mockTime(new \DateTimeImmutable('2026-11-28 03:00:00'));
        $this->jobsuche = BaFixturesAttrappe::jobsuche(['PHP' => BaFixturesAttrappe::sucheMit(\array_slice(self::ZUGEORDNET, 0, 4))]);

        $this->laufStarten(QuellenLaufArt::VollAbgleich);

        $laeufe = $this->laeufe();
        self::assertCount(2, $laeufe);
        self::assertSame(QuellenLaufArt::VollAbgleich, $laeufe[1]->getArt());
        self::assertSame([['„PHP“ in München (25 km)', 4, 0, 4, true, null]], self::zusammenfassung([$laeufe[1]]));
        self::assertSame(2, $laeufe[1]->getVerschwunden());
        self::assertStringNotContainsString('veroeffentlichtseit', $this->jobsuche->pfade[0]);
        $verschwunden = array_values(array_filter($this->anzeigen(), static fn (Anzeige $a): bool => !$a->istAktiv()));
        self::assertEqualsCanonicalizing(\array_slice(self::ZUGEORDNET, 4), array_map(static fn (Anzeige $a): string => $a->getExterneId(), $verschwunden));
    }

    public function testOhneAktiveSuchprofilePassiertNichts(): void
    {
        $this->laufStarten();

        self::assertSame([], $this->laeufe());
        self::assertSame([], $this->jobsuche->pfade);
    }

    /**
     * Das Suchprofil „Symfony“ ist gelöscht, seine Abfrage läuft nicht mehr: Nach der letzten Abfrage des
     * vollständigen Voll-Abgleichs verschwinden ihre Anzeigen (Konzept § 4.3).
     */
    public function testVollAbgleichUeberDenWorkerLaesstAnzeigenOhneLaufendeAbfrageVerschwinden(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->suchprofilAnlegen($anna, ['Symfony']);
        $this->suchprofilAnlegen($anna, ['PHP', 'Java']);
        $this->jobsuche = BaFixturesAttrappe::jobsuche(['Symfony' => 'suche-v6-normal.json']);
        $this->laufStarten();
        $this->suchprofilLoeschen(['Symfony']);
        self::mockTime(new \DateTimeImmutable('2026-11-28 03:00:00'));
        $this->jobsuche = BaFixturesAttrappe::jobsuche([]);

        $this->laufStarten(QuellenLaufArt::VollAbgleich);

        $vollAbgleich = \array_slice($this->laeufe(), 3);
        self::assertSame([
            ['„PHP“ in München (25 km)', 0, 0, 0, true, null],
            ['„Java“ in München (25 km)', 0, 0, 0, true, null],
        ], self::zusammenfassung($vollAbgleich));
        // Sie zählen bei keiner der Abfragen, die noch laufen
        self::assertSame([0, 0], array_map(static fn (QuellenLauf $l): int => $l->getVerschwunden(), $vollAbgleich));
        $anzeigen = $this->anzeigen();
        self::assertCount(\count(self::ZUGEORDNET), $anzeigen);
        foreach ($anzeigen as $anzeige) {
            self::assertEquals(new \DateTimeImmutable('2026-11-28 03:00:00'), $anzeige->getVerschwundenSeit(), $anzeige->getExterneId());
            self::assertNotNull($anzeige->getStelle()->getNichtMehrAusgeschriebenSeit(), $anzeige->getExterneId());
        }
    }

    /**
     * Ohne aktives Suchprofil entsteht keine einzige Abfrage; der Voll-Abgleich ist damit abgeschlossen.
     */
    public function testVollAbgleichOhneAktiveSuchprofileLaesstAlleBaAnzeigenVerschwinden(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->suchprofilAnlegen($anna, ['PHP']);
        $this->laufStarten();
        $this->suchprofilLoeschen(['PHP']);
        self::mockTime(new \DateTimeImmutable('2026-11-28 03:00:00'));

        $this->laufStarten(QuellenLaufArt::VollAbgleich);

        self::assertCount(1, $this->laeufe());
        $anzeigen = $this->anzeigen();
        self::assertCount(\count(self::ZUGEORDNET), $anzeigen);
        foreach ($anzeigen as $anzeige) {
            self::assertFalse($anzeige->istAktiv(), $anzeige->getExterneId());
        }
    }

    /**
     * Eine Abfrage des Voll-Abgleichs scheitert endgültig (Failure-Transport, Lauf abgebrochen): Der Voll-Abgleich
     * ist unvollständig, die Anzeigen der gelöschten Abfrage „Symfony“ bleiben.
     */
    public function testNachEinerAbgebrochenenAbfrageBleibenAnzeigenOhneLaufendeAbfrage(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->suchprofilAnlegen($anna, ['Symfony']);
        $this->suchprofilAnlegen($anna, ['PHP', BaFixturesAttrappe::ABSTURZ]);
        $this->jobsuche = BaFixturesAttrappe::jobsuche(['Symfony' => 'suche-v6-normal.json']);
        $this->laufStarten();
        $this->suchprofilLoeschen(['Symfony']);
        self::mockTime(new \DateTimeImmutable('2026-11-28 03:00:00'));
        $this->jobsuche = BaFixturesAttrappe::jobsuche([]);

        $this->laufStarten(QuellenLaufArt::VollAbgleich);

        $vollAbgleich = array_values(array_filter($this->laeufe(), static fn (QuellenLauf $l): bool => QuellenLaufArt::VollAbgleich === $l->getArt()));
        self::assertSame([
            ['„PHP“ in München (25 km)', 0, 0, 0, true, null],
            ['„Absturz“ in München (25 km)', 0, 0, 0, false, 'Abgebrochen: Absichtlicher Absturz der Suche'],
        ], self::zusammenfassung($vollAbgleich));
        $anzeigen = $this->anzeigen();
        self::assertCount(\count(self::ZUGEORDNET), $anzeigen);
        foreach ($anzeigen as $anzeige) {
            self::assertTrue($anzeige->istAktiv(), $anzeige->getExterneId());
        }
    }

    /**
     * Schickt BaLaufStarten wie der Scheduler an den Transport async und lässt den Worker laufen,
     * bis nichts mehr zu tun ist.
     */
    private function laufStarten(QuellenLaufArt $art = QuellenLaufArt::Regulaer): void
    {
        // Frischer Kernel wie nach einem Neustart des Workers: Der Postgres-Transport fragt nach einer leeren
        // Queue bis zu 60 s lang nur per LISTEN/NOTIFY nach (check_delayed_interval).
        self::ensureKernelShutdown();
        self::bootKernel();
        $container = self::getContainer();
        $container->set(BaJobsuche::class, $this->jobsuche);
        $container->get(MessageBusInterface::class)->dispatch(new BaLaufStarten($art));
        $async = $container->get('messenger.transport.async');
        self::assertInstanceOf(MessageCountAwareInterface::class, $async);
        self::assertSame(1, $async->getMessageCount());

        $dispatcher = $container->get('event_dispatcher');
        $anhalten = static function (WorkerRunningEvent $event): void {
            if ($event->isWorkerIdle()) {
                $event->getWorker()->stop();
            }
        };
        $dispatcher->addListener(WorkerRunningEvent::class, $anhalten);
        try {
            (new Worker(['async' => $async], $container->get(MessageBusInterface::class), $dispatcher))->run(['sleep' => 0]);
        } finally {
            $dispatcher->removeListener(WorkerRunningEvent::class, $anhalten);
        }

        self::assertSame(0, $async->getMessageCount());
        $container->get(EntityManagerInterface::class)->clear();
    }

    /**
     * @param list<string> $keywords
     */
    private function suchprofilAnlegen(Jobsuchender $jobsuchender, array $keywords, bool $aktiv = true): void
    {
        $am = new \DateTimeImmutable('2026-11-20 10:00:00');
        $angaben = new SuchprofilAngaben();
        $angaben->name = 'Profil';
        $angaben->aktiv = $aktiv;
        $angaben->keywords = $keywords;
        $angaben->umkreisKm = 25;
        $suchprofil = new Suchprofil($jobsuchender, $am);
        $suchprofil->aendern($angaben, $am);
        $jobsuchender->setWohnort('München', 48.137, 11.575);

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist($suchprofil);
        $em->flush();
    }

    /**
     * Löscht das Suchprofil mit genau diesen Keywords.
     *
     * @param list<string> $keywords
     */
    private function suchprofilLoeschen(array $keywords): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        foreach ($em->getRepository(Suchprofil::class)->findAll() as $suchprofil) {
            if ($suchprofil->getKeywords() === $keywords) {
                $em->remove($suchprofil);
            }
        }
        $em->flush();
    }

    /**
     * @return list<Anzeige>
     */
    private function anzeigen(): array
    {
        return self::getContainer()->get(AnzeigeRepository::class)->findAll();
    }

    /**
     * @return list<Stelle>
     */
    private function stellen(): array
    {
        return self::getContainer()->get(StelleRepository::class)->findAll();
    }

    /**
     * @return list<Sichtung>
     */
    private function sichtungen(): array
    {
        return self::getContainer()->get(SichtungRepository::class)->findBy([], ['id' => 'ASC']);
    }

    /**
     * @return list<QuellenLauf>
     */
    private function laeufe(): array
    {
        return self::getContainer()->get(QuellenLaufRepository::class)->findBy([], ['id' => 'ASC']);
    }

    /**
     * @param list<QuellenLauf> $laeufe
     *
     * @return list<array{?string, int, int, int, bool, ?string}>
     */
    private static function zusammenfassung(array $laeufe): array
    {
        return array_map(static fn (QuellenLauf $l): array => [
            $l->getAbfrage(), $l->getAbgerufen(), $l->getNeu(), $l->getAktualisiert(), $l->istVollstaendig(), $l->getFehler(),
        ], $laeufe);
    }
}
