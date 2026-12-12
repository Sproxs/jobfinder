<?php

declare(strict_types=1);

namespace App\Tests\Service\Bewertung;

use App\Entity\Bewerbungsstand;
use App\Entity\Bewertung;
use App\Entity\Jobsuchender;
use App\Entity\Kandidatenprofil;
use App\Entity\LlmVerbrauch;
use App\Entity\LlmZweck;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Message\TrefferNeuBewerten;
use App\MessageHandler\TrefferNeuBewertenMessageHandler;
use App\Service\Bewertung\AeltereTreffer;
use App\Service\Bewertung\Bewertungsantwort;
use App\Service\Bewertung\NeuBewerten;
use App\Service\Llm\ApiKeyZustand;
use App\Service\Llm\Llm;
use App\Service\Sichtung\Sichtungsergebnis;
use App\Tests\AsyncNachrichten;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\LlmAnbieterAttrappe;
use App\Tests\LlmBauen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * „ältere Treffer bewerten“ (ADR 0006, K7 und Q4; Konzept § 4.6): Treffer bei Neu und Interessant ohne Bewertung,
 * die vor dem Hinterlegen des aktuellen API-Keys zum Treffer wurden, bewertet der Jobsuchende auf Knopfdruck, mit
 * Rückfrage zu Anzahl und restlichem eigenem Tageslimit.
 */
final class AeltereTrefferTest extends KernelTestCase
{
    use LlmBauen;
    use AsyncNachrichten;
    use JobsuchendeAnlegen;
    use TestzustandZuruecksetzen;
    use ClockSensitiveTrait;

    private const string JETZT = '2026-12-10 14:00:00';
    private const string KEY_AM = '2026-12-05 10:00:00';

    private LlmAnbieterAttrappe $anbieter;

    protected function setUp(): void
    {
        $this->anbieter = new LlmAnbieterAttrappe(daten: [
            'score' => 64,
            'begruendung' => 'Passt ordentlich.',
            'pro' => ['Symfony'],
            'contra' => [],
            'datengrundlage' => 'gut',
            'aus_text' => [],
        ]);
        self::mockTime(self::berlin(self::JETZT));
    }

    public function testAeltereSindTrefferBeiNeuUndInteressantOhneBewertungVorDemHinterlegenDesKeys(): void
    {
        $this->llmEinsetzen();
        $anna = $this->mitProfil('anna@example.org');
        $neu = $this->trefferAnlegen($anna, 'Neu, älter', '2026-12-01 10:00:00');
        $interessant = $this->trefferAnlegen($anna, 'Interessant, älter', '2026-12-02 10:00:00', Bewerbungsstand::Interessant);
        $genauDann = $this->trefferAnlegen($anna, 'Neu, genau beim Hinterlegen', self::KEY_AM);
        $this->trefferAnlegen($anna, 'Neu, danach', '2026-12-05 10:00:01');
        $this->bewertungAnlegen($this->trefferAnlegen($anna, 'Neu, älter, bewertet', '2026-12-01 10:00:00'));
        foreach ([Bewerbungsstand::Beworben, Bewerbungsstand::Gespraech, Bewerbungsstand::Angebot, Bewerbungsstand::Absage, Bewerbungsstand::Verworfen] as $stand) {
            $this->trefferAnlegen($anna, $stand->bezeichnung(), '2026-12-01 10:00:00', $stand);
        }
        $this->trefferAnlegen($anna, 'Kein Treffer', '2026-12-01 10:00:00', treffer: false);
        $this->trefferAnlegen($this->mitProfil('bernd@example.org'), 'Bernds älterer Treffer', '2026-12-01 10:00:00');

        self::assertSame(3, $this->aeltereTreffer()->anzahl($anna));
        $anzahl = $this->aeltereTreffer()->bewerten($anna);

        self::assertSame(3, $anzahl);
        $nachrichten = $this->asyncNachrichten(TrefferNeuBewerten::class);
        self::assertSame(
            [$genauDann->getId(), $interessant->getId(), $neu->getId()],
            array_map(static fn (TrefferNeuBewerten $n): int => $n->sichtungId, $nachrichten),
            'neueste Treffer zuerst',
        );
        self::assertEquals(self::berlin(self::JETZT), $nachrichten[0]->angefordertAm);
        self::assertSame([], $this->anbieter->anfragen, 'bewertet wird im Worker');
    }

    public function testDerWorkerBewertetEinenAelterenTreffer(): void
    {
        $this->llmEinsetzen();
        $anna = $this->mitProfil('anna@example.org');
        $sichtung = $this->trefferAnlegen($anna, 'Neu, älter', '2026-12-01 10:00:00');

        $this->aeltereTreffer()->bewerten($anna);
        $handler = self::getContainer()->get(TrefferNeuBewertenMessageHandler::class);
        foreach ($this->asyncNachrichten(TrefferNeuBewerten::class) as $nachricht) {
            $handler($nachricht);
        }

        self::assertCount(1, $this->anbieter->anfragen);
        self::assertSame(self::TEST_API_KEY, $this->anbieter->apiKeys[0], 'mit dem eigenen Key');
        self::assertSame(0, $this->aeltereTreffer()->anzahl($anna), 'jetzt bewertet');
        self::assertNotNull($this->em()->getRepository(Bewertung::class)->findOneBy(['sichtung' => $sichtung]));
    }

    public function testMassgeblichIstDerAktuelleKey(): void
    {
        $this->llmEinsetzen();
        $anna = $this->mitProfil('anna@example.org');
        $this->trefferAnlegen($anna, 'Vor dem ersten Key', '2026-12-01 10:00:00');
        $this->trefferAnlegen($anna, 'Zwischen erstem und neuem Key', '2026-12-07 10:00:00');
        self::assertSame(1, $this->aeltereTreffer()->anzahl($anna));

        $this->apiKeyHinterlegen($anna, am: '2026-12-08 10:00:00');

        self::assertSame(2, $this->aeltereTreffer()->anzahl($anna));
    }

    public function testOhneKeyGibtEsKeineAelterenTreffer(): void
    {
        $this->llmEinsetzen();
        $anna = $this->mitProfil('anna@example.org', apiKey: false);
        $this->trefferAnlegen($anna, 'Neu', '2026-12-01 10:00:00');

        self::assertSame(0, $this->aeltereTreffer()->anzahl($anna));
        self::assertSame(ApiKeyZustand::Fehlt->hinweis(), $this->aeltereTreffer()->sperrgrund($anna));
    }

    public function testMitUngueltigemKeyGesperrt(): void
    {
        $this->llmEinsetzen();
        $anna = $this->mitProfil('anna@example.org');
        $anna->apiKeyUngueltigMarkieren(self::berlin('2026-12-09 10:00:00'));
        $this->em()->flush();

        self::assertSame(ApiKeyZustand::Ungueltig->hinweis(), $this->aeltereTreffer()->sperrgrund($anna));
    }

    public function testOhneKandidatenprofilGesperrt(): void
    {
        $this->llmEinsetzen();
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->apiKeyHinterlegen($anna, am: self::KEY_AM);

        self::assertSame(NeuBewerten::OHNE_KANDIDATENPROFIL, $this->aeltereTreffer()->sperrgrund($anna));
    }

    public function testMitKandidatenprofilUndGueltigemKeyKeinSperrgrund(): void
    {
        $this->llmEinsetzen();

        self::assertNull($this->aeltereTreffer()->sperrgrund($this->mitProfil('anna@example.org')));
    }

    public function testRueckfrageNenntAnzahlUndRestlichesEigenesTageslimit(): void
    {
        $this->llmEinsetzen(tageslimit: 300);
        $anna = $this->mitProfil('anna@example.org');
        $anna->setTageslimit(4);
        $this->em()->flush();
        for ($i = 1; $i <= 5; ++$i) {
            $this->trefferAnlegen($anna, 'Älter '.$i, '2026-12-01 10:00:00');
        }
        $this->trefferAnlegen($anna, 'Danach', '2026-12-06 10:00:00');
        foreach (['2026-12-10 08:00:00', '2026-12-09 23:00:00'] as $am) {
            $this->em()->persist(new LlmVerbrauch($anna, LlmZweck::Bewerten, 'claude-haiku-5-5', 1, 1, self::berlin($am)));
        }
        $this->em()->flush();

        $rueckfrage = $this->aeltereTreffer()->rueckfrage($anna);

        self::assertSame(5, $rueckfrage->anzahl);
        self::assertSame(3, $rueckfrage->restHeute, 'ein Call heute, der von gestern zählt nicht');
        self::assertSame(4, $rueckfrage->tageslimit);
        self::assertSame(2, $rueckfrage->amNaechstenTag());
    }

    public function testWasUeberDasLimitGehtWirdAmNaechstenTagNachgeholt(): void
    {
        $this->llmEinsetzen(tageslimit: 2);
        $anna = $this->mitProfil('anna@example.org');
        foreach (['Älter 1', 'Älter 2', 'Älter 3'] as $titel) {
            $this->trefferAnlegen($anna, $titel, '2026-12-01 10:00:00');
        }

        $this->aeltereTreffer()->bewerten($anna);
        $handler = self::getContainer()->get(TrefferNeuBewertenMessageHandler::class);
        foreach ($this->asyncNachrichten(TrefferNeuBewerten::class) as $nachricht) {
            $handler($nachricht);
        }

        self::assertCount(2, $this->anbieter->anfragen, 'heute nur bis zum Limit');
        self::assertSame(1, $this->aeltereTreffer()->anzahl($anna));
        /** @var int|string $wartet */
        $wartet = $this->em()->getConnection()->fetchOne(
            "SELECT COUNT(*) FROM messenger_messages WHERE queue_name = 'default' AND available_at > created_at + INTERVAL '1 hour'",
        );
        self::assertSame(1, (int) $wartet, 'einer wartet auf den nächsten Tag');
    }

    private function llmEinsetzen(int $tageslimit = 300): void
    {
        self::getContainer()->set(Llm::class, $this->llmBauen($this->anbieter, $tageslimit));
    }

    private function aeltereTreffer(): AeltereTreffer
    {
        return self::getContainer()->get(AeltereTreffer::class);
    }

    private function mitProfil(string $email, bool $apiKey = true): Jobsuchender
    {
        $jobsuchender = $this->jobsuchendenAnlegen($email);
        $this->em()->persist(new Kandidatenprofil($jobsuchender, 'PHP und Symfony seit 2019', 'Hybrid', new \DateTimeImmutable('2026-11-01 10:00:00')));
        $this->em()->flush();
        if ($apiKey) {
            $this->apiKeyHinterlegen($jobsuchender, am: self::KEY_AM);
        }

        return $jobsuchender;
    }

    private function trefferAnlegen(Jobsuchender $jobsuchender, string $titel, string $trefferSeit, Bewerbungsstand $stand = Bewerbungsstand::Neu, bool $treffer = true): Sichtung
    {
        $am = new \DateTimeImmutable($trefferSeit);
        $stelle = new Stelle('Muster GmbH', $titel, $am);
        $sichtung = new Sichtung($jobsuchender, $stelle, $am);
        $sichtung->ergebnisUebernehmen(new Sichtungsergebnis($treffer ? [1] : [], []), $am);
        if (Bewerbungsstand::Neu !== $stand) {
            $sichtung->standWechseln($stand, $am);
        }
        $this->em()->persist($stelle);
        $this->em()->persist($sichtung);
        $this->em()->flush();

        return $sichtung;
    }

    private function bewertungAnlegen(Sichtung $sichtung): void
    {
        $antwort = Bewertungsantwort::pruefen(['score' => 50, 'begruendung' => 'Passt.', 'pro' => [], 'contra' => [], 'datengrundlage' => 'gut', 'aus_text' => []]);
        $this->em()->persist(new Bewertung($sichtung, $antwort, 'claude-haiku-5-5', 1, new \DateTimeImmutable('2026-12-02 10:00:00')));
        $this->em()->flush();
    }

    private static function berlin(string $zeit): \DateTimeImmutable
    {
        return new \DateTimeImmutable($zeit, new \DateTimeZone('Europe/Berlin'));
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
