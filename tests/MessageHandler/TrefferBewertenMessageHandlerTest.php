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
use App\Service\Bewertung\Bewertungsantwort;
use App\Service\Llm\ApiKeyVerschluesselung;
use App\Service\Llm\Llm;
use App\Service\Llm\LlmFehler;
use App\Service\Llm\LlmFehlergrund;
use App\Service\Sichtung\Sichtungsergebnis;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\LlmAnbieterAttrappe;
use App\Tests\LlmBauen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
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
    use LlmBauen;
    use TestzustandZuruecksetzen;
    use ClockSensitiveTrait;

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
        self::assertSame([self::TEST_API_KEY], $this->anbieter->apiKeys, 'mit dem Key des Jobsuchenden');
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

    public function testOhneApiKeyKeinCallUndKeinFehler(): void
    {
        $this->llmEinsetzen();
        $sichtung = $this->trefferMitProfilAnlegen(apiKey: false);

        $this->ohneCallUndOhneFehlerErwartet($sichtung);
    }

    public function testMitUngueltigemApiKeyKeinCallUndKeinFehler(): void
    {
        $this->llmEinsetzen();
        $sichtung = $this->trefferMitProfilAnlegen();
        $sichtung->getJobsuchender()->apiKeyUngueltigMarkieren(new \DateTimeImmutable('2026-12-05 10:00:00'));
        $this->em()->flush();

        $this->ohneCallUndOhneFehlerErwartet($sichtung);
    }

    public function testEinNichtEntschluesselbarerApiKeyGiltAlsNeuEingebenOhneCallUndOhneFehler(): void
    {
        $this->llmEinsetzen();
        $sichtung = $this->trefferMitProfilAnlegen(apiKey: false);
        $fremd = new ApiKeyVerschluesselung(base64_encode(str_repeat('x', 32)));
        $sichtung->getJobsuchender()->apiKeyHinterlegen($fremd->verschluesseln(self::TEST_API_KEY), new \DateTimeImmutable(self::TEST_API_KEY_HINTERLEGT_AM));
        $this->em()->flush();

        $this->ohneCallUndOhneFehlerErwartet($sichtung);
    }

    public function testEinTrefferVonVorDemHinterlegenDesKeysWirdNichtAutomatischBewertet(): void
    {
        $this->llmEinsetzen();
        // Treffer seit 01.12.2026 10:00
        $sichtung = $this->trefferMitProfilAnlegen(keyAm: '2026-12-01 10:00:00');

        $this->ohneCallUndOhneFehlerErwartet($sichtung);

        // Mit einem Key von kurz vor dem Treffer wird er bewertet
        $jobsuchender = $this->em()->find(Jobsuchender::class, $sichtung->getJobsuchender()->getId());
        self::assertNotNull($jobsuchender);
        $this->apiKeyHinterlegen($jobsuchender, self::TEST_API_KEY, '2026-12-01 09:59:59');
        $this->handler()(new TrefferBewerten((int) $sichtung->getId()));
        self::assertSame([$sichtung->getId()], $this->bewerteteSichtungen());
    }

    public function testAufgebrauchtesGuthabenLandetNichtImFailureTransportUndDerTrefferBleibtUnbewertet(): void
    {
        $this->anbieter->fehler = new LlmFehler(LlmFehlergrund::GuthabenAufgebraucht, 'HTTP 400 – Your credit balance is too low');
        $this->llmEinsetzen();
        $sichtung = $this->trefferMitProfilAnlegen();

        $this->nachrichtSchicken(new TrefferBewerten((int) $sichtung->getId()));
        $this->workerLaufenLassen(1);

        self::assertCount(1, $this->anbieter->anfragen);
        self::assertSame([], $this->bewerteteSichtungen());
        self::assertSame(0, $this->anzahlIn('async'), 'nicht wiederholt');
        self::assertSame(0, $this->anzahlIn('failed'));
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
        self::mockTime(new \DateTimeImmutable(self::JETZT, new \DateTimeZone('Europe/Berlin')));
        self::getContainer()->set(Llm::class, $this->llmBauen($this->anbieter, $tageslimit));
    }

    /**
     * Über den Worker: kein Call, keine Bewertung, keine Wiederholung und nichts im Failure-Transport.
     */
    private function ohneCallUndOhneFehlerErwartet(Sichtung $sichtung): void
    {
        $this->nachrichtSchicken(new TrefferBewerten((int) $sichtung->getId()));
        $this->workerLaufenLassen(1);

        self::assertSame([], $this->anbieter->anfragen);
        self::assertSame([], $this->bewerteteSichtungen());
        self::assertSame(0, $this->anzahlIn('async'));
        self::assertSame(0, $this->anzahlIn('failed'));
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

    /**
     * Treffer seit 01.12.2026 10:00 eines Jobsuchenden mit Kandidatenprofil und, wenn gewünscht, API-Key.
     */
    private function trefferMitProfilAnlegen(bool $apiKey = true, string $keyAm = self::TEST_API_KEY_HINTERLEGT_AM): Sichtung
    {
        $jobsuchender = $this->jobsuchendenAnlegen('anna@example.org');
        $this->profilAnlegen($jobsuchender);
        if ($apiKey) {
            $this->apiKeyHinterlegen($jobsuchender, self::TEST_API_KEY, $keyAm);
        }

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
            'datengrundlage' => 'gut',
            'aus_text' => ['tech_stack' => ['PHP', 'Symfony']],
        ], $ersetzen);
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
