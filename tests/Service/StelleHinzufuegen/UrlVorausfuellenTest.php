<?php

declare(strict_types=1);

namespace App\Tests\Service\StelleHinzufuegen;

use App\Entity\Jobsuchender;
use App\Entity\LlmVerbrauch;
use App\Service\Llm\LlmFehler;
use App\Service\Llm\LlmFehlergrund;
use App\Service\Llm\Prompts;
use App\Service\StelleHinzufuegen\SeitenabrufFehlgeschlagen;
use App\Service\StelleHinzufuegen\UrlVorausfuellen;
use App\Service\StelleHinzufuegen\Vorausfuellen;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\LlmAnbieterAttrappe;
use App\Tests\LlmBauen;
use App\Tests\SeitenabrufAttrappe;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

/**
 * „Stelle per URL“ (Konzept § 4.3 „Manuell“): Seite abrufen, lesbaren Text daraus machen und damit vorausfüllen wie
 * beim Text; die URL wird Link der Anzeige. Kommt kaum Text, scheitert es mit einem Hinweis aufs Einfügen als Text.
 */
final class UrlVorausfuellenTest extends KernelTestCase
{
    use JobsuchendeAnlegen;
    use LlmBauen;
    use TestzustandZuruecksetzen;

    private const string URL = 'https://www.firma.example/jobs/4711';

    private LlmAnbieterAttrappe $anbieter;
    private MockClock $uhr;
    private RateLimiterFactory $limiter;

    protected function setUp(): void
    {
        $this->limiter = new RateLimiterFactory(['id' => 'url_abruf', 'policy' => 'fixed_window', 'limit' => UrlVorausfuellen::ABRUFE_PRO_MINUTE, 'interval' => '1 minute'], new InMemoryStorage());
        $this->uhr = new MockClock(new \DateTimeImmutable('2026-12-10 14:00:00', new \DateTimeZone('Europe/Berlin')));
        $this->anbieter = new LlmAnbieterAttrappe(daten: [
            'firma' => 'Beispiel Software GmbH',
            'titel' => 'PHP-Entwickler (m/w/d) Symfony',
            'orte' => ['82377 Penzberg'],
            'beschreibung' => "## Deine Aufgaben\n\n- PHP 8 und Symfony",
        ]);
    }

    public function testFuelltAusDemTextDerSeiteVorUndDieUrlWirdLinkDerAnzeige(): void
    {
        $jobsuchender = $this->mitKey('a@example.org');
        $abruf = SeitenabrufAttrappe::mitFixture('karriereseite.html');

        $ergebnis = $this->urlVorausfuellen($abruf)->vorausfuellen($jobsuchender, self::URL);

        self::assertSame([self::URL], $abruf->urls);
        self::assertCount(1, $this->anbieter->anfragen);
        self::assertStringStartsWith("<anzeige>\n# PHP-Entwickler (m/w/d) Symfony\n\n- Beispiel Software GmbH\n", $this->anbieter->anfragen[0]->eingabe);
        self::assertStringNotContainsString('dataLayer', $this->anbieter->anfragen[0]->eingabe);
        self::assertTrue($ergebnis->vorausgefuellt);
        self::assertSame('Beispiel Software GmbH', $ergebnis->angaben->firma);
        self::assertSame('PHP-Entwickler (m/w/d) Symfony', $ergebnis->angaben->titel);
        self::assertSame(['82377 Penzberg'], $ergebnis->angaben->orte);
        self::assertSame(self::URL, $ergebnis->angaben->url);
    }

    public function testMitAktiverKiFreigabeFuelltDerKeyDesAdminsVor(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('a@example.org');
        $admin = $this->jobsuchendenAnlegen('admin@example.org', istAdmin: true);
        $this->apiKeyHinterlegen($admin, 'sk-ant-api03-admin-0123456789abcdefghijklmnopqrstuvwxyz');
        $this->kiFreigabeAnlegen($jobsuchender, $admin);

        $ergebnis = $this->urlVorausfuellen(SeitenabrufAttrappe::mitFixture('karriereseite.html'))->vorausfuellen($jobsuchender, self::URL);

        self::assertTrue($ergebnis->vorausgefuellt);
        self::assertSame(['sk-ant-api03-admin-0123456789abcdefghijklmnopqrstuvwxyz'], $this->anbieter->apiKeys);
    }

    public function testOhneGueltigenApiKeyKommtDerTextInDieBeschreibungDesLeerenFormulars(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('a@example.org');
        $abruf = SeitenabrufAttrappe::mitFixture('karriereseite.html');

        $ergebnis = $this->urlVorausfuellen($abruf)->vorausfuellen($jobsuchender, self::URL);

        self::assertSame([self::URL], $abruf->urls, 'die Seite wird trotzdem abgerufen');
        self::assertSame([], $this->anbieter->anfragen, 'kein LLM-Call');
        self::assertSame([], $this->em()->getRepository(LlmVerbrauch::class)->findAll());
        self::assertFalse($ergebnis->vorausgefuellt);
        self::assertStringContainsString('Kein API-Key', (string) $ergebnis->hinweis);
        self::assertSame('', $ergebnis->angaben->firma);
        self::assertSame('', $ergebnis->angaben->titel);
        self::assertSame([], $ergebnis->angaben->orte);
        self::assertStringStartsWith("# PHP-Entwickler (m/w/d) Symfony\n\n- Beispiel Software GmbH\n", $ergebnis->angaben->beschreibung);
        self::assertStringEndsWith('Telefon +49 000 0000000', $ergebnis->angaben->beschreibung);
        self::assertSame(self::URL, $ergebnis->angaben->url);
    }

    public function testScheitertDerCallKommtDerTextInDieBeschreibungUndDieUrlBleibt(): void
    {
        $jobsuchender = $this->mitKey('a@example.org');
        $this->anbieter->fehler = new LlmFehler(LlmFehlergrund::Netz, 'Timeout');

        $ergebnis = $this->urlVorausfuellen(SeitenabrufAttrappe::mitFixture('karriereseite.html'))->vorausfuellen($jobsuchender, self::URL);

        self::assertFalse($ergebnis->vorausgefuellt);
        self::assertStringStartsWith('# PHP-Entwickler (m/w/d) Symfony', $ergebnis->angaben->beschreibung);
        self::assertSame(self::URL, $ergebnis->angaben->url);
    }

    public function testSeiteNurMitJavascriptErgibtKaumTextUndKeinenCall(): void
    {
        $jobsuchender = $this->mitKey('a@example.org');

        try {
            $this->urlVorausfuellen(SeitenabrufAttrappe::mitFixture('nur-javascript.html'))->vorausfuellen($jobsuchender, self::URL);
            self::fail('Kaum Text hätte scheitern müssen.');
        } catch (SeitenabrufFehlgeschlagen $e) {
            self::assertSame('Auf der Seite steht kaum Text, vermutlich lädt sie die Anzeige erst per JavaScript.', $e->getMessage());
        }
        self::assertSame([], $this->anbieter->anfragen);
    }

    public function testKaumTextIstWenigerAlsDieMindestlaenge(): void
    {
        $jobsuchender = $this->mitKey('a@example.org');
        $knapp = str_repeat('x', UrlVorausfuellen::MIN_TEXT - 1);

        try {
            $this->urlVorausfuellen(SeitenabrufAttrappe::mitInhalt('<p>'.$knapp.'</p>'))->vorausfuellen($jobsuchender, self::URL);
            self::fail('Kaum Text hätte scheitern müssen.');
        } catch (SeitenabrufFehlgeschlagen) {
        }

        $ergebnis = $this->urlVorausfuellen(SeitenabrufAttrappe::mitInhalt('<p>'.$knapp.'x</p>'))->vorausfuellen($jobsuchender, self::URL);
        self::assertTrue($ergebnis->vorausgefuellt);
    }

    public function testScheitertDerAbrufKommtDessenMeldung(): void
    {
        $jobsuchender = $this->mitKey('a@example.org');

        try {
            $this->urlVorausfuellen(SeitenabrufAttrappe::mitFehler(SeitenabrufFehlgeschlagen::httpStatus(404)))->vorausfuellen($jobsuchender, self::URL);
            self::fail('Der Abruf hätte scheitern müssen.');
        } catch (SeitenabrufFehlgeschlagen $e) {
            self::assertSame('Die Seite antwortet mit HTTP 404.', $e->getMessage());
        }
        self::assertSame([], $this->anbieter->anfragen);
    }

    public function testLangerTextWirdAufDieHoechstlaengeGekuerzt(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('a@example.org');
        $absatz = '<p>'.str_repeat('Viel Text über die Stelle. ', 100).'</p>';

        $ergebnis = $this->urlVorausfuellen(SeitenabrufAttrappe::mitInhalt(str_repeat($absatz, 30)))->vorausfuellen($jobsuchender, self::URL);

        $laenge = mb_strlen($ergebnis->angaben->beschreibung);
        self::assertLessThanOrEqual(Vorausfuellen::MAX_TEXT, $laenge);
        self::assertGreaterThan(Vorausfuellen::MAX_TEXT - 30, $laenge);
    }

    public function testEinfacherText(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('a@example.org');
        $text = "Koch (m/w/d) gesucht\n\n".str_repeat('Wir kochen regional. ', 20);

        $ergebnis = $this->urlVorausfuellen(SeitenabrufAttrappe::mitInhalt($text, 'text/plain'))->vorausfuellen($jobsuchender, self::URL);

        self::assertSame(trim($text), $ergebnis->angaben->beschreibung);
    }

    public function testHoechstensFuenfAbrufeProMinuteJeJobsuchendem(): void
    {
        self::assertSame(5, UrlVorausfuellen::ABRUFE_PRO_MINUTE);
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $bert = $this->jobsuchendenAnlegen('bert@example.org');
        $abruf = SeitenabrufAttrappe::mitFixture('karriereseite.html');

        for ($i = 0; $i < UrlVorausfuellen::ABRUFE_PRO_MINUTE; ++$i) {
            $this->urlVorausfuellen($abruf)->vorausfuellen($anna, self::URL);
        }

        try {
            $this->urlVorausfuellen($abruf)->vorausfuellen($anna, self::URL);
            self::fail('Der 6. Abruf in einer Minute hätte gedrosselt werden müssen.');
        } catch (SeitenabrufFehlgeschlagen $e) {
            self::assertSame('Höchstens 5 Links pro Minute ruft der Jobfinder für dich ab. Versuch es in einer Minute noch einmal.', $e->getMessage());
        }
        self::assertCount(UrlVorausfuellen::ABRUFE_PRO_MINUTE, $abruf->urls, 'der gedrosselte Link wird nicht abgerufen');

        // Die Drosselung gilt je Jobsuchendem.
        $this->urlVorausfuellen($abruf)->vorausfuellen($bert, self::URL);
        self::assertCount(UrlVorausfuellen::ABRUFE_PRO_MINUTE + 1, $abruf->urls);
    }

    public function testAuchGescheiterteAbrufeZaehlen(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $abruf = SeitenabrufAttrappe::mitFehler(SeitenabrufFehlgeschlagen::httpStatus(404));

        for ($i = 0; $i < UrlVorausfuellen::ABRUFE_PRO_MINUTE; ++$i) {
            try {
                $this->urlVorausfuellen($abruf)->vorausfuellen($anna, self::URL);
            } catch (SeitenabrufFehlgeschlagen) {
            }
        }

        try {
            $this->urlVorausfuellen($abruf)->vorausfuellen($anna, self::URL);
            self::fail('Der 6. Abruf in einer Minute hätte gedrosselt werden müssen.');
        } catch (SeitenabrufFehlgeschlagen $e) {
            self::assertStringStartsWith('Höchstens 5 Links pro Minute', $e->getMessage());
        }
        self::assertCount(UrlVorausfuellen::ABRUFE_PRO_MINUTE, $abruf->urls);
    }

    private function urlVorausfuellen(SeitenabrufAttrappe $abruf): UrlVorausfuellen
    {
        return new UrlVorausfuellen(
            $abruf,
            new Vorausfuellen(
                $this->llmBauen($this->anbieter, uhr: $this->uhr),
                self::getContainer()->get(Prompts::class),
                new NullLogger(),
            ),
            $this->limiter,
        );
    }

    private function mitKey(string $email): Jobsuchender
    {
        $jobsuchender = $this->jobsuchendenAnlegen($email);
        $this->apiKeyHinterlegen($jobsuchender);

        return $jobsuchender;
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
