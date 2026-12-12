<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\BewertenCommand;
use App\Entity\Bewerbungsstand;
use App\Entity\Bewertung;
use App\Entity\Jobsuchender;
use App\Entity\Kandidatenprofil;
use App\Entity\LlmVerbrauch;
use App\Entity\LlmZweck;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Repository\BewertungRepository;
use App\Repository\JobsuchenderRepository;
use App\Repository\KandidatenprofilRepository;
use App\Repository\SichtungRepository;
use App\Service\Bewertung\Bewerten;
use App\Service\Bewertung\Bewertungsantwort;
use App\Service\Bewertung\Bewertungseingabe;
use App\Service\Llm\ApiKeyVerschluesselung;
use App\Service\Llm\LlmFehler;
use App\Service\Llm\LlmFehlergrund;
use App\Service\Llm\Prompts;
use App\Service\Sichtung\Sichtungsergebnis;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\LlmAnbieterAttrappe;
use App\Tests\LlmBauen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\LazyCommand;
use Symfony\Component\Console\Tester\CommandTester;

final class BewertenCommandTest extends KernelTestCase
{
    use JobsuchendeAnlegen;
    use LlmBauen;
    use TestzustandZuruecksetzen;

    private const string ANNA = 'anna@example.org';
    private const string KEY_ANNA = 'sk-ant-api03-anna-0123456789abcdefghijklmnopqrstuvwxyz';
    private const string KEY_BERT = 'sk-ant-api03-bert-9876543210zyxwvutsrqponmlkjihgfedcba';

    private const string JETZT = '2026-12-10 14:00:00';

    private LlmAnbieterAttrappe $anbieter;
    private MockClock $uhr;

    protected function setUp(): void
    {
        $this->uhr = new MockClock(new \DateTimeImmutable(self::JETZT, new \DateTimeZone('Europe/Berlin')));
        $this->anbieter = new LlmAnbieterAttrappe(daten: self::antwort(), inputTokens: 4800, outputTokens: 550);
    }

    public function testBewertetTrefferOhneBewertungAeltesteZuerstUndZeigtAnzahlFehlerUndTokens(): void
    {
        $anna = $this->mitKey('anna@example.org');
        $this->profilAnlegen($anna);
        $juenger = $this->trefferAnlegen($anna, 'Jüngerer Treffer', '2026-12-05 10:00:00');
        $aelter = $this->trefferAnlegen($anna, 'Älterer Treffer', '2026-12-01 10:00:00');
        $interessant = $this->trefferAnlegen($anna, 'Interessant', '2026-12-06 10:00:00', Bewerbungsstand::Interessant);
        $beworben = $this->trefferAnlegen($anna, 'Beworben', '2026-12-07 10:00:00', Bewerbungsstand::Beworben);
        $this->trefferAnlegen($anna, 'Verworfen', '2026-12-02 10:00:00', Bewerbungsstand::Verworfen);
        $this->trefferAnlegen($anna, 'Absage', '2026-12-02 10:00:00', Bewerbungsstand::Absage);
        $this->sichtungOhneTrefferAnlegen($anna);
        $schonBewertet = $this->trefferAnlegen($anna, 'Schon bewertet', '2026-12-01 09:00:00');
        $this->bewertungAnlegen($schonBewertet);
        $befehl = $this->befehl();

        $status = $befehl->execute(['--email' => self::ANNA]);

        $ausgabe = $befehl->getDisplay();
        self::assertSame(Command::SUCCESS, $status, $ausgabe);
        self::assertSame(
            [$aelter->getId(), $juenger->getId(), $interessant->getId(), $beworben->getId()],
            $this->bewerteteSichtungen(),
        );
        self::assertSame(['Älterer Treffer', 'Jüngerer Treffer', 'Interessant', 'Beworben'], $this->titelDerAnfragen());
        self::assertMatchesRegularExpression('/Bewertet\s+4/u', $ausgabe);
        self::assertMatchesRegularExpression('/Fehler\s+0/u', $ausgabe);
        self::assertMatchesRegularExpression('/Input-Tokens\s+19\.200/u', $ausgabe);
        self::assertMatchesRegularExpression('/Output-Tokens\s+2\.200/u', $ausgabe);
        self::assertSame(5, self::getContainer()->get(BewertungRepository::class)->count([]));
    }

    public function testMitEmailNurDieTrefferDiesesJobsuchenden(): void
    {
        $anna = $this->mitKey('anna@example.org');
        $bert = $this->mitKey('bert@example.org');
        $this->profilAnlegen($anna);
        $this->profilAnlegen($bert);
        $vonAnna = $this->trefferAnlegen($anna, 'Für Anna', '2026-12-01 10:00:00');
        $this->trefferAnlegen($bert, 'Für Bert', '2026-12-01 10:00:00');
        $befehl = $this->befehl();

        self::assertSame(Command::SUCCESS, $befehl->execute(['--email' => 'Anna@Example.org']));

        self::assertSame([$vonAnna->getId()], $this->bewerteteSichtungen());
        self::assertSame($anna->getId(), $this->anbieter->anfragen[0]->jobsuchender->getId());
    }

    public function testUnbekannteEmailIstEinFehler(): void
    {
        $befehl = $this->befehl();

        self::assertSame(Command::FAILURE, $befehl->execute(['--email' => 'niemand@example.org']));

        self::assertStringContainsString('niemand@example.org', $befehl->getDisplay());
        self::assertSame([], $this->anbieter->anfragen);
    }

    public function testMitSichtungNurDiesenTreffer(): void
    {
        $anna = $this->mitKey('anna@example.org');
        $this->profilAnlegen($anna);
        $this->trefferAnlegen($anna, 'Erster', '2026-12-01 10:00:00');
        $gewaehlt = $this->trefferAnlegen($anna, 'Gewählt', '2026-12-02 10:00:00');
        $befehl = $this->befehl();

        self::assertSame(Command::SUCCESS, $befehl->execute(['--email' => self::ANNA, '--sichtung' => (string) $gewaehlt->getId()]));

        self::assertSame([$gewaehlt->getId()], $this->bewerteteSichtungen());
    }

    public function testSichtungOhneBewertbarenTrefferIstEinFehler(): void
    {
        $anna = $this->mitKey('anna@example.org');
        $this->profilAnlegen($anna);
        $verworfen = $this->trefferAnlegen($anna, 'Verworfen', '2026-12-01 10:00:00', Bewerbungsstand::Verworfen);
        $bewertet = $this->trefferAnlegen($anna, 'Bewertet', '2026-12-01 10:00:00');
        $this->bewertungAnlegen($bewertet);

        foreach ([(string) $verworfen->getId(), (string) $bewertet->getId(), '999999'] as $id) {
            $befehl = $this->befehl();
            self::assertSame(Command::FAILURE, $befehl->execute(['--email' => self::ANNA, '--sichtung' => $id]), $id);
            self::assertStringContainsString('Sichtung '.$id, $befehl->getDisplay());
        }
        self::assertSame([], $this->anbieter->anfragen);
    }

    public function testAnzahlBegrenztAufDieAeltesten(): void
    {
        $anna = $this->mitKey('anna@example.org');
        $this->profilAnlegen($anna);
        $erster = $this->trefferAnlegen($anna, 'Erster', '2026-12-01 10:00:00');
        $zweiter = $this->trefferAnlegen($anna, 'Zweiter', '2026-12-02 10:00:00');
        $this->trefferAnlegen($anna, 'Dritter', '2026-12-03 10:00:00');
        $befehl = $this->befehl();

        self::assertSame(Command::SUCCESS, $befehl->execute(['--email' => self::ANNA, '--anzahl' => '2']));

        self::assertSame([$erster->getId(), $zweiter->getId()], $this->bewerteteSichtungen());
        self::assertMatchesRegularExpression('/Bewertet\s+2/u', $befehl->getDisplay());
    }

    public function testUngueltigeAnzahlOderSichtungIstEinFehler(): void
    {
        $this->mitKey(self::ANNA);
        foreach ([['--anzahl' => '0'], ['--anzahl' => 'viele'], ['--anzahl' => '-3'], ['--sichtung' => 'x'], ['--sichtung' => '0']] as $eingabe) {
            $befehl = $this->befehl();
            self::assertSame(Command::FAILURE, $befehl->execute(['--email' => self::ANNA] + $eingabe), (string) json_encode($eingabe));
            self::assertStringContainsString('ganze Zahl', $befehl->getDisplay());
        }
        self::assertSame([], $this->anbieter->anfragen);
    }

    public function testUngueltigeAntwortenZaehlenAlsFehler(): void
    {
        $anna = $this->mitKey('anna@example.org');
        $this->profilAnlegen($anna);
        $erster = $this->trefferAnlegen($anna, 'Erster', '2026-12-01 10:00:00');
        $zweiter = $this->trefferAnlegen($anna, 'Zweiter', '2026-12-02 10:00:00');
        $this->anbieter->daten = self::antwort(['datengrundlage' => 'sehr gut']);
        $befehl = $this->befehl();

        $status = $befehl->execute(['--email' => self::ANNA]);

        $ausgabe = $befehl->getDisplay();
        self::assertSame(Command::FAILURE, $status);
        self::assertMatchesRegularExpression('/Bewertet\s+0/u', $ausgabe);
        self::assertMatchesRegularExpression('/Fehler\s+2/u', $ausgabe);
        self::assertMatchesRegularExpression('/Input-Tokens\s+9\.600/u', $ausgabe);
        self::assertStringContainsString('Sichtung '.$erster->getId(), $ausgabe);
        self::assertStringContainsString('Sichtung '.$zweiter->getId(), $ausgabe);
        self::assertStringContainsString('datengrundlage', $ausgabe);
        self::assertSame(0, self::getContainer()->get(BewertungRepository::class)->count([]));
    }

    public function testHoertBeiErreichtemTageslimitMitHinweisAuf(): void
    {
        $anna = $this->mitKey('anna@example.org');
        $this->profilAnlegen($anna);
        $erster = $this->trefferAnlegen($anna, 'Erster', '2026-12-01 10:00:00');
        $this->trefferAnlegen($anna, 'Zweiter', '2026-12-02 10:00:00');
        $this->trefferAnlegen($anna, 'Dritter', '2026-12-03 10:00:00');
        $this->em()->persist(new LlmVerbrauch($anna, LlmZweck::Probe, 'claude-haiku-5-5', 1, 1, new \DateTimeImmutable('2026-12-10 09:00:00', new \DateTimeZone('Europe/Berlin'))));
        $this->em()->flush();
        $befehl = $this->befehl(tageslimit: 2);

        $status = $befehl->execute(['--email' => self::ANNA]);

        $ausgabe = $befehl->getDisplay();
        self::assertSame(Command::SUCCESS, $status, $ausgabe);
        self::assertSame([$erster->getId()], $this->bewerteteSichtungen());
        self::assertCount(1, $this->anbieter->anfragen);
        self::assertMatchesRegularExpression('/Bewertet\s+1/u', $ausgabe);
        self::assertStringContainsString('Tageslimit', $ausgabe);
        self::assertMatchesRegularExpression('/2 Treffer bleiben unbewertet/u', $ausgabe);
    }

    public function testDasEigeneTageslimitDesJobsuchendenGilt(): void
    {
        $anna = $this->mitKey(self::ANNA);
        $anna->setTageslimit(1);
        $this->profilAnlegen($anna);
        $erster = $this->trefferAnlegen($anna, 'Erster', '2026-12-01 10:00:00');
        $this->trefferAnlegen($anna, 'Zweiter', '2026-12-02 10:00:00');
        // Calls anderer Jobsuchender zählen nicht
        $bert = $this->mitKey('bert@example.org');
        $this->em()->persist(new LlmVerbrauch($bert, LlmZweck::Bewerten, 'claude-haiku-5-5', 1, 1, new \DateTimeImmutable('2026-12-10 09:00:00', new \DateTimeZone('Europe/Berlin'))));
        $this->em()->flush();
        $befehl = $this->befehl(tageslimit: 300);

        $status = $befehl->execute(['--email' => self::ANNA]);

        $ausgabe = $befehl->getDisplay();
        self::assertSame(Command::SUCCESS, $status, $ausgabe);
        self::assertStringContainsString('noch 1 von 1 Calls heute', $ausgabe);
        self::assertSame([$erster->getId()], $this->bewerteteSichtungen());
        self::assertMatchesRegularExpression('/1 Treffer bleiben unbewertet/u', $ausgabe);
    }

    public function testJederCallGehtMitDemKeyDesJobsuchendenRaus(): void
    {
        $anna = $this->mitKey(self::ANNA, self::KEY_ANNA);
        $this->profilAnlegen($anna);
        $this->trefferAnlegen($anna, 'Erster', '2026-12-01 10:00:00');
        $this->trefferAnlegen($anna, 'Zweiter', '2026-12-02 10:00:00');
        $this->mitKey('bert@example.org', self::KEY_BERT);

        self::assertSame(Command::SUCCESS, $this->befehl()->execute(['--email' => self::ANNA]));

        self::assertSame([self::KEY_ANNA, self::KEY_ANNA], $this->anbieter->apiKeys);
    }

    public function testBewertetVonHandAuchTrefferVonVorDemHinterlegenDesKeys(): void
    {
        $anna = $this->mitKey(self::ANNA, am: '2026-12-08 10:00:00');
        $this->profilAnlegen($anna);
        $alt = $this->trefferAnlegen($anna, 'Vor dem Key', '2026-12-01 10:00:00');

        self::assertSame(Command::SUCCESS, $this->befehl()->execute(['--email' => self::ANNA]));

        self::assertSame([$alt->getId()], $this->bewerteteSichtungen());
    }

    public function testOhneKandidatenprofilKeinCallUndEinHinweis(): void
    {
        $bert = $this->mitKey('bert@example.org');
        $this->trefferAnlegen($bert, 'Für Bert', '2026-12-01 10:00:00');
        $befehl = $this->befehl();

        self::assertSame(Command::SUCCESS, $befehl->execute(['--email' => 'bert@example.org']));

        $ausgabe = $befehl->getDisplay();
        self::assertSame([], $this->bewerteteSichtungen());
        self::assertSame([], $this->anbieter->anfragen);
        self::assertMatchesRegularExpression('/Ohne Kandidatenprofil\s+1/u', $ausgabe);
        self::assertStringContainsString('bert@example.org', $ausgabe);
    }

    public function testOhneEmailBrichtErMitHinweisAb(): void
    {
        $anna = $this->mitKey(self::ANNA);
        $this->profilAnlegen($anna);
        $this->trefferAnlegen($anna, 'Treffer', '2026-12-01 10:00:00');

        foreach ([[], ['--email' => ' ']] as $eingabe) {
            $befehl = $this->befehl();
            self::assertSame(Command::FAILURE, $befehl->execute($eingabe));
            self::assertStringContainsString('--email', $befehl->getDisplay());
        }
        self::assertSame([], $this->anbieter->anfragen);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function ohneGueltigenKey(): iterable
    {
        yield 'kein Key' => ['fehlt', 'Kein API-Key hinterlegt'];
        yield 'von Anthropic abgewiesen' => ['ungueltig', 'API-Key ungültig'];
        yield 'nicht entschlüsselbar' => ['fremd', 'neu eingeben'];
    }

    #[DataProvider('ohneGueltigenKey')]
    public function testOhneGueltigenKeyBrichtErMitHinweisAb(string $fall, string $hinweis): void
    {
        $anna = 'fehlt' === $fall ? $this->jobsuchendenAnlegen(self::ANNA) : $this->mitKey(self::ANNA);
        if ('ungueltig' === $fall) {
            $anna->apiKeyUngueltigMarkieren(new \DateTimeImmutable('2026-12-09 10:00:00'));
        }
        if ('fremd' === $fall) {
            $anna->apiKeyHinterlegen((new ApiKeyVerschluesselung(base64_encode(str_repeat('x', 32))))->verschluesseln(self::TEST_API_KEY), new \DateTimeImmutable('2026-01-01'));
        }
        $this->em()->flush();
        $this->profilAnlegen($anna);
        $this->trefferAnlegen($anna, 'Treffer', '2026-12-01 10:00:00');
        $befehl = $this->befehl();

        self::assertSame(Command::FAILURE, $befehl->execute(['--email' => self::ANNA]));

        self::assertStringContainsString($hinweis, $befehl->getDisplay());
        self::assertSame([], $this->anbieter->anfragen);
    }

    /**
     * @return iterable<string, array{LlmFehlergrund, string, int}>
     */
    public static function abbruchDurchAnthropic(): iterable
    {
        // Der abgewiesene Treffer zählt als Fehler, bei aufgebrauchtem Guthaben bleibt er wie beim Tageslimit offen
        yield 'Key abgewiesen' => [LlmFehlergrund::Zugang, 'API-Key ungültig', 2];
        yield 'Guthaben aufgebraucht' => [LlmFehlergrund::GuthabenAufgebraucht, 'Guthaben', 3];
    }

    #[DataProvider('abbruchDurchAnthropic')]
    public function testHoertAufWennAnthropicDenKeyAbweistOderDasGuthabenAufgebrauchtIst(LlmFehlergrund $grund, string $hinweis, int $offen): void
    {
        $this->anbieter->fehler = new LlmFehler($grund, 'HTTP 4xx');
        $anna = $this->mitKey(self::ANNA);
        $this->profilAnlegen($anna);
        $this->trefferAnlegen($anna, 'Erster', '2026-12-01 10:00:00');
        $this->trefferAnlegen($anna, 'Zweiter', '2026-12-02 10:00:00');
        $this->trefferAnlegen($anna, 'Dritter', '2026-12-03 10:00:00');
        $befehl = $this->befehl();

        $befehl->execute(['--email' => self::ANNA]);

        $ausgabe = $befehl->getDisplay();
        self::assertCount(1, $this->anbieter->anfragen, 'kein weiterer Versuch');
        self::assertStringContainsString($hinweis, $ausgabe);
        self::assertMatchesRegularExpression('/'.$offen.' Treffer bleiben unbewertet/u', $ausgabe);
        self::assertMatchesRegularExpression('/Offen geblieben\s+'.$offen.'/u', $ausgabe);
    }

    public function testOhneTrefferNichtsZuTun(): void
    {
        $this->mitKey(self::ANNA);
        $befehl = $this->befehl();

        self::assertSame(Command::SUCCESS, $befehl->execute(['--email' => self::ANNA]));

        self::assertStringContainsString('Keine Treffer ohne Bewertung', $befehl->getDisplay());
    }

    public function testZeigenGibtScoreBegruendungUndProContraAlsTabelleAus(): void
    {
        $anna = $this->mitKey('anna@example.org');
        $this->profilAnlegen($anna);
        $treffer = $this->trefferAnlegen($anna, 'PHP-Entwickler', '2026-12-01 10:00:00');
        $befehl = $this->befehl();

        self::assertSame(Command::SUCCESS, $befehl->execute(['--email' => self::ANNA, '--zeigen' => true]));

        $ausgabe = $befehl->getDisplay();
        foreach (['Score', 'Datengrundlage', 'Begründung', 'Pro', 'Contra'] as $spalte) {
            self::assertStringContainsString($spalte, $ausgabe);
        }
        self::assertStringNotContainsString('Konfidenz', $ausgabe);
        self::assertMatchesRegularExpression('/\s78\s+gut\s/u', $ausgabe);
        self::assertMatchesRegularExpression('/'.$treffer->getId().'\s+.*PHP-Entwickler.*\s78\s/u', $ausgabe);
        self::assertStringContainsString('Symfony direkt gefragt.', $ausgabe);
        self::assertStringContainsString('+ Symfony', $ausgabe);
        self::assertStringContainsString('+ Hybrid', $ausgabe);
        self::assertStringContainsString('− Vor Ort', $ausgabe);
    }

    public function testZeigenNenntDieDatengrundlageDuennMitUmlaut(): void
    {
        $anna = $this->mitKey('anna@example.org');
        $this->profilAnlegen($anna);
        $this->trefferAnlegen($anna, 'PHP-Entwickler', '2026-12-01 10:00:00');
        $this->anbieter->daten = self::antwort(['datengrundlage' => 'duenn']);
        $befehl = $this->befehl();

        self::assertSame(Command::SUCCESS, $befehl->execute(['--email' => self::ANNA, '--zeigen' => true]));

        self::assertMatchesRegularExpression('/\s78\s+dünn\s/u', $befehl->getDisplay());
    }

    public function testOhneZeigenKeineTabelleDerBewertungen(): void
    {
        $anna = $this->mitKey('anna@example.org');
        $this->profilAnlegen($anna);
        $this->trefferAnlegen($anna, 'PHP-Entwickler', '2026-12-01 10:00:00');
        $befehl = $this->befehl();

        self::assertSame(Command::SUCCESS, $befehl->execute(['--email' => self::ANNA]));

        self::assertStringNotContainsString('Symfony direkt gefragt.', $befehl->getDisplay());
    }

    public function testIstAlsBefehlRegistriert(): void
    {
        $befehl = (new Application(self::$kernel ?? self::bootKernel()))->find('app:bewerten');

        self::assertInstanceOf(BewertenCommand::class, $befehl instanceof LazyCommand ? $befehl->getCommand() : $befehl);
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
            'pro' => ['Symfony', 'Hybrid'],
            'contra' => ['Vor Ort'],
            'datengrundlage' => 'gut',
            'aus_text' => [],
        ], $ersetzen);
    }

    private function befehl(int $tageslimit = 300): CommandTester
    {
        $container = self::getContainer();
        $llm = $this->llmBauen($this->anbieter, $tageslimit, $this->uhr);
        $bewerten = new Bewerten(
            $llm,
            $container->get(Prompts::class),
            $container->get(KandidatenprofilRepository::class),
            new Bewertungseingabe(),
            $this->em(),
            $this->uhr,
            new NullLogger(),
        );

        return new CommandTester(new BewertenCommand(
            $llm,
            $bewerten,
            $container->get(SichtungRepository::class),
            $container->get(JobsuchenderRepository::class),
        ));
    }

    private function mitKey(string $email, string $apiKey = self::TEST_API_KEY, string $am = self::TEST_API_KEY_HINTERLEGT_AM): Jobsuchender
    {
        $jobsuchender = $this->jobsuchendenAnlegen($email);
        $this->apiKeyHinterlegen($jobsuchender, $apiKey, $am);

        return $jobsuchender;
    }

    /**
     * @return list<int|null> IDs der Sichtungen in der Reihenfolge ihrer Bewertungen
     */
    private function bewerteteSichtungen(): array
    {
        $alle = self::getContainer()->get(BewertungRepository::class)->findBy([], ['id' => 'ASC']);
        $neue = array_filter($alle, static fn (Bewertung $b): bool => 'älter' !== $b->getModell());

        return array_values(array_map(static fn (Bewertung $b): ?int => $b->getSichtung()->getId(), $neue));
    }

    /**
     * @return list<string>
     */
    private function titelDerAnfragen(): array
    {
        return array_map(static function ($anfrage): string {
            self::assertSame(1, preg_match('#<titel>(.*)</titel>#', $anfrage->eingabe, $treffer));

            return $treffer[1] ?? '';
        }, $this->anbieter->anfragen);
    }

    private function profilAnlegen(Jobsuchender $jobsuchender): void
    {
        $this->em()->persist(new Kandidatenprofil($jobsuchender, 'PHP und Symfony seit 2019', 'Hybrid', new \DateTimeImmutable()));
        $this->em()->flush();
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
        $am = new \DateTimeImmutable('2026-12-01 08:00:00');
        $stelle = new Stelle('Muster GmbH', 'Kein Treffer', $am);
        $sichtung = new Sichtung($jobsuchender, $stelle, $am);
        $sichtung->ergebnisUebernehmen(new Sichtungsergebnis([], []), $am);
        $this->em()->persist($stelle);
        $this->em()->persist($sichtung);
        $this->em()->flush();
    }

    private function bewertungAnlegen(Sichtung $sichtung): void
    {
        $antwort = Bewertungsantwort::pruefen(self::antwort(['score' => 12]));
        $this->em()->persist(new Bewertung($sichtung, $antwort, 'älter', 1, new \DateTimeImmutable('2026-12-02 10:00:00')));
        $this->em()->flush();
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
