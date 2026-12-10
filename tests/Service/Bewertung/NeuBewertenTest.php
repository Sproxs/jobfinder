<?php

declare(strict_types=1);

namespace App\Tests\Service\Bewertung;

use App\Entity\Bewerbungsstand;
use App\Entity\Jobsuchender;
use App\Entity\Kandidatenprofil;
use App\Entity\LlmVerbrauch;
use App\Entity\LlmZweck;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Message\TrefferNeuBewerten;
use App\Repository\LlmVerbrauchRepository;
use App\Service\Bewertung\NeuBewerten;
use App\Service\Llm\Llm;
use App\Service\Sichtung\Sichtungsergebnis;
use App\Tests\AsyncNachrichten;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\LlmAnbieterAttrappe;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Neu bewerten per Button (Konzept § 4.6): pro Treffer oder alle offenen (Neu, Interessant), mit Rückfrage zu
 * Anzahl und restlichem Tageslimit. Ohne Kandidatenprofil und ohne eingerichtetes LLM geht es nicht.
 */
final class NeuBewertenTest extends KernelTestCase
{
    use AsyncNachrichten;
    use JobsuchendeAnlegen;
    use TestzustandZuruecksetzen;
    use ClockSensitiveTrait;

    private const string JETZT = '2026-12-10 14:00:00';

    private LlmAnbieterAttrappe $anbieter;

    protected function setUp(): void
    {
        $this->anbieter = new LlmAnbieterAttrappe();
        self::mockTime(self::berlin(self::JETZT));
    }

    public function testEinTrefferWirdZumNeuBewertenAnDenWorkerGeschickt(): void
    {
        $this->llmEinsetzen();
        $anna = $this->mitProfil('anna@example.org');
        $sichtung = $this->trefferAnlegen($anna, 'PHP-Entwickler', Bewerbungsstand::Beworben);

        $this->neuBewerten()->treffer($sichtung);

        $nachrichten = $this->asyncNachrichten(TrefferNeuBewerten::class);
        self::assertCount(1, $nachrichten);
        self::assertSame($sichtung->getId(), $nachrichten[0]->sichtungId);
        self::assertEquals(self::berlin(self::JETZT), $nachrichten[0]->angefordertAm);
        self::assertSame([], $this->anbieter->anfragen, 'bewertet wird im Worker');
    }

    public function testAlleOffenenSindDieTrefferBeiNeuUndInteressant(): void
    {
        $this->llmEinsetzen();
        $anna = $this->mitProfil('anna@example.org');
        $neu = $this->trefferAnlegen($anna, 'Neu');
        $interessant = $this->trefferAnlegen($anna, 'Interessant', Bewerbungsstand::Interessant);
        foreach ([Bewerbungsstand::Beworben, Bewerbungsstand::Gespraech, Bewerbungsstand::Angebot, Bewerbungsstand::Absage, Bewerbungsstand::Verworfen] as $stand) {
            $this->trefferAnlegen($anna, $stand->bezeichnung(), $stand);
        }
        $this->trefferAnlegen($anna, 'Kein Treffer', treffer: false);
        $this->trefferAnlegen($this->mitProfil('bernd@example.org'), 'Bernds Treffer');

        self::assertSame(2, $this->neuBewerten()->rueckfrage($anna)->anzahl);
        $anzahl = $this->neuBewerten()->alleOffenen($anna);

        self::assertSame(2, $anzahl);
        $ids = array_map(static fn (TrefferNeuBewerten $n): int => $n->sichtungId, $this->asyncNachrichten(TrefferNeuBewerten::class));
        sort($ids);
        self::assertSame([$neu->getId(), $interessant->getId()], $ids);
    }

    public function testRueckfrageNenntAnzahlUndRestlichesTageslimit(): void
    {
        $this->llmEinsetzen(tageslimit: 5);
        $anna = $this->mitProfil('anna@example.org');
        for ($i = 1; $i <= 4; ++$i) {
            $this->trefferAnlegen($anna, 'Treffer '.$i);
        }
        foreach (['2026-12-10 08:00:00', '2026-12-10 09:00:00', '2026-12-09 23:00:00'] as $am) {
            $this->em()->persist(new LlmVerbrauch($anna, LlmZweck::Bewerten, 'claude-haiku-5-5', 1, 1, self::berlin($am)));
        }
        $this->em()->flush();

        $rueckfrage = $this->neuBewerten()->rueckfrage($anna);

        self::assertSame(4, $rueckfrage->anzahl);
        self::assertSame(3, $rueckfrage->restHeute, 'zwei Calls heute, der von gestern zählt nicht');
        self::assertSame(5, $rueckfrage->tageslimit);
        self::assertSame(1, $rueckfrage->amNaechstenTag(), 'was über das Limit geht');
    }

    public function testRueckfrageOhneUeberhang(): void
    {
        $this->llmEinsetzen(tageslimit: 5);
        $anna = $this->mitProfil('anna@example.org');
        $this->trefferAnlegen($anna, 'Treffer');

        self::assertSame(0, $this->neuBewerten()->rueckfrage($anna)->amNaechstenTag());
    }

    public function testMitKandidatenprofilUndLlmGibtEsKeinenSperrgrund(): void
    {
        $this->llmEinsetzen();
        $anna = $this->mitProfil('anna@example.org');

        self::assertNull($this->neuBewerten()->sperrgrund($anna));
    }

    public function testOhneKandidatenprofilGesperrt(): void
    {
        $this->llmEinsetzen();
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $sichtung = $this->trefferAnlegen($anna, 'PHP-Entwickler');

        self::assertSame(NeuBewerten::OHNE_KANDIDATENPROFIL, $this->neuBewerten()->sperrgrund($anna));
        self::assertSame(NeuBewerten::OHNE_KANDIDATENPROFIL, $this->neuBewerten()->sperrgrundFuer($sichtung));
    }

    public function testMitLeeremLebenslaufGesperrt(): void
    {
        $this->llmEinsetzen();
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->em()->persist(new Kandidatenprofil($anna, "  \n ", 'Hybrid', new \DateTimeImmutable()));
        $this->em()->flush();

        self::assertSame(NeuBewerten::OHNE_KANDIDATENPROFIL, $this->neuBewerten()->sperrgrund($anna));
    }

    public function testOhneEingerichtetesLlmGesperrt(): void
    {
        $this->anbieter->eingerichtet = false;
        $this->llmEinsetzen();
        $anna = $this->mitProfil('anna@example.org');

        self::assertSame(NeuBewerten::OHNE_LLM, $this->neuBewerten()->sperrgrund($anna));
    }

    public function testVerworfenUndAbsageWerdenNichtBewertet(): void
    {
        $this->llmEinsetzen();
        $anna = $this->mitProfil('anna@example.org');

        self::assertNull($this->neuBewerten()->sperrgrundFuer($this->trefferAnlegen($anna, 'Beworben', Bewerbungsstand::Beworben)));
        self::assertSame(NeuBewerten::NICHT_BEWERTBAR, $this->neuBewerten()->sperrgrundFuer($this->trefferAnlegen($anna, 'Verworfen', Bewerbungsstand::Verworfen)));
        self::assertSame(NeuBewerten::NICHT_BEWERTBAR, $this->neuBewerten()->sperrgrundFuer($this->trefferAnlegen($anna, 'Absage', Bewerbungsstand::Absage)));
    }

    private function llmEinsetzen(int $tageslimit = 300): void
    {
        $container = self::getContainer();
        $uhr = new MockClock(self::berlin(self::JETZT));
        $container->set(Llm::class, new Llm($this->anbieter, $container->get(LlmVerbrauchRepository::class), $uhr, new NullLogger(), $tageslimit));
    }

    private function neuBewerten(): NeuBewerten
    {
        return self::getContainer()->get(NeuBewerten::class);
    }

    private function mitProfil(string $email): Jobsuchender
    {
        $jobsuchender = $this->jobsuchendenAnlegen($email);
        $this->em()->persist(new Kandidatenprofil($jobsuchender, 'PHP und Symfony seit 2019', 'Hybrid', new \DateTimeImmutable()));
        $this->em()->flush();

        return $jobsuchender;
    }

    private function trefferAnlegen(Jobsuchender $jobsuchender, string $titel, Bewerbungsstand $stand = Bewerbungsstand::Neu, bool $treffer = true): Sichtung
    {
        $am = new \DateTimeImmutable('2026-12-01 10:00:00');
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

    private static function berlin(string $zeit): \DateTimeImmutable
    {
        return new \DateTimeImmutable($zeit, new \DateTimeZone('Europe/Berlin'));
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
