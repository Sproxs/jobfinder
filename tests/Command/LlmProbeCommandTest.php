<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\LlmProbeCommand;
use App\Entity\Jobsuchender;
use App\Entity\LlmVerbrauch;
use App\Entity\LlmZweck;
use App\Repository\JobsuchenderRepository;
use App\Repository\LlmVerbrauchRepository;
use App\Service\Llm\Llm;
use App\Service\Llm\LlmFehler;
use App\Service\Llm\LlmFehlergrund;
use App\Service\Llm\Prompts;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\LlmAnbieterAttrappe;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\LazyCommand;
use Symfony\Component\Console\Tester\CommandTester;

final class LlmProbeCommandTest extends KernelTestCase
{
    use TestzustandZuruecksetzen;
    use JobsuchendeAnlegen;
    use ClockSensitiveTrait;

    private LlmAnbieterAttrappe $anbieter;
    private Jobsuchender $jobsuchender;

    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime(new \DateTimeImmutable('2026-12-10 14:00:00', new \DateTimeZone('Europe/Berlin')));
        $this->anbieter = new LlmAnbieterAttrappe(
            modell: 'claude-haiku-5-5',
            daten: ['antwort' => 'Hallo, heute ist Donnerstag.'],
            inputTokens: 64,
            outputTokens: 15,
        );
        $this->jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');
    }

    public function testZeigtModellAntwortUndTokensUndProtokolliertDenCall(): void
    {
        $tester = $this->tester();

        $status = $tester->execute(['--email' => 'Nutzer@example.org']);

        $ausgabe = $tester->getDisplay();
        self::assertSame(Command::SUCCESS, $status, $ausgabe);
        self::assertStringContainsString('claude-haiku-5-5', $ausgabe);
        self::assertStringContainsString('Hallo, heute ist Donnerstag.', $ausgabe);
        self::assertMatchesRegularExpression('/Input-Tokens\s+64/', $ausgabe);
        self::assertMatchesRegularExpression('/Output-Tokens\s+15/', $ausgabe);

        self::assertCount(1, $this->anbieter->anfragen);
        $anfrage = $this->anbieter->anfragen[0];
        self::assertSame(LlmZweck::Probe, $anfrage->zweck);
        self::assertSame($this->jobsuchender->getId(), $anfrage->jobsuchender->getId());
        self::assertSame(LlmProbeCommand::SCHEMA, $anfrage->schema);
        self::assertSame(self::getContainer()->get(Prompts::class)->laden('probe')->text, $anfrage->systemprompt);

        $verbrauch = self::getContainer()->get(LlmVerbrauchRepository::class)->findAll();
        self::assertCount(1, $verbrauch);
        self::assertSame(LlmZweck::Probe, $verbrauch[0]->getZweck());
        self::assertSame(64, $verbrauch[0]->getInputTokens());
        self::assertSame($this->jobsuchender->getId(), $verbrauch[0]->getJobsuchender()->getId());
    }

    public function testOhneEmailGibtEsKeinenCall(): void
    {
        $tester = $this->tester();

        $status = $tester->execute([]);

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('--email', $tester->getDisplay());
        self::assertSame([], $this->anbieter->anfragen);
    }

    public function testMitUnbekannterEmailGibtEsKeinenCall(): void
    {
        $tester = $this->tester();

        $status = $tester->execute(['--email' => 'unbekannt@example.org']);

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('unbekannt@example.org', $tester->getDisplay());
        self::assertSame([], $this->anbieter->anfragen);
    }

    public function testOhneKeyNenntErDieEinstellungUndScheitert(): void
    {
        $this->anbieter->eingerichtet = false;
        $tester = $this->tester();

        $status = $tester->execute(['--email' => 'nutzer@example.org']);

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('ANTHROPIC_API_KEY', $tester->getDisplay());
        self::assertSame([], $this->anbieter->anfragen);
    }

    public function testBeiErreichtemTageslimitGibtEsKeinenCall(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist(new LlmVerbrauch($this->jobsuchender, LlmZweck::Bewerten, 'claude-haiku-5-5', 1, 1, new \DateTimeImmutable('2026-12-10 09:00:00', new \DateTimeZone('Europe/Berlin'))));
        $em->flush();
        $tester = $this->tester(tageslimit: 1);

        $status = $tester->execute(['--email' => 'nutzer@example.org']);

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('Tageslimit', $tester->getDisplay());
        self::assertSame([], $this->anbieter->anfragen);
    }

    public function testEinFehlerDesAnbietersWirdMitGrundGemeldet(): void
    {
        $this->anbieter->fehler = new LlmFehler(LlmFehlergrund::Zugang, 'HTTP 401 authentication_error');
        $tester = $this->tester();

        $status = $tester->execute(['--email' => 'nutzer@example.org']);

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('Zugang verweigert', $tester->getDisplay());
        self::assertStringContainsString('HTTP 401', $tester->getDisplay());
    }

    public function testIstAlsBefehlRegistriert(): void
    {
        $befehl = (new Application(self::$kernel ?? self::bootKernel()))->find('app:llm:probe');

        self::assertInstanceOf(LlmProbeCommand::class, $befehl instanceof LazyCommand ? $befehl->getCommand() : $befehl);
    }

    private function tester(int $tageslimit = 300): CommandTester
    {
        $llm = new Llm(
            $this->anbieter,
            self::getContainer()->get(LlmVerbrauchRepository::class),
            self::getContainer()->get(ClockInterface::class),
            new NullLogger(),
            $tageslimit,
        );

        return new CommandTester(new LlmProbeCommand($llm, self::getContainer()->get(Prompts::class), self::getContainer()->get(JobsuchenderRepository::class)));
    }
}
