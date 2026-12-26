<?php

declare(strict_types=1);

namespace App\Tests\Service\StelleHinzufuegen;

use App\Entity\Jobsuchender;
use App\Entity\LlmVerbrauch;
use App\Entity\LlmZweck;
use App\Repository\LlmVerbrauchRepository;
use App\Service\Llm\LlmFehler;
use App\Service\Llm\LlmFehlergrund;
use App\Service\Llm\Prompts;
use App\Service\StelleHinzufuegen\Vorausfuellantwort;
use App\Service\StelleHinzufuegen\Vorausfuellen;
use App\Service\StelleHinzufuegen\Vorausfuellung;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\LlmAnbieterAttrappe;
use App\Tests\LlmBauen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

/**
 * „Vorausfüllen“ beim Hinzufügen einer Stelle per Text (Konzept § 4.3): ein LLM-Call mit eigenem Prompt und Zweck
 * „vorausfüllen“, der ins Tageslimit des Jobsuchenden zählt. Ist das Limit erreicht oder scheitert der Call, kommen
 * leere Angaben mit dem Text als Beschreibung.
 */
final class VorausfuellenTest extends KernelTestCase
{
    use JobsuchendeAnlegen;
    use LlmBauen;
    use TestzustandZuruecksetzen;

    private const string TEXT = "Muster GmbH sucht PHP-Entwickler (m/w/d) in 82377 Penzberg.\n\nAufgaben: Symfony.";

    private LlmAnbieterAttrappe $anbieter;
    private MockClock $uhr;

    protected function setUp(): void
    {
        $this->uhr = new MockClock(new \DateTimeImmutable('2026-12-10 14:00:00', new \DateTimeZone('Europe/Berlin')));
        $this->anbieter = new LlmAnbieterAttrappe(daten: [
            'firma' => 'Muster GmbH',
            'titel' => 'PHP-Entwickler (m/w/d)',
            'orte' => ['82377 Penzberg'],
            'beschreibung' => "## Aufgaben\n\nSymfony.",
        ], inputTokens: 900, outputTokens: 200);
    }

    public function testFuelltFirmaTitelOrteUndBeschreibungAusDerAntwortVor(): void
    {
        $jobsuchender = $this->mitKey('a@example.org');

        $ergebnis = $this->vorausfuellen()->vorausfuellen($jobsuchender, self::TEXT);

        self::assertTrue($ergebnis->vorausgefuellt);
        self::assertNull($ergebnis->hinweis);
        self::assertSame('Muster GmbH', $ergebnis->angaben->firma);
        self::assertSame('PHP-Entwickler (m/w/d)', $ergebnis->angaben->titel);
        self::assertSame(['82377 Penzberg'], $ergebnis->angaben->orte);
        self::assertSame("## Aufgaben\n\nSymfony.", $ergebnis->angaben->beschreibung);
    }

    public function testSchicktDenEigenenPromptMitDemTextAlsDatenUndDemSchema(): void
    {
        $jobsuchender = $this->mitKey('a@example.org');

        $this->vorausfuellen()->vorausfuellen($jobsuchender, '  '.self::TEXT."\n");

        self::assertCount(1, $this->anbieter->anfragen);
        $anfrage = $this->anbieter->anfragen[0];
        $prompt = self::getContainer()->get(Prompts::class)->laden(Vorausfuellen::PROMPT);
        self::assertSame($prompt->text, $anfrage->systemprompt);
        self::assertSame("<anzeige>\n".self::TEXT."\n</anzeige>", $anfrage->eingabe);
        self::assertSame(Vorausfuellantwort::SCHEMA, $anfrage->schema);
        self::assertSame(LlmZweck::Vorausfuellen, $anfrage->zweck);
        self::assertSame($jobsuchender, $anfrage->jobsuchender);
        self::assertSame([self::TEST_API_KEY], $this->anbieter->apiKeys, 'mit dem eigenen Key');
    }

    public function testDerCallZaehltAlsVorausfuellenInsTageslimitDesJobsuchenden(): void
    {
        $jobsuchender = $this->mitKey('a@example.org');
        $llm = $this->llmBauen($this->anbieter, standardTageslimit: 2, uhr: $this->uhr);
        self::assertSame(2, $llm->restHeute($jobsuchender));

        $this->vorausfuellen()->vorausfuellen($jobsuchender, self::TEXT);

        self::assertSame(1, $llm->restHeute($jobsuchender), 'ein Call weniger übrig');
        $verbrauch = self::getContainer()->get(LlmVerbrauchRepository::class)->findAll();
        self::assertCount(1, $verbrauch);
        self::assertSame(LlmZweck::Vorausfuellen, $verbrauch[0]->getZweck());
        self::assertSame($jobsuchender->getId(), $verbrauch[0]->getJobsuchender()->getId());
        self::assertSame(900, $verbrauch[0]->getInputTokens());
    }

    public function testAmTageslimitKommtDasFormularLeerMitDemTextInDerBeschreibung(): void
    {
        $jobsuchender = $this->mitKey('a@example.org');
        $this->verbrauchAnlegen($jobsuchender, LlmZweck::Bewerten);

        $ergebnis = $this->vorausfuellen(tageslimit: 1)->vorausfuellen($jobsuchender, self::TEXT);

        self::assertSame([], $this->anbieter->anfragen, 'kein Call');
        $this->assertLeerMitText($ergebnis);
        self::assertStringContainsString('Tageslimit', (string) $ergebnis->hinweis);
    }

    public function testEigenesTageslimitGiltAuchFuersVorausfuellen(): void
    {
        $jobsuchender = $this->mitKey('a@example.org');
        $jobsuchender->setTageslimit(0);
        $this->em()->flush();

        $ergebnis = $this->vorausfuellen(tageslimit: 300)->vorausfuellen($jobsuchender, self::TEXT);

        self::assertSame([], $this->anbieter->anfragen);
        $this->assertLeerMitText($ergebnis);
    }

    public function testScheitertDerCallKommtDasFormularLeerMitDemText(): void
    {
        $jobsuchender = $this->mitKey('a@example.org');
        $this->anbieter->fehler = new LlmFehler(LlmFehlergrund::Serverfehler, 'HTTP 529');

        $ergebnis = $this->vorausfuellen()->vorausfuellen($jobsuchender, self::TEXT);

        $this->assertLeerMitText($ergebnis);
        self::assertStringContainsString('Serverfehler', (string) $ergebnis->hinweis);
        self::assertCount(1, self::getContainer()->get(LlmVerbrauchRepository::class)->findAll(), 'der Call zählt trotzdem');
    }

    public function testAufgebrauchtesGuthabenErgibtLeereAngabenMitText(): void
    {
        $jobsuchender = $this->mitKey('a@example.org');
        $this->anbieter->fehler = new LlmFehler(LlmFehlergrund::GuthabenAufgebraucht, 'credit balance is too low');
        $vorausfuellen = $this->vorausfuellen();

        $ergebnis = $vorausfuellen->vorausfuellen($jobsuchender, self::TEXT);

        $this->assertLeerMitText($ergebnis);
        self::assertSame(Vorausfuellen::GUTHABEN_AUFGEBRAUCHT, $ergebnis->hinweis);
        self::assertStringContainsString('Claude Console', (string) $ergebnis->hinweis);

        // Der nächste Versuch fragt trotz Pause wieder an (#285)
        $this->anbieter->fehler = null;
        self::assertTrue($vorausfuellen->vorausfuellen($jobsuchender, self::TEXT)->vorausgefuellt);
        self::assertCount(2, $this->anbieter->anfragen);
    }

    public function testUngueltigeAntwortErgibtLeereAngabenMitText(): void
    {
        $jobsuchender = $this->mitKey('a@example.org');
        $this->anbieter->daten = ['firma' => 'Muster GmbH', 'titel' => 'PHP-Entwickler'];

        $ergebnis = $this->vorausfuellen()->vorausfuellen($jobsuchender, self::TEXT);

        $this->assertLeerMitText($ergebnis);
        self::assertNotNull($ergebnis->hinweis);
    }

    public function testMitAktiverKiFreigabeGehtDerCallUeberDenKeyDesAdminsInsTageslimitDerFreigabe(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('a@example.org');
        $admin = $this->jobsuchendenAnlegen('admin@example.org', istAdmin: true);
        $this->apiKeyHinterlegen($admin, 'sk-ant-api03-admin-0123456789abcdefghijklmnopqrstuvwxyz');
        $this->kiFreigabeAnlegen($jobsuchender, $admin, tageslimit: 1);

        $ergebnis = $this->vorausfuellen()->vorausfuellen($jobsuchender, self::TEXT);
        self::assertTrue($ergebnis->vorausgefuellt);
        self::assertSame(['sk-ant-api03-admin-0123456789abcdefghijklmnopqrstuvwxyz'], $this->anbieter->apiKeys);

        $zweites = $this->vorausfuellen()->vorausfuellen($jobsuchender, self::TEXT);
        self::assertFalse($zweites->vorausgefuellt, 'Tageslimit der Freigabe erreicht');
        self::assertStringContainsString('Tageslimit', (string) $zweites->hinweis);
        self::assertCount(1, $this->anbieter->anfragen);
    }

    public function testOhneApiKeyFindetKeinCallStatt(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('a@example.org');

        $ergebnis = $this->vorausfuellen()->vorausfuellen($jobsuchender, self::TEXT);

        self::assertSame([], $this->anbieter->anfragen);
        $this->assertLeerMitText($ergebnis);
        self::assertStringContainsString('Kein API-Key', (string) $ergebnis->hinweis);
    }

    public function testFehltDieBeschreibungInDerAntwortWirdDerTextZurBeschreibung(): void
    {
        $jobsuchender = $this->mitKey('a@example.org');
        $this->anbieter->daten = ['firma' => 'Muster GmbH', 'titel' => 'PHP-Entwickler', 'orte' => [], 'beschreibung' => ' '];

        $ergebnis = $this->vorausfuellen()->vorausfuellen($jobsuchender, self::TEXT);

        self::assertTrue($ergebnis->vorausgefuellt);
        self::assertSame('Muster GmbH', $ergebnis->angaben->firma);
        self::assertSame(self::TEXT, $ergebnis->angaben->beschreibung);
    }

    private function assertLeerMitText(Vorausfuellung $ergebnis): void
    {
        self::assertFalse($ergebnis->vorausgefuellt);
        self::assertSame('', $ergebnis->angaben->firma);
        self::assertSame('', $ergebnis->angaben->titel);
        self::assertSame([], $ergebnis->angaben->orte);
        self::assertSame(self::TEXT, $ergebnis->angaben->beschreibung);
        self::assertNull($ergebnis->angaben->url);
    }

    private function vorausfuellen(int $tageslimit = 300): Vorausfuellen
    {
        return new Vorausfuellen(
            $this->llmBauen($this->anbieter, $tageslimit, $this->uhr),
            self::getContainer()->get(Prompts::class),
            new NullLogger(),
        );
    }

    private function mitKey(string $email): Jobsuchender
    {
        $jobsuchender = $this->jobsuchendenAnlegen($email);
        $this->apiKeyHinterlegen($jobsuchender);

        return $jobsuchender;
    }

    private function verbrauchAnlegen(Jobsuchender $jobsuchender, LlmZweck $zweck): void
    {
        $this->em()->persist(new LlmVerbrauch($jobsuchender, $zweck, 'claude-haiku-5-5', 100, 10, $this->uhr->now()));
        $this->em()->flush();
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
