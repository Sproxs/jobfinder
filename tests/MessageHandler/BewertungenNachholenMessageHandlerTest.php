<?php

declare(strict_types=1);

namespace App\Tests\MessageHandler;

use App\Entity\Bewerbungsstand;
use App\Entity\Bewertung;
use App\Entity\Jobsuchender;
use App\Entity\Kandidatenprofil;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Message\BewertungenNachholen;
use App\MessageHandler\BewertungenNachholenMessageHandler;
use App\Repository\BewertungRepository;
use App\Repository\LlmVerbrauchRepository;
use App\Service\Bewertung\Bewertungsantwort;
use App\Service\Llm\Llm;
use App\Service\Llm\LlmAnfrage;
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
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;

/**
 * Stündliches Nachholen fehlender Bewertungen (Konzept § 3 „Bewerten und Nachholen“). Das LLM ist eine Attrappe,
 * die der Test im Container an die Stelle des echten Anbieters setzt.
 */
final class BewertungenNachholenMessageHandlerTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use JobsuchendeAnlegen;
    use TestzustandZuruecksetzen;

    private const string JETZT = '2026-12-10 14:00:00';

    private LlmAnbieterAttrappe $anbieter;

    protected function setUp(): void
    {
        $this->anbieter = new LlmAnbieterAttrappe(daten: self::antwort());
    }

    public function testBewertetTrefferOhneBewertungAeltesteZuerstOhneVerworfeneUndAbsagen(): void
    {
        $this->llmEinsetzen();
        $anna = $this->jobsuchenderMitProfil('anna@example.org');
        $bert = $this->jobsuchenderMitProfil('bert@example.org');
        $juenger = $this->trefferAnlegen($anna, 'Jüngerer Treffer', '2026-12-05 10:00:00');
        $aeltester = $this->trefferAnlegen($bert, 'Ältester Treffer', '2026-11-28 10:00:00');
        $aelter = $this->trefferAnlegen($anna, 'Älterer Treffer', '2026-12-01 10:00:00');
        $beworben = $this->trefferAnlegen($anna, 'Beworben', '2026-12-07 10:00:00', Bewerbungsstand::Beworben);
        $this->trefferAnlegen($anna, 'Verworfen', '2026-11-20 10:00:00', Bewerbungsstand::Verworfen);
        $this->trefferAnlegen($anna, 'Absage', '2026-11-20 10:00:00', Bewerbungsstand::Absage);
        $this->sichtungOhneTrefferAnlegen($anna);
        $schonBewertet = $this->trefferAnlegen($anna, 'Schon bewertet', '2026-11-20 10:00:00');
        $this->bewertungAnlegen($schonBewertet);

        $this->handler()(new BewertungenNachholen());

        self::assertSame(['Ältester Treffer', 'Älterer Treffer', 'Jüngerer Treffer', 'Beworben'], $this->titelDerAnfragen());
        self::assertSame(
            [$schonBewertet->getId(), $aeltester->getId(), $aelter->getId(), $juenger->getId(), $beworben->getId()],
            $this->bewerteteSichtungen(),
        );
    }

    public function testHoertAufWennDasTageslimitErreichtIst(): void
    {
        $this->llmEinsetzen(tageslimit: 2);
        $anna = $this->jobsuchenderMitProfil('anna@example.org');
        $dritter = $this->trefferAnlegen($anna, 'Dritter', '2026-12-03 10:00:00');
        $erster = $this->trefferAnlegen($anna, 'Erster', '2026-12-01 10:00:00');
        $zweiter = $this->trefferAnlegen($anna, 'Zweiter', '2026-12-02 10:00:00');

        $this->handler()(new BewertungenNachholen());

        self::assertSame(['Erster', 'Zweiter'], $this->titelDerAnfragen());
        self::assertSame([$erster->getId(), $zweiter->getId()], $this->bewerteteSichtungen());
        self::assertNotContains($dritter->getId(), $this->bewerteteSichtungen());
    }

    public function testDieNaechsteStundeMachtWeiterWoDasLimitAufgehoertHat(): void
    {
        $this->llmEinsetzen(tageslimit: 1);
        $anna = $this->jobsuchenderMitProfil('anna@example.org');
        $erster = $this->trefferAnlegen($anna, 'Erster', '2026-12-01 10:00:00');
        $zweiter = $this->trefferAnlegen($anna, 'Zweiter', '2026-12-02 10:00:00');
        $this->handler()(new BewertungenNachholen());

        // Am nächsten Tag ist das Limit wieder frei.
        self::ensureKernelShutdown();
        $this->llmEinsetzen(tageslimit: 1, jetzt: '2026-12-11 08:00:00');
        $this->handler()(new BewertungenNachholen());

        self::assertSame(['Erster', 'Zweiter'], $this->titelDerAnfragen());
        self::assertSame([$erster->getId(), $zweiter->getId()], $this->bewerteteSichtungen());
    }

    public function testOhneEingerichtetesLlmKeinCall(): void
    {
        $this->anbieter->eingerichtet = false;
        $this->llmEinsetzen();
        $this->trefferAnlegen($this->jobsuchenderMitProfil('anna@example.org'), 'Treffer', '2026-12-01 10:00:00');

        $this->handler()(new BewertungenNachholen());

        self::assertSame([], $this->anbieter->anfragen);
        self::assertSame([], $this->bewerteteSichtungen());
    }

    public function testUngueltigeAntwortenHaltenDieUebrigenNichtAuf(): void
    {
        $this->anbieter->daten = self::antwort(['score' => 140]);
        $this->llmEinsetzen();
        $anna = $this->jobsuchenderMitProfil('anna@example.org');
        $this->trefferAnlegen($anna, 'Erster', '2026-12-01 10:00:00');
        $this->trefferAnlegen($anna, 'Zweiter', '2026-12-02 10:00:00');

        $this->handler()(new BewertungenNachholen());

        self::assertSame(['Erster', 'Zweiter'], $this->titelDerAnfragen());
        self::assertSame([], $this->bewerteteSichtungen());
    }

    public function testVoruebergehenderFehlerBeendetDenLaufOhneFehlerDerNaechsteHoltNach(): void
    {
        $this->anbieter->fehler = new LlmFehler(LlmFehlergrund::Serverfehler, 'HTTP 529 overloaded_error');
        $this->llmEinsetzen();
        $anna = $this->jobsuchenderMitProfil('anna@example.org');
        $this->trefferAnlegen($anna, 'Erster', '2026-12-01 10:00:00');
        $this->trefferAnlegen($anna, 'Zweiter', '2026-12-02 10:00:00');

        $this->handler()(new BewertungenNachholen());

        self::assertSame(['Erster'], $this->titelDerAnfragen(), 'bei einem Ausfall des Anbieters nicht weiter Calls verbrauchen');
        self::assertSame([], $this->bewerteteSichtungen());
    }

    /**
     * @return iterable<string, array{LlmFehlergrund}>
     */
    public static function fehlerBeiJedemCall(): iterable
    {
        yield 'Zugang (Key ungültig)' => [LlmFehlergrund::Zugang];
        yield 'Anfrage (z. B. Schema abgelehnt, kein Guthaben)' => [LlmFehlergrund::Anfrage];
    }

    #[DataProvider('fehlerBeiJedemCall')]
    public function testFehlerDerJedenCallTrifftBeendetDenLauf(LlmFehlergrund $grund): void
    {
        $this->anbieter->fehler = new LlmFehler($grund, 'HTTP 4xx');
        $this->llmEinsetzen();
        $anna = $this->jobsuchenderMitProfil('anna@example.org');
        $this->trefferAnlegen($anna, 'Erster', '2026-12-01 10:00:00');
        $this->trefferAnlegen($anna, 'Zweiter', '2026-12-02 10:00:00');
        $this->trefferAnlegen($anna, 'Dritter', '2026-12-03 10:00:00');

        $this->handler()(new BewertungenNachholen());

        self::assertSame(['Erster'], $this->titelDerAnfragen(), 'ein Fehler, der jeden Call trifft, darf nicht das Tageslimit aufbrauchen');
        self::assertSame([], $this->bewerteteSichtungen());
    }

    /**
     * @return iterable<string, array{LlmFehlergrund}>
     */
    public static function fehlerNurDiesesTreffers(): iterable
    {
        yield 'Ablehnung' => [LlmFehlergrund::Ablehnung];
        yield 'abgeschnitten' => [LlmFehlergrund::Abgeschnitten];
        yield 'kein JSON-Objekt' => [LlmFehlergrund::UngueltigeAntwort];
    }

    #[DataProvider('fehlerNurDiesesTreffers')]
    public function testFehlerDerNurDiesenTrefferBetrifftHaeltDieUebrigenNichtAuf(LlmFehlergrund $grund): void
    {
        $this->anbieter->fehler = new LlmFehler($grund, 'unbrauchbar');
        $this->llmEinsetzen();
        $anna = $this->jobsuchenderMitProfil('anna@example.org');
        $this->trefferAnlegen($anna, 'Erster', '2026-12-01 10:00:00');
        $this->trefferAnlegen($anna, 'Zweiter', '2026-12-02 10:00:00');

        $this->handler()(new BewertungenNachholen());

        self::assertSame(['Erster', 'Zweiter'], $this->titelDerAnfragen());
    }

    public function testStartetNachDemZeitbudgetKeinenWeiterenCallDerRestKommtInDerNaechstenStunde(): void
    {
        $uhr = self::mockTime(new \DateTimeImmutable(self::JETZT, new \DateTimeZone('Europe/Berlin')));
        // Jeder Call dauert 2 Minuten: nach dem dritten ist das Zeitbudget von 5 Minuten verbraucht.
        $this->anbieter->beiAnfrage = static fn () => $uhr->sleep(120);
        $this->llmEinsetzen();
        $anna = $this->jobsuchenderMitProfil('anna@example.org');
        foreach (['Erster', 'Zweiter', 'Dritter', 'Vierter', 'Fünfter'] as $tag => $titel) {
            $this->trefferAnlegen($anna, $titel, \sprintf('2026-12-0%d 10:00:00', $tag + 1));
        }

        $this->handler()(new BewertungenNachholen());
        self::assertSame(['Erster', 'Zweiter', 'Dritter'], $this->titelDerAnfragen(), 'den Worker nicht länger als das Zeitbudget belegen');

        $uhr->sleep(3600);
        $this->handler()(new BewertungenNachholen());
        self::assertSame(['Erster', 'Zweiter', 'Dritter', 'Vierter', 'Fünfter'], $this->titelDerAnfragen());
        self::assertCount(5, $this->bewerteteSichtungen());
    }

    public function testErreichtesLimitLandetUeberDenWorkerNichtImFailureTransport(): void
    {
        $this->llmEinsetzen(tageslimit: 0);
        $this->trefferAnlegen($this->jobsuchenderMitProfil('anna@example.org'), 'Treffer', '2026-12-01 10:00:00');

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new BewertungenNachholen());
        $kernel = self::$kernel;
        self::assertNotNull($kernel);
        (new CommandTester((new Application($kernel))->find('messenger:consume')))
            ->execute(['receivers' => ['async'], '--limit' => 1, '--time-limit' => 5, '--sleep' => 0.05]);

        self::assertSame([], $this->anbieter->anfragen);
        self::assertSame([], $this->bewerteteSichtungen());
        foreach (['async', 'failed'] as $name) {
            $transport = self::getContainer()->get('messenger.transport.'.$name);
            self::assertInstanceOf(MessageCountAwareInterface::class, $transport);
            self::assertSame(0, $transport->getMessageCount(), $name);
        }
    }

    /**
     * Ersetzt das LLM im Container durch eines mit der Attrappe; muss vor dem ersten Zugriff auf den Handler laufen.
     */
    private function llmEinsetzen(int $tageslimit = 300, string $jetzt = self::JETZT): void
    {
        $container = self::getContainer();
        $uhr = new MockClock(new \DateTimeImmutable($jetzt, new \DateTimeZone('Europe/Berlin')));
        $container->set(Llm::class, new Llm($this->anbieter, $container->get(LlmVerbrauchRepository::class), $uhr, new NullLogger(), $tageslimit));
    }

    private function handler(): BewertungenNachholenMessageHandler
    {
        return self::getContainer()->get(BewertungenNachholenMessageHandler::class);
    }

    /**
     * @return list<string> Titel der Stellen in den Anfragen ans LLM, in Reihenfolge
     */
    private function titelDerAnfragen(): array
    {
        return array_map(static function (LlmAnfrage $anfrage): string {
            self::assertSame(1, preg_match('#<titel>(.*)</titel>#', $anfrage->eingabe, $treffer));

            return $treffer[1] ?? '';
        }, $this->anbieter->anfragen);
    }

    /**
     * @return list<int|null> IDs der Sichtungen aller Bewertungen, in der Reihenfolge ihres Entstehens
     */
    private function bewerteteSichtungen(): array
    {
        $this->em()->clear();

        return array_map(
            static fn (Bewertung $bewertung): ?int => $bewertung->getSichtung()->getId(),
            self::getContainer()->get(BewertungRepository::class)->findBy([], ['id' => 'ASC']),
        );
    }

    private function jobsuchenderMitProfil(string $email): Jobsuchender
    {
        $jobsuchender = $this->jobsuchendenAnlegen($email);
        $this->em()->persist(new Kandidatenprofil($jobsuchender, 'PHP und Symfony seit 2019', 'Hybrid', new \DateTimeImmutable()));
        $this->em()->flush();

        return $jobsuchender;
    }

    private function trefferAnlegen(Jobsuchender $jobsuchender, string $titel, string $trefferSeit, Bewerbungsstand $stand = Bewerbungsstand::Neu): Sichtung
    {
        $am = new \DateTimeImmutable($trefferSeit);
        $stelle = new Stelle('Muster GmbH', $titel, $am);
        $sichtung = new Sichtung($jobsuchender, $stelle, $am);
        $sichtung->ergebnisUebernehmen(new Sichtungsergebnis([1], []), $am);
        if (Bewerbungsstand::Neu !== $stand) {
            $sichtung->standWechseln($stand, $am);
        }
        $this->em()->persist($stelle);
        $this->em()->persist($sichtung);
        $this->em()->flush();

        return $sichtung;
    }

    private function sichtungOhneTrefferAnlegen(Jobsuchender $jobsuchender): void
    {
        $am = new \DateTimeImmutable('2026-11-20 10:00:00');
        $stelle = new Stelle('Muster GmbH', 'Kein Treffer', $am);
        $sichtung = new Sichtung($jobsuchender, $stelle, $am);
        $sichtung->ergebnisUebernehmen(new Sichtungsergebnis([], []), $am);
        $this->em()->persist($stelle);
        $this->em()->persist($sichtung);
        $this->em()->flush();
    }

    private function bewertungAnlegen(Sichtung $sichtung): void
    {
        $this->em()->persist(new Bewertung($sichtung, Bewertungsantwort::pruefen(self::antwort()), 'claude-haiku-5-5', 1, new \DateTimeImmutable('2026-11-21 10:00:00')));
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
            'contra' => [],
            'konfidenz' => 'hoch',
            'aus_text' => [],
        ], $ersetzen);
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
