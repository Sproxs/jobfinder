<?php

declare(strict_types=1);

namespace App\Tests\Service\Llm;

use App\Entity\Jobsuchender;
use App\Entity\KiFreigabeAnfrage;
use App\Repository\KiFreigabeAnfrageRepository;
use App\Service\Llm\ApiKeyHinterlegung;
use App\Service\Llm\ApiKeyNichtGespeichert;
use App\Service\Llm\ApiKeyVerschluesselung;
use App\Service\Llm\LlmFehler;
use App\Service\Llm\LlmFehlergrund;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\LlmAnbieterAttrappe;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

/**
 * Eigenen API-Key hinterlegen, ersetzen und löschen (ADR 0006, K1, K4, K5, K8, Q6, Q7).
 */
final class ApiKeyHinterlegungTest extends KernelTestCase
{
    use TestzustandZuruecksetzen;
    use JobsuchendeAnlegen;

    private const string KEY = 'sk-ant-api03-eigener-key-9876543210zyxwvutsrqponmlkjihgfedcbaWXYZ';
    private const string SERVER_SCHLUESSEL = 'MDEyMzQ1Njc4OWFiY2RlZjAxMjM0NTY3ODlhYmNkZWY=';

    private LlmAnbieterAttrappe $anbieter;
    private MockClock $uhr;
    private BufferingLogger $logger;
    private Jobsuchender $jobsuchender;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->anbieter = new LlmAnbieterAttrappe();
        $this->uhr = new MockClock(new \DateTimeImmutable('2026-12-10 18:00:00', new \DateTimeZone('Europe/Berlin')));
        $this->logger = new BufferingLogger();
        $this->jobsuchender = $this->jobsuchendenAnlegen('anna@example.org');
    }

    protected function tearDown(): void
    {
        // Sonst schreibt der BufferingLogger übrige Einträge beim Aufräumen nach stderr
        $this->logger->cleanLogs();
        parent::tearDown();
    }

    private function hinterlegung(string $serverSchluessel = self::SERVER_SCHLUESSEL): ApiKeyHinterlegung
    {
        return new ApiKeyHinterlegung(
            new ApiKeyVerschluesselung($serverSchluessel),
            $this->anbieter,
            self::getContainer()->get(EntityManagerInterface::class),
            new RateLimiterFactory(['id' => 'api_key_pruefung', 'policy' => 'fixed_window', 'limit' => 5, 'interval' => '1 hour'], new InMemoryStorage()),
            $this->uhr,
            $this->logger,
            self::getContainer()->get(KiFreigabeAnfrageRepository::class),
        );
    }

    private function spalte(): mixed
    {
        return self::getContainer()->get(Connection::class)->fetchOne(
            'SELECT api_key_verschluesselt FROM jobsuchender WHERE id = ?',
            [$this->jobsuchender->getId()],
        );
    }

    private function fehler(ApiKeyHinterlegung $hinterlegung, string $eingabe): ApiKeyNichtGespeichert
    {
        try {
            $hinterlegung->hinterlegen($this->jobsuchender, $eingabe);
        } catch (ApiKeyNichtGespeichert $fehler) {
            return $fehler;
        }

        self::fail('ApiKeyNichtGespeichert erwartet');
    }

    public function testHinterlegtDenGeprueftenKeyNurVerschluesselt(): void
    {
        $hinterlegung = $this->hinterlegung();

        $hinterlegung->hinterlegen($this->jobsuchender, '  '.self::KEY."\n");

        self::assertSame([self::KEY], $this->anbieter->gepruefteKeys, 'geprüft wird der Key ohne Leerraum');
        $spalte = $this->spalte();
        self::assertIsString($spalte);
        self::assertNotSame('', $spalte);
        self::assertStringNotContainsString(self::KEY, $spalte);
        self::assertStringNotContainsString('sk-ant', $spalte);
        self::assertSame(self::KEY, (new ApiKeyVerschluesselung(self::SERVER_SCHLUESSEL))->entschluesseln($spalte));

        $stand = $hinterlegung->stand($this->jobsuchender);
        self::assertTrue($stand->hinterlegt);
        self::assertEquals($this->uhr->now(), $stand->hinterlegtAm);
        self::assertSame('WXYZ', $stand->letzteVierZeichen);
        self::assertNull($stand->ungueltigSeit);
        self::assertFalse($stand->mussNeuEingegebenWerden());
    }

    public function testEinGueltigerKeyErledigtEineOffeneAnfrageDerKiFreigabe(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist(new KiFreigabeAnfrage($this->jobsuchender, new \DateTimeImmutable('2026-12-09 10:00:00')));
        $em->flush();

        $this->hinterlegung()->hinterlegen($this->jobsuchender, self::KEY);

        $em->clear();
        self::assertNull(self::getContainer()->get(KiFreigabeAnfrageRepository::class)->vonJobsuchendem($this->jobsuchender));
    }

    public function testEinAbgelehnterKeyLaesstDieAnfrageStehenUndEineAblehnungBleibt(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $anfrage = new KiFreigabeAnfrage($this->jobsuchender, new \DateTimeImmutable('2026-12-09 10:00:00'));
        $em->persist($anfrage);
        $em->flush();
        $this->anbieter->pruefFehler = new LlmFehler(LlmFehlergrund::Zugang, 'invalid x-api-key');
        $this->fehler($this->hinterlegung(), self::KEY);
        self::assertNotNull(self::getContainer()->get(KiFreigabeAnfrageRepository::class)->vonJobsuchendem($this->jobsuchender), 'ohne gültigen Key bleibt die Anfrage offen');

        $anfrage->ablehnen(new \DateTimeImmutable('2026-12-10 10:00:00'));
        $em->flush();
        $this->anbieter->pruefFehler = null;
        $this->hinterlegung()->hinterlegen($this->jobsuchender, self::KEY);

        $em->clear();
        self::assertNotNull(self::getContainer()->get(KiFreigabeAnfrageRepository::class)->vonJobsuchendem($this->jobsuchender)?->getAbgelehntAm());
    }

    public function testErsetzenHinterlegtDenNeuenKeyMitNeuemZeitpunkt(): void
    {
        $hinterlegung = $this->hinterlegung();
        $hinterlegung->hinterlegen($this->jobsuchender, self::KEY);
        $vorher = $this->spalte();

        $this->uhr->sleep(3600);
        $hinterlegung->hinterlegen($this->jobsuchender, 'sk-ant-api03-neuer-key-1234');

        self::assertNotSame($vorher, $this->spalte());
        $stand = $hinterlegung->stand($this->jobsuchender);
        self::assertSame('1234', $stand->letzteVierZeichen);
        self::assertEquals($this->uhr->now(), $stand->hinterlegtAm);
    }

    public function testEinNeuHinterlegterKeyHebtUngueltigSeitAuf(): void
    {
        $hinterlegung = $this->hinterlegung();
        $hinterlegung->hinterlegen($this->jobsuchender, self::KEY);
        $this->jobsuchender->apiKeyUngueltigMarkieren(new \DateTimeImmutable('2026-12-10 17:00:00'));
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        self::assertNotNull($hinterlegung->stand($this->jobsuchender)->ungueltigSeit);

        $hinterlegung->hinterlegen($this->jobsuchender, 'sk-ant-api03-neuer-key-1234');

        self::assertNull($hinterlegung->stand($this->jobsuchender)->ungueltigSeit);
        self::assertNull(self::getContainer()->get(Connection::class)->fetchOne(
            'SELECT api_key_ungueltig_seit FROM jobsuchender WHERE id = ?',
            [$this->jobsuchender->getId()],
        ));
    }

    public function testLoeschenEntferntKeyUndZeitpunkte(): void
    {
        $hinterlegung = $this->hinterlegung();
        $hinterlegung->hinterlegen($this->jobsuchender, self::KEY);
        $this->jobsuchender->apiKeyUngueltigMarkieren(new \DateTimeImmutable('2026-12-10 17:00:00'));

        $hinterlegung->loeschen($this->jobsuchender);

        self::assertNull($this->spalte());
        $stand = $hinterlegung->stand($this->jobsuchender);
        self::assertFalse($stand->hinterlegt);
        self::assertNull($stand->hinterlegtAm);
        self::assertNull($stand->ungueltigSeit);
    }

    /**
     * @return iterable<string, array{LlmFehlergrund, string}>
     */
    public static function ablehnungen(): iterable
    {
        yield 'Key ungültig' => [LlmFehlergrund::Zugang, 'abgelehnt'];
        yield 'keine Berechtigung' => [LlmFehlergrund::Anfrage, 'abgelehnt'];
        yield 'nicht erreichbar' => [LlmFehlergrund::Netz, 'nicht erreichbar'];
        yield 'überlastet' => [LlmFehlergrund::Serverfehler, 'nicht erreichbar'];
    }

    #[DataProvider('ablehnungen')]
    public function testBeiAblehnungOderNichterreichbarkeitWirdNichtsGespeichert(LlmFehlergrund $grund, string $meldung): void
    {
        // Der Anbieter zitiert den Key in seiner Meldung; weder Meldung noch Log dürfen ihn enthalten
        $this->anbieter->pruefFehler = new LlmFehler($grund, 'invalid x-api-key '.self::KEY);

        $fehler = $this->fehler($this->hinterlegung(), self::KEY);

        self::assertStringContainsString($meldung, $fehler->getMessage());
        self::assertStringNotContainsString(self::KEY, $fehler->getMessage());
        self::assertNull($fehler->getPrevious());
        self::assertNull($this->spalte());
        self::assertFalse($this->hinterlegung()->stand($this->jobsuchender)->hinterlegt);

        $logs = $this->logger->cleanLogs();
        self::assertNotSame([], $logs, 'die Ablehnung steht im Log');
        self::assertStringNotContainsString(self::KEY, json_encode($logs, \JSON_THROW_ON_ERROR));
    }

    public function testEinAbgelehnterNeuerKeyLaesstDenAltenStehen(): void
    {
        $hinterlegung = $this->hinterlegung();
        $hinterlegung->hinterlegen($this->jobsuchender, self::KEY);
        $vorher = $this->spalte();

        $this->anbieter->pruefFehler = new LlmFehler(LlmFehlergrund::Zugang, 'HTTP 401');
        $this->fehler($hinterlegung, 'sk-ant-api03-falscher-key');

        self::assertSame($vorher, $this->spalte());
        self::assertSame('WXYZ', $hinterlegung->stand($this->jobsuchender)->letzteVierZeichen);
    }

    public function testHoechstensFuenfPruefungenProStundeJeJobsuchendem(): void
    {
        $hinterlegung = $this->hinterlegung();
        $this->anbieter->pruefFehler = new LlmFehler(LlmFehlergrund::Zugang, 'HTTP 401');
        for ($i = 0; $i < 5; ++$i) {
            $this->fehler($hinterlegung, self::KEY);
        }

        $this->anbieter->pruefFehler = null;
        $fehler = $this->fehler($hinterlegung, self::KEY);

        self::assertStringContainsString('5 Prüfungen pro Stunde', $fehler->getMessage());
        self::assertCount(5, $this->anbieter->gepruefteKeys, 'die sechste Prüfung findet nicht statt');
        self::assertNull($this->spalte());

        // Ein anderer Jobsuchender hat sein eigenes Kontingent
        $bernd = $this->jobsuchendenAnlegen('bernd@example.org');
        $hinterlegung->hinterlegen($bernd, self::KEY);
        self::assertTrue($hinterlegung->stand($bernd)->hinterlegt);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function ungueltigeEingaben(): iterable
    {
        yield 'leer' => [''];
        yield 'nur Leerraum' => ["  \n"];
        yield 'Leerzeichen im Key' => ['sk-ant-api03 mit leerzeichen'];
        yield 'Zeilenumbruch im Key' => ["sk-ant-api03\r\nX-Header: 1"];
        yield 'zu lang' => ['sk-ant-'.str_repeat('a', 500)];
    }

    #[DataProvider('ungueltigeEingaben')]
    public function testUngueltigeEingabenWerdenOhnePruefungAbgelehnt(string $eingabe): void
    {
        $this->fehler($this->hinterlegung(), $eingabe);

        self::assertSame([], $this->anbieter->gepruefteKeys);
        self::assertNull($this->spalte());
    }

    public function testOhneServerSchluesselLaesstSichKeinKeySpeichern(): void
    {
        $hinterlegung = $this->hinterlegung('');

        self::assertFalse($hinterlegung->istEingerichtet());
        $fehler = $this->fehler($hinterlegung, self::KEY);

        self::assertStringContainsString('LLM_KEY_SCHLUESSEL', $fehler->getMessage());
        self::assertSame([], $this->anbieter->gepruefteKeys, 'ohne Server-Schlüssel wird nicht erst geprüft');
        self::assertNull($this->spalte());
    }

    public function testEinNichtEntschluesselbarerKeyGiltAlsNeuEinzugeben(): void
    {
        $this->hinterlegung()->hinterlegen($this->jobsuchender, self::KEY);

        // z. B. nach einer Wiederherstellung auf einem Server mit anderem LLM_KEY_SCHLUESSEL
        $stand = $this->hinterlegung(base64_encode(str_repeat('x', 32)))->stand($this->jobsuchender);

        self::assertTrue($stand->hinterlegt);
        self::assertNull($stand->letzteVierZeichen);
        self::assertTrue($stand->mussNeuEingegebenWerden());
    }
}
