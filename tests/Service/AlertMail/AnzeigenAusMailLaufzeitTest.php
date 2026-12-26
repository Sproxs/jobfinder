<?php

declare(strict_types=1);

namespace App\Tests\Service\AlertMail;

use App\Entity\Anzeige;
use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Message\AnzeigenAusMailLaufzeitPruefen;
use App\Repository\AnzeigeRepository;
use App\Repository\SichtungRepository;
use App\Service\AlertMail\AngabenAusMail;
use App\Service\AlertMail\AnzeigenAusMail;
use App\Service\AlertMail\AnzeigenAusMailLaufzeit;
use App\Service\Geocoding\Geocoder;
use App\Service\Geocoding\Geocodierung;
use App\Service\Sichtung\Sichten;
use App\Service\Suchprofil\SuchprofilAngaben;
use App\Service\Zuordnung\NormalisierteAnzeige;
use App\Service\Zuordnung\NormalisierterOrt;
use App\Service\Zuordnung\VerschwundeneAnzeigen;
use App\Service\Zuordnung\Zuordnung;
use App\Tests\GeocoderAttrappe;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Clock\ClockInterface;
use Psr\Log\LogLevel;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

/**
 * Laufzeit von Anzeigen aus Mails (Konzept § 4.3 „Laufzeit“, § 4.5 „Keyword-Ausnahme“, #254): Eine Anzeige aus einer
 * Mail gilt ALERT_MAIL_LAUFZEIT_TAGE (Standard 30) Tage nach der letzten Mail, die sie nennt, als verschwunden; eine
 * neue Mail macht sie wieder aktiv. Läuft sie ab, wird die Stelle für den Empfänger neu gesichtet (vom PO am
 * 25.12.2026 entschieden); für andere Jobsuchende und Anzeigen anderer Quellen ändert sich nichts.
 */
final class AnzeigenAusMailLaufzeitTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use JobsuchendeAnlegen;
    use TestzustandZuruecksetzen;

    private const string ERSTE_MAIL = '2026-11-01 10:30:00';

    /** Titel ohne „PHP“: Ein Treffer entsteht nur über die Keyword-Ausnahme. */
    private const string TITEL_OHNE_KEYWORD = 'Software Engineer Mobile (m/w/d)';
    private const string TITEL_MIT_KEYWORD = 'PHP-Entwickler (m/w/d)';

    private Jobsuchender $anna;

    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime(new \DateTimeImmutable(self::ERSTE_MAIL));
        self::getContainer()->set(Geocoder::class, new GeocoderAttrappe(Geocodierung::keinTreffer(), ['München' => Geocodierung::gefunden(48.1371, 11.5754)]));
        $this->anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->wohnortSetzen($this->anna, 'München', 48.1371, 11.5754);
        // Keyword „PHP“, Umkreis 30 km
        $this->suchprofilDirektAnlegen($this->anna);
    }

    public function testDieLaufzeitBetraegtStandardmaessig30TageNachDerLetztenMail(): void
    {
        $this->mail($this->anna, self::TITEL_OHNE_KEYWORD);

        self::mockTime('2026-12-01 10:29:59');
        self::assertSame(0, $this->pruefen());
        self::assertTrue($this->anzeige($this->anna)->istAktiv());

        self::mockTime('2026-12-01 10:30:01');
        self::assertSame(1, $this->pruefen());
        $anzeige = $this->anzeige($this->anna);
        self::assertEquals(new \DateTimeImmutable('2026-12-01 10:30:01'), $anzeige->getVerschwundenSeit());
        // § 4.4 Punkt 4 je Jobsuchendem: Für Anna hat die Stelle keine aktive Anzeige mehr, die sie sehen darf
        self::assertFalse($anzeige->getStelle()->fuer($this->frisch($this->anna))->istAusgeschrieben());
    }

    /** Eine spätere Mail mit derselben Stelle verlängert die Laufzeit: Gezählt wird ab der letzten Mail. */
    public function testEineSpaetereMailVerlaengertDieLaufzeit(): void
    {
        $this->mail($this->anna, self::TITEL_OHNE_KEYWORD);
        self::mockTime('2026-11-20 08:00:00');
        $this->mail($this->anna, self::TITEL_OHNE_KEYWORD);

        self::mockTime('2026-12-15 08:00:00');
        self::assertSame(0, $this->pruefen());
        self::assertTrue($this->anzeige($this->anna)->istAktiv());

        self::mockTime('2026-12-20 08:00:01');
        self::assertSame(1, $this->pruefen());
        self::assertFalse($this->anzeige($this->anna)->istAktiv());
    }

    /** Alle Quellen aus Mails haben die Laufzeit, nicht nur LinkedIn. */
    #[DataProvider('weitereQuellenAusMails')]
    public function testAuchAnzeigenAusAnderenMailQuellenLaufenAb(string $quelle): void
    {
        $this->mail($this->anna, self::TITEL_OHNE_KEYWORD, $quelle);
        self::mockTime('2026-12-02 08:00:00');

        self::assertSame(1, $this->pruefen());
        self::assertFalse($this->anzeige($this->anna)->istAktiv());
    }

    /** @return iterable<string, array{string}> */
    public static function weitereQuellenAusMails(): iterable
    {
        yield 'StepStone' => [Anzeige::QUELLE_STEPSTONE];
        yield 'Indeed' => [Anzeige::QUELLE_INDEED];
    }

    /** Ein Treffer bei „Neu“, der nur durch die Keyword-Ausnahme entstand, fällt beim Ablauf weg. */
    public function testDerTrefferNurDurchDieKeywordAusnahmeFaelltBeimAblaufWeg(): void
    {
        $this->mail($this->anna, self::TITEL_OHNE_KEYWORD);
        $stelle = $this->anzeige($this->anna)->getStelle();
        self::assertTrue($this->sichtung($this->anna, $stelle)->istTreffer());

        self::mockTime('2026-12-02 08:00:00');
        $this->pruefen();

        $sichtung = $this->sichtung($this->anna, $stelle);
        self::assertFalse($sichtung->istTreffer());
        self::assertEquals(new \DateTimeImmutable('2026-12-02 08:00:00'), $sichtung->getGesichtetAm());
    }

    /** Passt die Stelle auch ohne die Ausnahme, bleibt sie ein Treffer. */
    public function testDerTrefferBleibtWennDieStelleAuchOhneAusnahmePasst(): void
    {
        $this->mail($this->anna, self::TITEL_MIT_KEYWORD);
        $stelle = $this->anzeige($this->anna)->getStelle();

        self::mockTime('2026-12-02 08:00:00');
        $this->pruefen();

        $sichtung = $this->sichtung($this->anna, $stelle);
        self::assertTrue($sichtung->istTreffer());
        self::assertEquals(new \DateTimeImmutable('2026-12-02 08:00:00'), $sichtung->getGesichtetAm());
    }

    /** Eine neue Mail macht die abgelaufene Anzeige wieder aktiv; die Stelle wird neu gesichtet und ist wieder ein Treffer. */
    public function testEineNeueMailMachtDieAnzeigeWiederAktivUndSichtetNeu(): void
    {
        $this->mail($this->anna, self::TITEL_OHNE_KEYWORD);
        self::mockTime('2026-12-02 08:00:00');
        $this->pruefen();
        $stelle = $this->anzeige($this->anna)->getStelle();
        self::assertFalse($this->sichtung($this->anna, $stelle)->istTreffer());

        self::mockTime('2026-12-10 09:00:00');
        $this->mail($this->anna, self::TITEL_OHNE_KEYWORD);

        $anzeige = $this->anzeige($this->anna);
        self::assertTrue($anzeige->istAktiv());
        self::assertTrue($anzeige->getStelle()->fuer($this->frisch($this->anna))->istAusgeschrieben());
        $sichtung = $this->sichtung($this->anna, $stelle);
        self::assertTrue($sichtung->istTreffer());
        self::assertEquals(new \DateTimeImmutable('2026-12-10 09:00:00'), $sichtung->getGesichtetAm());

        // Die Laufzeit zählt ab dieser Mail
        self::mockTime('2027-01-09 08:59:59');
        self::assertSame(0, $this->pruefen());
        self::mockTime('2027-01-09 09:00:01');
        self::assertSame(1, $this->pruefen());
    }

    /**
     * Für andere Jobsuchende ändert sich nichts: Ihre Sichtung bleibt, wie sie ist (B1). Für Anna bleibt die Stelle
     * über die BA-Anzeige ausgeschrieben, ihr Treffer durch die Ausnahme fällt trotzdem weg.
     */
    public function testFuerAndereJobsuchendeAendertSichNichts(): void
    {
        $ben = $this->jobsuchendenAnlegen('ben@example.org');
        $this->wohnortSetzen($ben, 'München', 48.1371, 11.5754);
        $suchprofil = $this->suchprofilDirektAnlegen($ben);
        $angaben = SuchprofilAngaben::aus($suchprofil);
        $angaben->keywords = ['Mobile'];
        $suchprofil->aendern($angaben, new \DateTimeImmutable(self::ERSTE_MAIL));
        $this->em()->flush();

        $this->mail($this->anna, self::TITEL_OHNE_KEYWORD);
        $stelle = $this->anzeige($this->anna)->getStelle();
        // Dieselbe Stelle kommt auch über die BA, gilt also für alle
        $ba = self::getContainer()->get(Zuordnung::class)->zuordnen(new NormalisierteAnzeige(
            quelle: 'ba',
            externeId: 'BA-1',
            firma: 'Musterfirma',
            titel: self::TITEL_OHNE_KEYWORD,
            orte: [new NormalisierterOrt('München', null, 48.1371, 11.5754)],
        ));
        self::assertSame($stelle->getId(), $ba->stelle()->getId());
        $this->sichten()->stelleSichtenFuer($this->frisch($ben), $ba->stelle());
        self::assertTrue($this->sichtung($ben, $stelle)->istTreffer());

        self::mockTime('2026-12-02 08:00:00');
        self::assertSame(1, $this->pruefen());

        $bens = $this->sichtung($ben, $stelle);
        self::assertTrue($bens->istTreffer());
        self::assertEquals(new \DateTimeImmutable(self::ERSTE_MAIL), $bens->getGesichtetAm());
        self::assertTrue($this->em()->find(Stelle::class, $stelle->getId())?->fuer($this->frisch($ben))->istAusgeschrieben());
        $stelleFuerAnna = $this->em()->find(Stelle::class, $stelle->getId()) ?? self::fail();
        self::assertTrue($stelleFuerAnna->fuer($this->frisch($this->anna))->istAusgeschrieben());
        self::assertFalse($this->sichtung($this->anna, $stelle)->istTreffer());
    }

    /** Hat Anna die Stelle zusätzlich selbst hinzugefügt, bleibt sie für sie ausgeschrieben (§ 4.4 Punkt 4). */
    public function testEineEigeneManuelleAnzeigeHaeltDieStelleAusgeschrieben(): void
    {
        $this->mail($this->anna, self::TITEL_OHNE_KEYWORD);
        $stelle = $this->anzeige($this->anna)->getStelle();
        $this->em()->persist(new Anzeige($stelle, Anzeige::QUELLE_MANUELL, 'manuell-1', new \DateTimeImmutable(self::ERSTE_MAIL), $this->frisch($this->anna)));
        $this->em()->flush();

        self::mockTime('2026-12-02 08:00:00');
        self::assertSame(1, $this->pruefen());

        $stelle = $this->em()->find(Stelle::class, $stelle->getId()) ?? self::fail();
        self::assertTrue($stelle->fuer($this->frisch($this->anna))->istAusgeschrieben());
    }

    /** Manuelle Anzeigen und Anzeigen anderer Quellen verschwinden über diesen Job nie. */
    public function testAnzeigenAndererQuellenBleibenAktiv(): void
    {
        $stelle = new Stelle('Beispiel GmbH', 'Entwickler', new \DateTimeImmutable('2026-01-01 10:00:00'));
        $this->em()->persist($stelle);
        $this->em()->persist(new Anzeige($stelle, 'ba', 'BA-ALT', new \DateTimeImmutable('2026-01-01 10:00:00')));
        $this->em()->persist(new Anzeige($stelle, 'arbeitnow', 'arbeitnow-alt', new \DateTimeImmutable('2026-01-01 10:00:00')));
        $this->em()->persist(new Anzeige($stelle, Anzeige::QUELLE_MANUELL, 'manuell-alt', new \DateTimeImmutable('2026-01-01 10:00:00'), $this->frisch($this->anna)));
        $this->em()->flush();

        self::mockTime('2026-12-20 08:00:00');

        self::assertSame(0, $this->pruefen());
        $this->em()->clear();
        foreach (self::getContainer()->get(AnzeigeRepository::class)->findAll() as $anzeige) {
            self::assertTrue($anzeige->istAktiv(), $anzeige->getExterneId());
        }
    }

    /**
     * Bei einem ruhenden Konto (hier in der Löschfrist) läuft die Anzeige erst ab, wenn das Konto wieder aktiv ist (vom
     * PO am 26.12.2026 entschieden, Option A): Der tägliche Lauf lässt sie aus, gesichtet wird nicht.
     */
    public function testBeiEinemRuhendenKontoLaeuftDieAnzeigeNichtAb(): void
    {
        $this->mail($this->anna, self::TITEL_OHNE_KEYWORD);
        $stelle = $this->anzeige($this->anna)->getStelle();
        $this->frisch($this->anna)->loeschungBeantragen(new \DateTimeImmutable('2026-11-30 08:00:00'));
        $this->em()->flush();

        self::mockTime('2026-12-02 08:00:00');
        self::assertSame(0, $this->pruefen());

        self::assertTrue($this->anzeige($this->anna)->istAktiv());
        $sichtung = $this->sichtung($this->anna, $stelle);
        self::assertTrue($sichtung->istTreffer());
        self::assertEquals(new \DateTimeImmutable(self::ERSTE_MAIL), $sichtung->getGesichtetAm());
    }

    /**
     * Wird das ruhende Konto wieder aktiv, läuft die Anzeige im nächsten täglichen Lauf ab, und die Stelle wird normal
     * neu gesichtet: Der Treffer, der nur durch die Keyword-Ausnahme bestand, fällt weg (PO 25.12. und 26.12.2026).
     */
    public function testNachDemWiederaktivierenLaeuftDieAnzeigeImNaechstenLaufAb(): void
    {
        $this->mail($this->anna, self::TITEL_OHNE_KEYWORD);
        $stelle = $this->anzeige($this->anna)->getStelle();
        $this->frisch($this->anna)->loeschungBeantragen(new \DateTimeImmutable('2026-11-30 08:00:00'));
        $this->em()->flush();
        self::mockTime('2026-12-02 08:00:00');
        self::assertSame(0, $this->pruefen());

        $this->frisch($this->anna)->loeschungAbbrechen();
        $this->em()->flush();
        self::mockTime('2026-12-03 08:00:00');
        self::assertSame(1, $this->pruefen());

        $anzeige = $this->anzeige($this->anna);
        self::assertEquals(new \DateTimeImmutable('2026-12-03 08:00:00'), $anzeige->getVerschwundenSeit());
        $sichtung = $this->sichtung($this->anna, $stelle);
        self::assertFalse($sichtung->istTreffer());
        self::assertEquals(new \DateTimeImmutable('2026-12-03 08:00:00'), $sichtung->getGesichtetAm());
    }

    /** Ruht nur Annas Konto, läuft die Anzeige eines anderen Empfängers zur selben Stelle trotzdem ab. */
    public function testDasRuhenEinesKontosHaeltDieAnzeigenAndererNichtAuf(): void
    {
        $ben = $this->jobsuchendenAnlegen('ben@example.org');
        $this->wohnortSetzen($ben, 'München', 48.1371, 11.5754);
        $this->suchprofilDirektAnlegen($ben);
        $this->mail($this->anna, self::TITEL_OHNE_KEYWORD);
        $this->mail($ben, self::TITEL_OHNE_KEYWORD);
        $this->frisch($this->anna)->loeschungBeantragen(new \DateTimeImmutable('2026-11-30 08:00:00'));
        $this->em()->flush();

        self::mockTime('2026-12-02 08:00:00');
        self::assertSame(1, $this->pruefen());

        self::assertTrue($this->anzeige($this->anna)->istAktiv());
        self::assertFalse($this->anzeige($ben)->istAktiv());
    }

    /** Eine schon verschwundene Anzeige behält ihren Zeitpunkt, zählt nicht noch einmal und wird nicht erneut gesichtet. */
    public function testEineVerschwundeneAnzeigeZaehltNichtNochEinmal(): void
    {
        $this->mail($this->anna, self::TITEL_OHNE_KEYWORD);
        $stelle = $this->anzeige($this->anna)->getStelle();
        self::mockTime('2026-12-02 08:00:00');
        self::assertSame(1, $this->pruefen());

        self::mockTime('2026-12-03 08:00:00');

        self::assertSame(0, $this->pruefen());
        self::assertEquals(new \DateTimeImmutable('2026-12-02 08:00:00'), $this->anzeige($this->anna)->getVerschwundenSeit());
        self::assertEquals(new \DateTimeImmutable('2026-12-02 08:00:00'), $this->sichtung($this->anna, $stelle)->getGesichtetAm());
    }

    /**
     * Scheitert das Neu-Sichten für einen Empfänger (hier: das Speichern seiner Sichtung), bleibt seine Anzeige aktiv.
     * Die Wiederholung der Message (Konzept § 3) findet sie wieder, markiert sie und holt das Neu-Sichten nach; was vor
     * dem Fehler fertig war, bleibt.
     */
    public function testEinFehlerBeimNeuSichtenWirdBeiDerWiederholungNachgeholt(): void
    {
        $ben = $this->jobsuchendenAnlegen('ben@example.org');
        $this->wohnortSetzen($ben, 'München', 48.1371, 11.5754);
        $this->suchprofilDirektAnlegen($ben);
        $this->mail($this->anna, self::TITEL_OHNE_KEYWORD);
        $this->mail($ben, self::TITEL_OHNE_KEYWORD);
        $stelle = $this->anzeige($this->anna)->getStelle();
        self::assertTrue($this->sichtung($this->anna, $stelle)->istTreffer());
        self::assertTrue($this->sichtung($ben, $stelle)->istTreffer());

        self::mockTime('2026-12-02 08:00:00');
        $stoerung = new SichtungSpeichernScheitert(abDemWievieltenMal: 2);
        $eventManager = $this->em()->getEventManager();
        $eventManager->addEventListener(Events::onFlush, $stoerung);
        try {
            $this->pruefen();
            self::fail('Das Speichern der zweiten Sichtung sollte scheitern.');
        } catch (\RuntimeException $fehler) {
            self::assertSame('Speichern der Sichtung gescheitert', $fehler->getMessage());
        } finally {
            $eventManager->removeEventListener(Events::onFlush, $stoerung);
        }
        // Wie im Worker nach einer gescheiterten Message: Der geschlossene EntityManager wird ersetzt
        self::getContainer()->get('doctrine')->resetManager();

        // Ein Empfänger ist fertig, der andere unverändert: Anzeige aktiv, Treffer steht noch
        $aktiv = array_values(array_filter([$this->anna, $ben], fn (Jobsuchender $j): bool => $this->anzeige($j)->istAktiv()));
        self::assertCount(1, $aktiv);
        $nochAktiv = $aktiv[0] ?? self::fail();
        self::assertTrue($this->sichtung($nochAktiv, $stelle)->istTreffer());

        self::mockTime('2026-12-02 08:00:04');
        self::assertSame(1, $this->pruefen());

        foreach ([$this->anna, $ben] as $empfaenger) {
            self::assertFalse($this->anzeige($empfaenger)->istAktiv(), $empfaenger->getEmail());
            self::assertFalse($this->sichtung($empfaenger, $stelle)->istTreffer(), $empfaenger->getEmail());
        }
        self::assertEquals(new \DateTimeImmutable('2026-12-02 08:00:04'), $this->anzeige($nochAktiv)->getVerschwundenSeit());
    }

    public function testDieLaufzeitIstEinstellbar(): void
    {
        $this->mail($this->anna, self::TITEL_OHNE_KEYWORD);

        self::mockTime('2026-11-08 10:30:01');

        self::assertSame(1, $this->laufzeit(7)->pruefen());
        self::assertFalse($this->anzeige($this->anna)->istAktiv());
    }

    public function testEineLaufzeitUnterEinemTagIstEinFehler(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('ALERT_MAIL_LAUFZEIT_TAGE');

        $this->laufzeit(0);
    }

    public function testDerJobZaehltDieVerschwundenenAnzeigenImLog(): void
    {
        $this->mail($this->anna, self::TITEL_OHNE_KEYWORD);
        self::mockTime('2026-12-02 08:00:00');
        $logger = new BufferingLogger();

        self::assertSame(1, $this->laufzeit(30, $logger)->pruefen());

        $logs = $logger->cleanLogs();
        self::assertCount(1, $logs);
        self::assertIsArray($logs[0]);
        [$level, $nachricht, $kontext] = $logs[0];
        self::assertSame(LogLevel::INFO, $level);
        self::assertSame('Laufzeit der Anzeigen aus Mails geprüft: {anzahl} Anzeigen verschwunden (letzte Mail älter als {tage} Tage)', $nachricht);
        self::assertSame(['anzahl' => 1, 'tage' => 30], $kontext);
    }

    /** Der Scheduler schickt die Message an den Worker; dort prüft der Handler die Laufzeit. */
    public function testDieMessagePrueftDieLaufzeit(): void
    {
        $this->mail($this->anna, self::TITEL_OHNE_KEYWORD);
        self::mockTime('2026-12-02 08:00:00');

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new AnzeigenAusMailLaufzeitPruefen(), [new ReceivedStamp('async')]);

        self::assertFalse($this->anzeige($this->anna)->istAktiv());
    }

    private function pruefen(): int
    {
        return self::getContainer()->get(AnzeigenAusMailLaufzeit::class)->pruefen();
    }

    private function laufzeit(int $tage, ?BufferingLogger $logger = null): AnzeigenAusMailLaufzeit
    {
        $container = self::getContainer();

        return new AnzeigenAusMailLaufzeit(
            $container->get(AnzeigeRepository::class),
            $container->get(VerschwundeneAnzeigen::class),
            $this->sichten(),
            $container->get(EntityManagerInterface::class),
            $container->get(ClockInterface::class),
            $tage,
            $logger ?? new BufferingLogger(),
        );
    }

    /** Eine Mail an den Jobsuchenden mit genau einer Stelle in München, zur aktuellen Zeit. */
    private function mail(Jobsuchender $empfaenger, string $titel, string $quelle = Anzeige::QUELLE_LINKEDIN): void
    {
        self::getContainer()->get(AnzeigenAusMail::class)->uebernehmen($this->frisch($empfaenger), $quelle, [
            new AngabenAusMail($titel, 'Musterfirma', 'München', 'https://www.linkedin.com/jobs/view/4000000001/', '4000000001'),
        ]);
    }

    private function anzeige(Jobsuchender $empfaenger): Anzeige
    {
        $this->em()->clear();

        return self::getContainer()->get(AnzeigeRepository::class)->findOneBy(['externeId' => $empfaenger->getId().':4000000001'])
            ?? self::fail('Keine Anzeige aus der Mail');
    }

    private function sichtung(Jobsuchender $jobsuchender, Stelle $stelle): Sichtung
    {
        $id = (int) $stelle->getId();

        return self::getContainer()->get(SichtungRepository::class)->vonJobsuchendemZuStellen($this->frisch($jobsuchender), [$id])[$id] ?? self::fail('Keine Sichtung');
    }

    private function sichten(): Sichten
    {
        return self::getContainer()->get(Sichten::class);
    }

    private function frisch(Jobsuchender $jobsuchender): Jobsuchender
    {
        return $this->em()->find(Jobsuchender::class, $jobsuchender->getId()) ?? self::fail();
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
