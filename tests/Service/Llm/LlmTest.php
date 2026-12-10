<?php

declare(strict_types=1);

namespace App\Tests\Service\Llm;

use App\Entity\Jobsuchender;
use App\Entity\LlmVerbrauch;
use App\Entity\LlmZweck;
use App\Repository\LlmVerbrauchRepository;
use App\Service\Llm\AnthropicLlmAnbieter;
use App\Service\Llm\Llm;
use App\Service\Llm\LlmAnbieter;
use App\Service\Llm\LlmAnfrage;
use App\Service\Llm\LlmFehler;
use App\Service\Llm\LlmFehlergrund;
use App\Service\Llm\TageslimitErreicht;
use App\Service\Llm\Tokenverbrauch;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\LlmAnbieterAttrappe;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Tageslimit und Protokoll aller LLM-Calls (Konzept § 4.6, #87).
 */
final class LlmTest extends KernelTestCase
{
    use TestzustandZuruecksetzen;
    use JobsuchendeAnlegen;
    use ClockSensitiveTrait;

    private const string BERLIN = 'Europe/Berlin';

    private EntityManagerInterface $em;
    private LlmAnbieterAttrappe $anbieter;
    private Jobsuchender $jobsuchender;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->anbieter = new LlmAnbieterAttrappe();
        $this->jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');
        self::mockTime(new \DateTimeImmutable('2026-12-10 14:00:00', new \DateTimeZone(self::BERLIN)));
    }

    public function testJederCallSchreibtDenVerbrauch(): void
    {
        $this->anbieter->modell = 'claude-haiku-5-5';
        $this->anbieter->inputTokens = 4812;
        $this->anbieter->outputTokens = 587;

        $antwort = $this->llm()->anfragen($this->anfrage(LlmZweck::Bewerten));

        self::assertSame(['antwort' => 'Hallo'], $antwort->daten);
        self::assertCount(1, $this->anbieter->anfragen);
        $eintraege = $this->verbrauch();
        self::assertCount(1, $eintraege);
        $eintrag = $eintraege[0];
        self::assertSame($this->jobsuchender->getId(), $eintrag->getJobsuchender()->getId());
        self::assertSame(LlmZweck::Bewerten, $eintrag->getZweck());
        self::assertSame('claude-haiku-5-5', $eintrag->getModell());
        self::assertSame(4812, $eintrag->getInputTokens());
        self::assertSame(587, $eintrag->getOutputTokens());
        self::assertEquals(new \DateTimeImmutable('2026-12-10 14:00:00', new \DateTimeZone(self::BERLIN)), $eintrag->getAm());
    }

    public function testWirdDerJobsuchendeGeloeschtVerschwindetSeinVerbrauch(): void
    {
        $this->llm()->anfragen($this->anfrage(LlmZweck::Bewerten));
        self::assertCount(1, $this->verbrauch());

        $this->em->createQuery('DELETE FROM '.Jobsuchender::class.' j WHERE j.id = :id')
            ->setParameter('id', $this->jobsuchender->getId())
            ->execute();

        self::assertSame([], $this->verbrauch());
    }

    public function testEineUnbrauchbareAntwortWirdTrotzdemProtokolliert(): void
    {
        $this->anbieter->fehler = new LlmFehler(LlmFehlergrund::Abgeschnitten, 'max_tokens', new Tokenverbrauch('claude-haiku-5-5', 5000, 2048));

        try {
            $this->llm()->anfragen($this->anfrage(LlmZweck::Bewerten));
            self::fail('LlmFehler erwartet');
        } catch (LlmFehler $e) {
            self::assertSame(LlmFehlergrund::Abgeschnitten, $e->grund);
        }

        $eintraege = $this->verbrauch();
        self::assertCount(1, $eintraege);
        self::assertSame(5000, $eintraege[0]->getInputTokens());
        self::assertSame(2048, $eintraege[0]->getOutputTokens());
        self::assertSame(LlmZweck::Bewerten, $eintraege[0]->getZweck());
    }

    /**
     * @return iterable<string, array{LlmFehlergrund}>
     */
    public static function fehlerOhneAntwort(): iterable
    {
        yield 'Netz' => [LlmFehlergrund::Netz];
        yield '429' => [LlmFehlergrund::Ratenlimit];
        yield '5xx' => [LlmFehlergrund::Serverfehler];
        yield '401' => [LlmFehlergrund::Zugang];
        yield '4xx' => [LlmFehlergrund::Anfrage];
    }

    #[DataProvider('fehlerOhneAntwort')]
    public function testAuchEinCallOhneAntwortWirdMitNullTokensProtokolliert(LlmFehlergrund $grund): void
    {
        $this->anbieter->modell = 'claude-haiku-5-5';
        $this->anbieter->fehler = new LlmFehler($grund, 'Einzelheiten');

        try {
            $this->llm()->anfragen($this->anfrage(LlmZweck::Bewerten));
            self::fail('LlmFehler erwartet');
        } catch (LlmFehler $e) {
            self::assertSame($grund, $e->grund);
        }

        $eintraege = $this->verbrauch();
        self::assertCount(1, $eintraege);
        $eintrag = $eintraege[0];
        self::assertSame($this->jobsuchender->getId(), $eintrag->getJobsuchender()->getId());
        self::assertSame(LlmZweck::Bewerten, $eintrag->getZweck());
        self::assertSame('claude-haiku-5-5', $eintrag->getModell());
        self::assertSame(0, $eintrag->getInputTokens());
        self::assertSame(0, $eintrag->getOutputTokens());
        self::assertEquals(new \DateTimeImmutable('2026-12-10 14:00:00', new \DateTimeZone(self::BERLIN)), $eintrag->getAm());
    }

    public function testEinCallOhneAntwortZaehltFuerDasTageslimit(): void
    {
        $llm = $this->llm(tageslimit: 1);
        $this->anbieter->fehler = new LlmFehler(LlmFehlergrund::Serverfehler, 'HTTP 529');
        try {
            $llm->anfragen($this->anfrage(LlmZweck::Bewerten));
            self::fail('LlmFehler erwartet');
        } catch (LlmFehler) {
        }
        $this->anbieter->fehler = null;

        $this->expectException(TageslimitErreicht::class);
        try {
            $llm->anfragen($this->anfrage(LlmZweck::Bewerten));
        } finally {
            self::assertCount(1, $this->anbieter->anfragen);
        }
    }

    public function testOhneApiKeyFindetKeinCallStatt(): void
    {
        $this->anbieter->eingerichtet = false;

        try {
            $this->llm()->anfragen($this->anfrage(LlmZweck::Bewerten));
            self::fail('LlmFehler erwartet');
        } catch (LlmFehler $e) {
            self::assertSame(LlmFehlergrund::NichtEingerichtet, $e->grund);
        }

        self::assertSame([], $this->anbieter->anfragen);
        self::assertSame([], $this->verbrauch());
    }

    public function testIstDasTageslimitErreichtFindetKeinCallStatt(): void
    {
        $llm = $this->llm(tageslimit: 2);
        $llm->anfragen($this->anfrage(LlmZweck::Bewerten));
        $llm->anfragen($this->anfrage(LlmZweck::Bewerten));

        try {
            $llm->anfragen($this->anfrage(LlmZweck::Bewerten));
            self::fail('TageslimitErreicht erwartet');
        } catch (TageslimitErreicht $e) {
            self::assertSame(2, $e->tageslimit);
        }

        self::assertCount(2, $this->anbieter->anfragen);
        self::assertCount(2, $this->verbrauch());
    }

    public function testDasTageslimitGiltFuerAlleZweckeUndAlleJobsuchendenZusammen(): void
    {
        $andere = $this->jobsuchendenAnlegen('andere@example.org');
        $this->verbrauchAnlegen('2026-12-10 08:00:00', LlmZweck::Vorausfuellen, $andere);
        $this->verbrauchAnlegen('2026-12-10 09:00:00', LlmZweck::Probe);

        $this->expectException(TageslimitErreicht::class);
        try {
            $this->llm(tageslimit: 2)->anfragen($this->anfrage(LlmZweck::Bewerten));
        } finally {
            self::assertSame([], $this->anbieter->anfragen);
        }
    }

    public function testCallsVomVortagZaehlenNicht(): void
    {
        $this->verbrauchAnlegen('2026-12-09 23:59:00', LlmZweck::Bewerten);
        $this->verbrauchAnlegen('2026-12-09 10:00:00', LlmZweck::Bewerten);

        $this->llm(tageslimit: 1)->anfragen($this->anfrage(LlmZweck::Bewerten));

        self::assertCount(1, $this->anbieter->anfragen);
    }

    public function testDerKalendertagGiltInEuropeBerlin(): void
    {
        // 00:30 in Berlin ist 23:30 UTC am Vortag. Ein Call um 23:45 Berliner Zeit gehört zum Vortag,
        // obwohl er in UTC (22:45) am selben Tag wie „jetzt“ liegt.
        self::mockTime(new \DateTimeImmutable('2026-12-10 00:30:00', new \DateTimeZone(self::BERLIN)));
        $this->verbrauchAnlegen('2026-12-09 23:45:00', LlmZweck::Bewerten);

        $this->llm(tageslimit: 1)->anfragen($this->anfrage(LlmZweck::Bewerten));
        self::assertCount(1, $this->anbieter->anfragen);

        // 00:10 Berliner Zeit ist 23:10 UTC am Vortag und zählt trotzdem zu heute
        $this->em->clear();
        $this->verbrauchLeeren();
        $this->verbrauchAnlegen('2026-12-10 00:10:00', LlmZweck::Bewerten);

        $this->expectException(TageslimitErreicht::class);
        $this->llm(tageslimit: 1)->anfragen($this->anfrage(LlmZweck::Bewerten));
    }

    public function testDieZeitzoneVonPhpSpieltFuerDenKalendertagKeineRolle(): void
    {
        $vorher = date_default_timezone_get();
        date_default_timezone_set('UTC');
        try {
            self::mockTime(new \DateTimeImmutable('2026-12-10 00:30:00', new \DateTimeZone(self::BERLIN)));
            $this->verbrauchAnlegen('2026-12-09 23:45:00', LlmZweck::Bewerten);

            $this->llm(tageslimit: 1)->anfragen($this->anfrage(LlmZweck::Bewerten));

            self::assertCount(1, $this->anbieter->anfragen);
            self::assertCount(2, $this->verbrauch());
        } finally {
            date_default_timezone_set($vorher);
        }
    }

    public function testDasLimitNullSperrtJedenCall(): void
    {
        $this->expectException(TageslimitErreicht::class);
        try {
            $this->llm(tageslimit: 0)->anfragen($this->anfrage(LlmZweck::Bewerten));
        } finally {
            self::assertSame([], $this->anbieter->anfragen);
        }
    }

    public function testDerDienstImContainerNutztDenEingestelltenAnbieter(): void
    {
        self::getContainer()->set(LlmAnbieter::class, $this->anbieter);

        self::getContainer()->get(Llm::class)->anfragen($this->anfrage(LlmZweck::Bewerten));

        self::assertCount(1, $this->anbieter->anfragen);
        self::assertCount(1, $this->verbrauch());
        self::assertSame(300, self::getContainer()->get(Llm::class)->tageslimit(), 'Standard laut .env');
    }

    /**
     * @return iterable<string, array{MockResponse}>
     */
    public static function fehlerDesAnbieters(): iterable
    {
        $key = AnthropicLlmAnbieterTest::KEY;
        yield 'Netz' => [new MockResponse('', ['error' => 'Could not resolve host: api.anthropic.com'])];
        yield '429' => [AnthropicLlmAnbieterTest::fehlerantwort(429, 'rate_limit_error', 'zu viele Anfragen')];
        yield '500' => [AnthropicLlmAnbieterTest::fehlerantwort(500, 'api_error', 'Internal server error')];
        yield '529' => [AnthropicLlmAnbieterTest::fehlerantwort(529, 'overloaded_error', 'Overloaded')];
        yield '401 mit zitiertem Key' => [AnthropicLlmAnbieterTest::fehlerantwort(401, 'authentication_error', 'invalid x-api-key '.$key)];
        yield 'Ablehnung' => [AnthropicLlmAnbieterTest::nachricht('', stopReason: 'refusal')];
        yield 'abgeschnitten' => [AnthropicLlmAnbieterTest::nachricht('{"a":', stopReason: 'max_tokens')];
        yield 'kein JSON' => [AnthropicLlmAnbieterTest::nachricht('Hallo')];
    }

    #[DataProvider('fehlerDesAnbieters')]
    public function testDerApiKeyStehtInKeinemLogEintrag(MockResponse $antwort): void
    {
        $key = AnthropicLlmAnbieterTest::KEY;
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $eintraege = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->eintraege[] = $message.' '.json_encode($context, \JSON_THROW_ON_ERROR);
            }
        };
        $anbieter = new AnthropicLlmAnbieter(new MockHttpClient($antwort), $key, 'claude-haiku-5-5', 0);
        $llm = new Llm($anbieter, self::getContainer()->get(LlmVerbrauchRepository::class), self::getContainer()->get(ClockInterface::class), $logger, 300);

        try {
            $llm->anfragen($this->anfrage(LlmZweck::Bewerten));
            self::fail('LlmFehler erwartet');
        } catch (LlmFehler $e) {
            self::assertStringNotContainsString($key, $e->getMessage());
            self::assertStringNotContainsString($key, (string) $e);
        }

        self::assertNotSame([], $logger->eintraege, 'der Fehler wird geloggt');
        foreach ($logger->eintraege as $eintrag) {
            self::assertStringNotContainsString($key, $eintrag);
        }
    }

    private function llm(int $tageslimit = 300): Llm
    {
        return new Llm(
            $this->anbieter,
            self::getContainer()->get(LlmVerbrauchRepository::class),
            self::getContainer()->get(ClockInterface::class),
            new NullLogger(),
            $tageslimit,
        );
    }

    private function anfrage(LlmZweck $zweck): LlmAnfrage
    {
        return new LlmAnfrage('Du bewertest Stellen.', 'Stelle: …', ['type' => 'object'], $zweck, $this->jobsuchender);
    }

    /**
     * Legt einen Call zum angegebenen Zeitpunkt (Berliner Zeit) an.
     */
    private function verbrauchAnlegen(string $berlinerZeit, LlmZweck $zweck, ?Jobsuchender $jobsuchender = null): void
    {
        $am = new \DateTimeImmutable($berlinerZeit, new \DateTimeZone(self::BERLIN));
        // nach $this->em->clear() ist $this->jobsuchender nicht mehr verwaltet
        $jobsuchender ??= $this->em->getReference(Jobsuchender::class, $this->jobsuchender->getId());
        self::assertNotNull($jobsuchender);
        $this->em->persist(new LlmVerbrauch($jobsuchender, $zweck, 'claude-haiku-5-5', 100, 10, $am));
        $this->em->flush();
    }

    private function verbrauchLeeren(): void
    {
        $this->em->createQuery('DELETE FROM '.LlmVerbrauch::class)->execute();
    }

    /**
     * @return list<LlmVerbrauch>
     */
    private function verbrauch(): array
    {
        $this->em->clear();

        return self::getContainer()->get(LlmVerbrauchRepository::class)->findBy([], ['id' => 'ASC']);
    }
}
