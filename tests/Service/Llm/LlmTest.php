<?php

declare(strict_types=1);

namespace App\Tests\Service\Llm;

use App\Entity\Jobsuchender;
use App\Entity\LlmVerbrauch;
use App\Entity\LlmZweck;
use App\Repository\LlmVerbrauchRepository;
use App\Service\Llm\AnthropicLlmAnbieter;
use App\Service\Llm\ApiKeyVerschluesselung;
use App\Service\Llm\ApiKeyZustand;
use App\Service\Llm\GuthabenAufgebraucht;
use App\Service\Llm\Llm;
use App\Service\Llm\LlmAnbieter;
use App\Service\Llm\LlmAnfrage;
use App\Service\Llm\LlmFehler;
use App\Service\Llm\LlmFehlergrund;
use App\Service\Llm\TageslimitErreicht;
use App\Service\Llm\Tokenverbrauch;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\LlmAnbieterAttrappe;
use App\Tests\LlmBauen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\AbstractLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Eigener API-Key und eigenes Tageslimit je Jobsuchendem und Protokoll aller LLM-Calls (Konzept § 4.6, #87, #118,
 * ADR 0006).
 */
final class LlmTest extends KernelTestCase
{
    use TestzustandZuruecksetzen;
    use JobsuchendeAnlegen;
    use LlmBauen;
    use ClockSensitiveTrait;

    private const string KEY_ANNA = 'sk-ant-api03-anna-0123456789abcdefghijklmnopqrstuvwxyz';
    private const string KEY_BERT = 'sk-ant-api03-bert-9876543210zyxwvutsrqponmlkjihgfedcba';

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
        $this->apiKeyHinterlegen($this->jobsuchender, self::KEY_ANNA);
        self::mockTime(new \DateTimeImmutable('2026-12-10 14:00:00', new \DateTimeZone(self::BERLIN)));
    }

    public function testJederCallGehtMitDemKeyDesJobsuchendenDerAnfrageRaus(): void
    {
        $bert = $this->jobsuchendenAnlegen('bert@example.org');
        $this->apiKeyHinterlegen($bert, self::KEY_BERT);
        $llm = $this->llm();

        $llm->anfragen($this->anfrage(LlmZweck::Bewerten));
        $llm->anfragen($this->anfrage(LlmZweck::Bewerten, $bert));
        $llm->anfragen($this->anfrage(LlmZweck::Probe));

        self::assertSame([self::KEY_ANNA, self::KEY_BERT, self::KEY_ANNA], $this->anbieter->apiKeys);
    }

    public function testDerKeyWirdBeiJedemCallFrischAusDemJobsuchendenGelesen(): void
    {
        $llm = $this->llm();
        $llm->anfragen($this->anfrage(LlmZweck::Bewerten));

        // Ein neu hinterlegter Key gilt ab dem nächsten Call, ohne dass das LLM neu entsteht
        $this->apiKeyHinterlegen($this->jobsuchender, self::KEY_BERT);
        $llm->anfragen($this->anfrage(LlmZweck::Bewerten));

        self::assertSame([self::KEY_ANNA, self::KEY_BERT], $this->anbieter->apiKeys);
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
        $ohneKey = $this->jobsuchendenAnlegen('ohne-key@example.org');
        $llm = $this->llm();

        self::assertSame(ApiKeyZustand::Fehlt, $llm->zustand($ohneKey)->eigenerKey);
        self::assertFalse($llm->istEingerichtet($ohneKey));
        $this->keinCallErwartet($llm, $this->anfrage(LlmZweck::Bewerten, $ohneKey), ApiKeyZustand::Fehlt);
    }

    public function testMitUngueltigemKeyFindetKeinCallStatt(): void
    {
        $this->jobsuchender->apiKeyUngueltigMarkieren(new \DateTimeImmutable('2026-12-09 10:00:00'));
        $this->em->flush();
        $llm = $this->llm();

        self::assertSame(ApiKeyZustand::Ungueltig, $llm->zustand($this->jobsuchender)->eigenerKey);
        self::assertFalse($llm->istEingerichtet($this->jobsuchender));
        $this->keinCallErwartet($llm, $this->anfrage(LlmZweck::Bewerten), ApiKeyZustand::Ungueltig);
    }

    public function testEinNichtEntschluesselbarerKeyGiltAlsNeuEingebenOhneCall(): void
    {
        // Verschlüsselt mit einem anderen Server-Schlüssel, z. B. nach einer Wiederherstellung auf einem anderen Server
        $fremd = new ApiKeyVerschluesselung(base64_encode(str_repeat('x', 32)));
        $this->jobsuchender->apiKeyHinterlegen($fremd->verschluesseln(self::KEY_ANNA), new \DateTimeImmutable('2026-12-01 10:00:00'));
        $this->em->flush();
        $llm = $this->llm();

        self::assertSame(ApiKeyZustand::NeuEingeben, $llm->zustand($this->jobsuchender)->eigenerKey);
        self::assertFalse($llm->istEingerichtet($this->jobsuchender));
        $fehler = $this->keinCallErwartet($llm, $this->anfrage(LlmZweck::Bewerten), ApiKeyZustand::NeuEingeben);
        self::assertStringContainsString('neu eingeben', $fehler->getMessage());
        self::assertNull($this->jobsuchenderNeuGeladen()->getApiKeyUngueltigSeit(), 'nicht als ungültig markiert, nur „neu eingeben“');
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function zugangVerweigert(): iterable
    {
        yield '401' => [401];
        yield '403' => [403];
    }

    #[DataProvider('zugangVerweigert')]
    public function testMeldetAnthropicZugangVerweigertWirdDerKeyUngueltigUndEsGehtKeinWeitererCallRaus(int $status): void
    {
        $bert = $this->jobsuchendenAnlegen('bert@example.org');
        $this->apiKeyHinterlegen($bert, self::KEY_BERT);
        $llm = $this->llm();
        $this->anbieter->fehler = new LlmFehler(LlmFehlergrund::Zugang, 'HTTP '.$status);

        try {
            $llm->anfragen($this->anfrage(LlmZweck::Bewerten));
            self::fail('LlmFehler erwartet');
        } catch (LlmFehler $e) {
            self::assertSame(LlmFehlergrund::Zugang, $e->grund);
        }

        $jobsuchender = $this->jobsuchenderNeuGeladen();
        self::assertSame((new \DateTimeImmutable('2026-12-10 14:00:00', new \DateTimeZone(self::BERLIN)))->getTimestamp(), $jobsuchender->getApiKeyUngueltigSeit()?->getTimestamp());
        self::assertSame(ApiKeyZustand::Ungueltig, $llm->zustand($jobsuchender)->eigenerKey);

        // Kein weiterer Versuch für ihn, auch wenn Anthropic inzwischen wieder annähme
        $this->anbieter->fehler = null;
        $this->keinCallErwartet($llm, $this->anfrage(LlmZweck::Bewerten, $jobsuchender), ApiKeyZustand::Ungueltig, bisher: 1);

        // Der andere Jobsuchende ist nicht betroffen
        $llm->anfragen($this->anfrage(LlmZweck::Bewerten, $this->em->find(Jobsuchender::class, $bert->getId())));
        self::assertSame([self::KEY_ANNA, self::KEY_BERT], $this->anbieter->apiKeys);
    }

    public function testEinNeuHinterlegterKeyHebtUngueltigAuf(): void
    {
        $this->anbieter->fehler = new LlmFehler(LlmFehlergrund::Zugang, 'HTTP 401');
        $llm = $this->llm();
        try {
            $llm->anfragen($this->anfrage(LlmZweck::Bewerten));
        } catch (LlmFehler) {
        }
        $this->anbieter->fehler = null;

        $jobsuchender = $this->jobsuchenderNeuGeladen();
        $this->apiKeyHinterlegen($jobsuchender, self::KEY_BERT);
        $llm->anfragen($this->anfrage(LlmZweck::Bewerten, $jobsuchender));

        self::assertSame([self::KEY_ANNA, self::KEY_BERT], $this->anbieter->apiKeys);
    }

    public function testAufgebrauchtesGuthabenPausiertDenJobsuchendenBisZumNaechstenTag(): void
    {
        $bert = $this->jobsuchendenAnlegen('bert@example.org');
        $this->apiKeyHinterlegen($bert, self::KEY_BERT);
        $llm = $this->llm();
        $this->anbieter->fehler = new LlmFehler(LlmFehlergrund::GuthabenAufgebraucht, 'HTTP 400 invalid_request_error – Your credit balance is too low');

        try {
            $llm->anfragen($this->anfrage(LlmZweck::Bewerten));
            self::fail('GuthabenAufgebraucht erwartet');
        } catch (GuthabenAufgebraucht) {
        }
        self::assertCount(1, $this->verbrauch(), 'der gescheiterte Call steht im Protokoll');
        self::assertNull($this->jobsuchenderNeuGeladen()->getApiKeyUngueltigSeit(), 'der Key bleibt gültig');
        $jobsuchender = $this->jobsuchenderNeuGeladen();
        self::assertTrue($llm->guthabenAufgebraucht($jobsuchender));

        // Am selben Tag kein weiterer Versuch für ihn …
        $this->anbieter->fehler = null;
        try {
            $llm->anfragen($this->anfrage(LlmZweck::Bewerten, $jobsuchender));
            self::fail('GuthabenAufgebraucht erwartet');
        } catch (GuthabenAufgebraucht) {
        }
        self::assertCount(1, $this->anbieter->anfragen);

        // … der andere Jobsuchende ist nicht betroffen …
        $llm->anfragen($this->anfrage(LlmZweck::Bewerten, $this->em->find(Jobsuchender::class, $bert->getId())));
        self::assertSame([self::KEY_ANNA, self::KEY_BERT], $this->anbieter->apiKeys);

        // … und ab 00:00 (Europe/Berlin) wird es wieder versucht
        self::mockTime(new \DateTimeImmutable('2026-12-11 00:00:00', new \DateTimeZone(self::BERLIN)));
        self::assertFalse($llm->guthabenAufgebraucht($jobsuchender));
        $llm->anfragen($this->anfrage(LlmZweck::Bewerten, $jobsuchender));
        self::assertSame([self::KEY_ANNA, self::KEY_BERT, self::KEY_ANNA], $this->anbieter->apiKeys);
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

    public function testDasTageslimitGiltFuerAlleZweckeEinesJobsuchenden(): void
    {
        $this->verbrauchAnlegen('2026-12-10 08:00:00', LlmZweck::Vorausfuellen);
        $this->verbrauchAnlegen('2026-12-10 09:00:00', LlmZweck::Probe);

        $this->expectException(TageslimitErreicht::class);
        try {
            $this->llm(tageslimit: 2)->anfragen($this->anfrage(LlmZweck::Bewerten));
        } finally {
            self::assertSame([], $this->anbieter->anfragen);
        }
    }

    public function testAnschreibenZaehlenNichtFuerDasTageslimitDesBewertens(): void
    {
        $this->verbrauchAnlegen('2026-12-10 08:00:00', LlmZweck::Anschreiben);
        $this->verbrauchAnlegen('2026-12-10 09:00:00', LlmZweck::Anschreiben);
        $llm = $this->llm(tageslimit: 1);

        $llm->anfragen($this->anfrage(LlmZweck::Bewerten));

        self::assertCount(1, $this->anbieter->anfragen);
        self::assertSame(1, $llm->callsHeute($this->jobsuchender));
        self::assertSame(2, $llm->callsAnschreibenHeute($this->jobsuchender));
    }

    public function testAnschreibenHabenEinEigenesTageslimit(): void
    {
        $this->verbrauchAnlegen('2026-12-10 08:00:00', LlmZweck::Bewerten);
        $this->verbrauchAnlegen('2026-12-10 09:00:00', LlmZweck::Bewerten);
        $llm = $this->llm(tageslimit: 2, tageslimitAnschreiben: 1);

        // Das Tageslimit des Bewertens ist erreicht, das für Anschreiben nicht
        $llm->anfragen($this->anfrage(LlmZweck::Anschreiben));
        self::assertSame(0, $llm->restAnschreibenHeute($this->jobsuchender));

        try {
            $llm->anfragen($this->anfrage(LlmZweck::Anschreiben));
            self::fail('TageslimitErreicht erwartet');
        } catch (TageslimitErreicht $e) {
            self::assertSame(1, $e->tageslimit);
        }
        self::assertCount(1, $this->anbieter->anfragen);
    }

    public function testDasEigeneTageslimitFuerAnschreibenErsetztDenStandard(): void
    {
        $llm = $this->llm(tageslimitAnschreiben: 20);
        self::assertSame(20, $llm->tageslimitAnschreiben($this->jobsuchender));

        $this->jobsuchender->setTageslimitAnschreiben(0);
        $this->em->flush();

        self::assertSame(0, $llm->tageslimitAnschreiben($this->jobsuchender));
        $this->expectException(TageslimitErreicht::class);
        try {
            $llm->anfragen($this->anfrage(LlmZweck::Anschreiben));
        } finally {
            self::assertSame([], $this->anbieter->anfragen);
        }
    }

    public function testEineAnfrageMitEigenemModellNenntEsAuchImProtokollOhneAntwort(): void
    {
        $this->anbieter->fehler = new LlmFehler(LlmFehlergrund::Netz, 'nicht erreichbar');
        $anfrage = new LlmAnfrage('System', 'Eingabe', ['type' => 'object'], LlmZweck::Anschreiben, $this->jobsuchender, modell: 'claude-sonnet-5-5');

        try {
            $this->llm()->anfragen($anfrage);
            self::fail('LlmFehler erwartet');
        } catch (LlmFehler) {
        }

        self::assertSame('claude-sonnet-5-5', $this->anbieter->anfragen[0]->modell);
        self::assertSame('claude-sonnet-5-5', $this->verbrauch()[0]->getModell());
    }

    public function testDasModellFuerAnschreibenIstEingestellt(): void
    {
        self::assertSame('claude-sonnet-5-5', self::getContainer()->get(Llm::class)->modellAnschreiben());
        self::assertSame(20, self::getContainer()->get(Llm::class)->standardTageslimitAnschreiben());
    }

    public function testCallsAndererJobsuchenderZaehlenNichtFuerDasEigeneTageslimit(): void
    {
        $andere = $this->jobsuchendenAnlegen('andere@example.org');
        $this->verbrauchAnlegen('2026-12-10 08:00:00', LlmZweck::Bewerten, $andere);
        $this->verbrauchAnlegen('2026-12-10 09:00:00', LlmZweck::Bewerten, $andere);

        $llm = $this->llm(tageslimit: 2);
        self::assertSame(2, $llm->restHeute($this->jobsuchender));
        self::assertSame(0, $llm->restHeute($andere));

        $llm->anfragen($this->anfrage(LlmZweck::Bewerten));
        self::assertCount(1, $this->anbieter->anfragen);
    }

    public function testDasLimitDesEinenHaeltDenAnderenNichtAuf(): void
    {
        $bert = $this->jobsuchendenAnlegen('bert@example.org');
        $this->apiKeyHinterlegen($bert, self::KEY_BERT);
        $this->jobsuchender->setTageslimit(1);
        $this->em->flush();
        $llm = $this->llm(tageslimit: 300);

        $llm->anfragen($this->anfrage(LlmZweck::Bewerten));
        try {
            $llm->anfragen($this->anfrage(LlmZweck::Bewerten));
            self::fail('TageslimitErreicht erwartet');
        } catch (TageslimitErreicht $e) {
            self::assertSame(1, $e->tageslimit);
        }
        $llm->anfragen($this->anfrage(LlmZweck::Bewerten, $bert));
        $llm->anfragen($this->anfrage(LlmZweck::Bewerten, $bert));

        self::assertSame([self::KEY_ANNA, self::KEY_BERT, self::KEY_BERT], $this->anbieter->apiKeys);
    }

    public function testDasEigeneTageslimitErsetztDenStandard(): void
    {
        $llm = $this->llm(tageslimit: 2);
        self::assertSame(2, $llm->tageslimit($this->jobsuchender), 'ohne eigene Angabe der Standard LLM_TAGESLIMIT');

        $this->jobsuchender->setTageslimit(5);
        $this->em->flush();
        self::assertSame(5, $llm->tageslimit($this->jobsuchender));
        self::assertSame(2, $llm->standardTageslimit());

        for ($i = 0; $i < 5; ++$i) {
            $llm->anfragen($this->anfrage(LlmZweck::Bewerten));
        }
        self::assertSame(0, $llm->restHeute($this->jobsuchender));

        $this->expectException(TageslimitErreicht::class);
        try {
            $llm->anfragen($this->anfrage(LlmZweck::Bewerten));
        } finally {
            self::assertCount(5, $this->anbieter->anfragen);
        }
    }

    public function testEinEigenesTageslimitNullSperrtJedenCall(): void
    {
        $this->jobsuchender->setTageslimit(0);
        $this->em->flush();

        $this->expectException(TageslimitErreicht::class);
        try {
            $this->llm(tageslimit: 300)->anfragen($this->anfrage(LlmZweck::Bewerten));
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

        self::assertSame([self::KEY_ANNA], $this->anbieter->apiKeys);
        self::assertCount(1, $this->verbrauch());
        self::assertSame(300, self::getContainer()->get(Llm::class)->standardTageslimit(), 'Standard laut .env');
        self::assertSame(300, self::getContainer()->get(Llm::class)->tageslimit($this->jobsuchenderNeuGeladen()));
    }

    /**
     * @return iterable<string, array{MockResponse}>
     */
    public static function fehlerDesAnbieters(): iterable
    {
        $key = self::KEY_ANNA;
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
        $key = self::KEY_ANNA;
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $eintraege = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->eintraege[] = $message.' '.json_encode($context, \JSON_THROW_ON_ERROR);
            }
        };
        $anbieter = new AnthropicLlmAnbieter(new MockHttpClient($antwort), 'claude-haiku-5-5', 0);
        $llm = $this->llmBauen($anbieter, logger: $logger);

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

    private function llm(int $tageslimit = 300, int $tageslimitAnschreiben = 20): Llm
    {
        return $this->llmBauen($this->anbieter, $tageslimit, standardTageslimitAnschreiben: $tageslimitAnschreiben);
    }

    private function anfrage(LlmZweck $zweck, ?Jobsuchender $jobsuchender = null): LlmAnfrage
    {
        return new LlmAnfrage('Du bewertest Stellen.', 'Stelle: …', ['type' => 'object'], $zweck, $jobsuchender ?? $this->jobsuchender);
    }

    /**
     * Erwartet, dass die Anfrage ohne Call mit dem Grund „nicht eingerichtet“ und dem Hinweis zum Zustand des Keys
     * endet und nichts protokolliert wird.
     *
     * @param int $bisher Calls vor dieser Anfrage
     */
    private function keinCallErwartet(Llm $llm, LlmAnfrage $anfrage, ApiKeyZustand $zustand, int $bisher = 0): LlmFehler
    {
        try {
            $llm->anfragen($anfrage);
            self::fail('LlmFehler erwartet');
        } catch (LlmFehler $e) {
            self::assertSame(LlmFehlergrund::NichtEingerichtet, $e->grund);
            self::assertStringContainsString($zustand->hinweis(), $e->getMessage());
        }

        self::assertCount($bisher, $this->anbieter->anfragen, 'kein Call');
        self::assertCount($bisher, $this->verbrauch(), 'nichts protokolliert');

        return $e;
    }

    private function jobsuchenderNeuGeladen(): Jobsuchender
    {
        $this->em->clear();
        $jobsuchender = $this->em->find(Jobsuchender::class, $this->jobsuchender->getId());
        self::assertNotNull($jobsuchender);

        return $jobsuchender;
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
