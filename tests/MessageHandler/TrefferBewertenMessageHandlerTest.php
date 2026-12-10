<?php

declare(strict_types=1);

namespace App\Tests\MessageHandler;

use App\Entity\Bewertung;
use App\Entity\Jobsuchender;
use App\Entity\Kandidatenprofil;
use App\Entity\LlmVerbrauch;
use App\Entity\LlmZweck;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Message\TrefferBewerten;
use App\MessageHandler\TrefferBewertenMessageHandler;
use App\Repository\BewertungRepository;
use App\Repository\LlmVerbrauchRepository;
use App\Service\Bewertung\Bewertungsantwort;
use App\Service\Llm\Llm;
use App\Service\Llm\LlmFehler;
use App\Service\Llm\LlmFehlergrund;
use App\Service\Sichtung\Sichtungsergebnis;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\LlmAnbieterAttrappe;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;

/**
 * Bewerten eines neuen Treffers als eigene Message (Konzept § 3 „Bewerten und Nachholen“, § 4.6). Das LLM ist eine
 * Attrappe, die der Test im Container an die Stelle des echten Anbieters setzt.
 */
final class TrefferBewertenMessageHandlerTest extends KernelTestCase
{
    use JobsuchendeAnlegen;
    use TestzustandZuruecksetzen;

    private const string JETZT = '2026-12-10 14:00:00';

    private LlmAnbieterAttrappe $anbieter;

    protected function setUp(): void
    {
        $this->anbieter = new LlmAnbieterAttrappe(daten: self::antwort());
    }

    public function testBewertetDenTreffer(): void
    {
        $this->llmEinsetzen();
        $sichtung = $this->trefferMitProfilAnlegen();

        $this->handler()(new TrefferBewerten((int) $sichtung->getId()));

        self::assertCount(1, $this->anbieter->anfragen);
        self::assertSame([$sichtung->getId()], $this->bewerteteSichtungen());
    }

    public function testWiederholteMessageErzeugtKeineZweiteBewertung(): void
    {
        $this->llmEinsetzen();
        $sichtung = $this->trefferMitProfilAnlegen();
        $nachricht = new TrefferBewerten((int) $sichtung->getId());

        $this->handler()($nachricht);
        $this->handler()($nachricht);

        self::assertCount(1, $this->anbieter->anfragen, 'nur ein Call');
        self::assertSame([$sichtung->getId()], $this->bewerteteSichtungen());
    }

    public function testTrefferMitBewertungWirdNichtErneutBewertet(): void
    {
        $this->llmEinsetzen();
        $sichtung = $this->trefferMitProfilAnlegen();
        $this->bewertungAnlegen($sichtung);

        $this->handler()(new TrefferBewerten((int) $sichtung->getId()));

        self::assertSame([], $this->anbieter->anfragen);
        self::assertSame([$sichtung->getId()], $this->bewerteteSichtungen());
    }

    public function testUnbekannteSichtungWirdUebersprungen(): void
    {
        $this->llmEinsetzen();

        $this->handler()(new TrefferBewerten(4711));

        self::assertSame([], $this->anbieter->anfragen);
    }

    public function testOhneEingerichtetesLlmKeinCallUndKeinFehler(): void
    {
        $this->anbieter->eingerichtet = false;
        $this->llmEinsetzen();
        $sichtung = $this->trefferMitProfilAnlegen();

        $this->handler()(new TrefferBewerten((int) $sichtung->getId()));

        self::assertSame([], $this->anbieter->anfragen);
        self::assertSame([], $this->bewerteteSichtungen());
    }

    public function testTageslimitErreichtLandetNichtImFailureTransportUndDerTrefferBleibtUnbewertet(): void
    {
        $this->llmEinsetzen(tageslimit: 1);
        $sichtung = $this->trefferMitProfilAnlegen();
        $this->em()->persist(new LlmVerbrauch($sichtung->getJobsuchender(), LlmZweck::Probe, 'claude-haiku-5-5', 1, 1, new \DateTimeImmutable('2026-12-10 09:00:00', new \DateTimeZone('Europe/Berlin'))));
        $this->em()->flush();

        $this->nachrichtSchicken(new TrefferBewerten((int) $sichtung->getId()));
        $this->workerLaufenLassen(1);

        self::assertSame([], $this->anbieter->anfragen, 'kein Call über das Limit');
        self::assertSame([], $this->bewerteteSichtungen());
        self::assertSame(0, $this->anzahlIn('async'), 'nicht wiederholt');
        self::assertSame(0, $this->anzahlIn('failed'));
    }

    /**
     * @return iterable<string, array{LlmFehlergrund}>
     */
    public static function voruebergehendeFehler(): iterable
    {
        yield 'keine Verbindung' => [LlmFehlergrund::Netz];
        yield 'Ratenlimit' => [LlmFehlergrund::Ratenlimit];
        yield 'Serverfehler' => [LlmFehlergrund::Serverfehler];
    }

    #[DataProvider('voruebergehendeFehler')]
    public function testVoruebergehenderFehlerDesAnbietersWirdVomMessengerWiederholt(LlmFehlergrund $grund): void
    {
        $this->anbieter->fehler = new LlmFehler($grund, 'vorübergehend');
        $this->llmEinsetzen();
        $sichtung = $this->trefferMitProfilAnlegen();

        $this->nachrichtSchicken(new TrefferBewerten((int) $sichtung->getId()));
        $this->workerLaufenLassen(4);

        self::assertCount(4, $this->anbieter->anfragen, 'ein Versuch und drei Wiederholungen');
        self::assertSame([], $this->bewerteteSichtungen());
        self::assertSame(1, $this->anzahlIn('failed'), 'nach den Wiederholungen im Failure-Transport');
    }

    public function testVoruebergehenderFehlerUndDannErfolgErgibtEineBewertung(): void
    {
        $this->anbieter->fehler = new LlmFehler(LlmFehlergrund::Serverfehler, 'HTTP 529 overloaded_error');
        $this->llmEinsetzen();
        $sichtung = $this->trefferMitProfilAnlegen();
        $this->nachrichtSchicken(new TrefferBewerten((int) $sichtung->getId()));

        $this->workerLaufenLassen(1);
        $this->anbieter->fehler = null;
        $this->workerLaufenLassen(1);

        self::assertCount(2, $this->anbieter->anfragen);
        self::assertSame([$sichtung->getId()], $this->bewerteteSichtungen());
        self::assertSame(0, $this->anzahlIn('async'));
        self::assertSame(0, $this->anzahlIn('failed'));
    }

    public function testUngueltigeAntwortWirdNichtWiederholt(): void
    {
        $this->anbieter->daten = self::antwort(['score' => 140]);
        $this->llmEinsetzen();
        $sichtung = $this->trefferMitProfilAnlegen();

        $this->nachrichtSchicken(new TrefferBewerten((int) $sichtung->getId()));
        $this->workerLaufenLassen(1);

        self::assertCount(1, $this->anbieter->anfragen, 'nur ein Call');
        self::assertSame([], $this->bewerteteSichtungen());
        self::assertSame(0, $this->anzahlIn('async'));
        self::assertSame(0, $this->anzahlIn('failed'));
    }

    /**
     * @return iterable<string, array{LlmFehlergrund}>
     */
    public static function dauerhafteFehler(): iterable
    {
        yield 'Antwort kein JSON' => [LlmFehlergrund::UngueltigeAntwort];
        yield 'abgeschnitten' => [LlmFehlergrund::Abgeschnitten];
        yield 'abgelehnt' => [LlmFehlergrund::Ablehnung];
        yield 'Zugang' => [LlmFehlergrund::Zugang];
        yield 'Anfrage' => [LlmFehlergrund::Anfrage];
    }

    #[DataProvider('dauerhafteFehler')]
    public function testUnbrauchbareAntwortDesAnbietersWirdNichtWiederholt(LlmFehlergrund $grund): void
    {
        $this->anbieter->fehler = new LlmFehler($grund, 'dauerhaft');
        $this->llmEinsetzen();
        $sichtung = $this->trefferMitProfilAnlegen();

        $this->nachrichtSchicken(new TrefferBewerten((int) $sichtung->getId()));
        $this->workerLaufenLassen(1);

        self::assertCount(1, $this->anbieter->anfragen, 'nur ein Call');
        self::assertSame(0, $this->anzahlIn('async'));
        self::assertSame(0, $this->anzahlIn('failed'));
    }

    /**
     * Ersetzt das LLM im Container durch eines mit der Attrappe; muss vor dem ersten Zugriff auf den Handler laufen.
     */
    private function llmEinsetzen(int $tageslimit = 300): void
    {
        $container = self::getContainer();
        $uhr = new MockClock(new \DateTimeImmutable(self::JETZT, new \DateTimeZone('Europe/Berlin')));
        $container->set(Llm::class, new Llm($this->anbieter, $container->get(LlmVerbrauchRepository::class), $uhr, new NullLogger(), $tageslimit));
    }

    private function handler(): TrefferBewertenMessageHandler
    {
        return self::getContainer()->get(TrefferBewertenMessageHandler::class);
    }

    private function nachrichtSchicken(object $nachricht): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch($nachricht);
    }

    private function workerLaufenLassen(int $limit): void
    {
        $kernel = self::$kernel;
        self::assertNotNull($kernel);
        $worker = new CommandTester((new Application($kernel))->find('messenger:consume'));
        $worker->execute(['receivers' => ['async'], '--limit' => $limit, '--time-limit' => 5, '--sleep' => 0.05]);
    }

    private function anzahlIn(string $transport): int
    {
        $transport = self::getContainer()->get('messenger.transport.'.$transport);
        self::assertInstanceOf(MessageCountAwareInterface::class, $transport);

        return $transport->getMessageCount();
    }

    /**
     * @return list<int|null> IDs der Sichtungen aller Bewertungen
     */
    private function bewerteteSichtungen(): array
    {
        $this->em()->clear();

        return array_map(
            static fn (Bewertung $bewertung): ?int => $bewertung->getSichtung()->getId(),
            self::getContainer()->get(BewertungRepository::class)->findBy([], ['id' => 'ASC']),
        );
    }

    private function trefferMitProfilAnlegen(): Sichtung
    {
        $jobsuchender = $this->jobsuchendenAnlegen('anna@example.org');
        $this->profilAnlegen($jobsuchender);

        $am = new \DateTimeImmutable('2026-12-01 10:00:00');
        $stelle = new Stelle('Muster GmbH', 'PHP-Entwickler', $am);
        $stelle->setBeschreibung('Wir suchen Verstärkung für Symfony.');
        $sichtung = new Sichtung($jobsuchender, $stelle, $am);
        $sichtung->ergebnisUebernehmen(new Sichtungsergebnis([1], []), $am);
        $this->em()->persist($stelle);
        $this->em()->persist($sichtung);
        $this->em()->flush();

        return $sichtung;
    }

    private function profilAnlegen(Jobsuchender $jobsuchender): void
    {
        $this->em()->persist(new Kandidatenprofil($jobsuchender, 'PHP und Symfony seit 2019', 'Hybrid', new \DateTimeImmutable()));
        $this->em()->flush();
    }

    private function bewertungAnlegen(Sichtung $sichtung): void
    {
        $this->em()->persist(new Bewertung($sichtung, Bewertungsantwort::pruefen(self::antwort()), 'claude-haiku-5-5', 1, new \DateTimeImmutable('2026-12-02 10:00:00')));
        $this->em()->flush();
    }

    /**
     * @param array<string, mixed> $ersetzen
     *
     * @return array<string, mixed>
     */
    private static function antwort(array $ersetzen = []): array
    {
        return array_replace([
            'score' => 78,
            'begruendung' => 'Symfony direkt gefragt.',
            'pro' => ['Symfony'],
            'contra' => ['Vor Ort'],
            'konfidenz' => 'hoch',
            'aus_text' => ['tech_stack' => ['PHP', 'Symfony']],
        ], $ersetzen);
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
