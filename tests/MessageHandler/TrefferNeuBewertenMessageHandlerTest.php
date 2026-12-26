<?php

declare(strict_types=1);

namespace App\Tests\MessageHandler;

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
use App\Repository\BewertungRepository;
use App\Service\Bewertung\Bewertungsantwort;
use App\Service\Llm\Llm;
use App\Service\Llm\LlmFehler;
use App\Service\Llm\LlmFehlergrund;
use App\Service\Sichtung\Sichtungsergebnis;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\LlmAnbieterAttrappe;
use App\Tests\LlmBauen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;

/**
 * „Neu bewerten“ als eigene Message (Konzept § 4.6): erzeugt eine zusätzliche Bewertung, die früheren bleiben.
 * Was über das Tageslimit geht, wird am nächsten Tag nachgeholt. Das LLM ist eine Attrappe.
 */
final class TrefferNeuBewertenMessageHandlerTest extends KernelTestCase
{
    use JobsuchendeAnlegen;
    use LlmBauen;
    use TestzustandZuruecksetzen;
    use ClockSensitiveTrait;

    private const string JETZT = '2026-12-10 14:00:00';
    private const string ANGEFORDERT = '2026-12-10 13:59:00';

    private LlmAnbieterAttrappe $anbieter;

    /** Uhr des Tageslimits */
    private MockClock $llmUhr;

    protected function setUp(): void
    {
        $this->anbieter = new LlmAnbieterAttrappe(daten: self::antwort(['score' => 55, 'begruendung' => 'Neu bewertet.']));
        self::mockTime(self::berlin(self::JETZT));
    }

    public function testErzeugtEineZusaetzlicheBewertungUndDieFruehereBleibt(): void
    {
        $this->llmEinsetzen();
        $sichtung = $this->trefferMitProfilAnlegen();
        $this->bewertungAnlegen($sichtung, '2026-12-02 10:00:00');

        $this->handler()(self::nachricht($sichtung));

        self::assertCount(1, $this->anbieter->anfragen);
        self::assertSame(
            [[78, 'Symfony direkt gefragt.', '2026-12-02 10:00'], [55, 'Neu bewertet.', '2026-12-10 14:00']],
            $this->bewertungen(),
        );
        $aktuelle = self::getContainer()->get(BewertungRepository::class)->aktuelleVon($this->neuGeladen($sichtung));
        self::assertSame(55, $aktuelle?->getScore(), 'aktuell ist die neue');
    }

    public function testBewertetAuchEinenTrefferOhneBewertung(): void
    {
        $this->llmEinsetzen();
        $sichtung = $this->trefferMitProfilAnlegen();

        $this->handler()(self::nachricht($sichtung));

        self::assertSame([[55, 'Neu bewertet.', '2026-12-10 14:00']], $this->bewertungen());
    }

    public function testWiederholteMessageErzeugtKeineWeitereBewertung(): void
    {
        $this->llmEinsetzen();
        $sichtung = $this->trefferMitProfilAnlegen();
        $this->bewertungAnlegen($sichtung, '2026-12-02 10:00:00');

        $this->handler()(self::nachricht($sichtung));
        $this->handler()(self::nachricht($sichtung));

        self::assertCount(1, $this->anbieter->anfragen, 'nur ein Call');
        self::assertCount(2, $this->bewertungen());
    }

    public function testEinErneuterWunschDanachErzeugtNochEineBewertung(): void
    {
        $this->llmEinsetzen();
        $sichtung = $this->trefferMitProfilAnlegen();
        $this->handler()(self::nachricht($sichtung));

        self::mockTime(self::berlin('2026-12-10 15:00:00'));
        $this->handler()(new TrefferNeuBewerten((int) $sichtung->getId(), self::berlin('2026-12-10 14:30:00')));

        self::assertCount(2, $this->anbieter->anfragen);
        self::assertCount(2, $this->bewertungen());
    }

    public function testUnbekannteSichtungWirdUebersprungen(): void
    {
        $this->llmEinsetzen();

        $this->handler()(new TrefferNeuBewerten(4711, self::berlin(self::ANGEFORDERT)));

        self::assertSame([], $this->anbieter->anfragen);
    }

    public function testOhneApiKeyKeinCallUndKeinFehler(): void
    {
        $this->llmEinsetzen();
        $sichtung = $this->trefferMitProfilAnlegen(apiKey: false);

        $this->nachrichtSchicken(self::nachricht($sichtung));
        $this->workerLaufenLassen(1);

        self::assertSame([], $this->anbieter->anfragen);
        self::assertSame([], $this->bewertungen());
        self::assertSame(0, $this->anzahlIn('async'));
        self::assertSame(0, $this->anzahlIn('failed'));
    }

    public function testMitUngueltigemApiKeyKeinCallUndKeinFehler(): void
    {
        $this->llmEinsetzen();
        $sichtung = $this->trefferMitProfilAnlegen();
        $sichtung->getJobsuchender()->apiKeyUngueltigMarkieren(self::berlin('2026-12-09 10:00:00'));
        $this->em()->flush();

        $this->nachrichtSchicken(self::nachricht($sichtung));
        $this->workerLaufenLassen(1);

        self::assertSame([], $this->anbieter->anfragen);
        self::assertSame(0, $this->anzahlIn('async'));
        self::assertSame(0, $this->anzahlIn('failed'));
    }

    /**
     * Bei leerem Guthaben wartet „neu bewerten“ bis zum Ende der Pause (eine Stunde), nicht bis zum nächsten Tag (#285).
     */
    public function testAufgebrauchtesGuthabenWartetBisZumEndeDerPause(): void
    {
        $this->anbieter->fehler = new LlmFehler(LlmFehlergrund::GuthabenAufgebraucht, 'HTTP 400 – Your credit balance is too low');
        $this->llmEinsetzen();
        $sichtung = $this->trefferMitProfilAnlegen();

        $this->nachrichtSchicken(self::nachricht($sichtung));
        $this->workerLaufenLassen(1);

        self::assertCount(1, $this->anbieter->anfragen);
        self::assertSame([], $this->bewertungen());
        self::assertSame(0, $this->anzahlIn('async'), 'heute nicht mehr verfügbar');
        self::assertSame(0, $this->anzahlIn('failed'));
        $wartend = $this->wartendeNachrichten();
        self::assertCount(1, $wartend, 'wartet auf das Ende der Pause');
        self::assertEqualsWithDelta(3600, $wartend[0], 60);
    }

    public function testDerKeyDesJobsuchendenGehtMit(): void
    {
        $this->llmEinsetzen();
        $sichtung = $this->trefferMitProfilAnlegen();

        $this->handler()(self::nachricht($sichtung));

        self::assertSame([self::TEST_API_KEY], $this->anbieter->apiKeys);
    }

    public function testVerworfenerTrefferWirdNichtBewertet(): void
    {
        $this->llmEinsetzen();
        $sichtung = $this->trefferMitProfilAnlegen();
        $sichtung->standWechseln(Bewerbungsstand::Verworfen, self::berlin(self::ANGEFORDERT));
        $this->em()->flush();

        $this->handler()(self::nachricht($sichtung));

        self::assertSame([], $this->anbieter->anfragen);
        self::assertSame([], $this->bewertungen());
    }

    public function testOhneKandidatenprofilKeinCall(): void
    {
        $this->llmEinsetzen();
        $sichtung = $this->trefferMitProfilAnlegen(mitProfil: false);

        $this->handler()(self::nachricht($sichtung));

        self::assertSame([], $this->anbieter->anfragen);
    }

    public function testAmTageslimitWirdAmNaechstenTagNachgeholt(): void
    {
        $this->llmEinsetzen(tageslimit: 1);
        $sichtung = $this->trefferMitProfilAnlegen();
        $this->bewertungAnlegen($sichtung, '2026-12-02 10:00:00');
        $this->em()->persist(new LlmVerbrauch($sichtung->getJobsuchender(), LlmZweck::Probe, 'claude-haiku-5-5', 1, 1, self::berlin('2026-12-10 09:00:00')));
        $this->em()->flush();

        $this->nachrichtSchicken(self::nachricht($sichtung));
        $this->workerLaufenLassen(1);

        self::assertSame([], $this->anbieter->anfragen, 'kein Call über das Limit');
        self::assertCount(1, $this->bewertungen(), 'nur die frühere');
        self::assertSame(0, $this->anzahlIn('async'), 'heute nicht mehr verfügbar');
        self::assertSame(0, $this->anzahlIn('failed'));

        $wartend = $this->wartendeNachrichten();
        self::assertCount(1, $wartend, 'wartet auf den nächsten Tag');
        // JETZT ist 14:00 in Berlin, der nächste Kalendertag beginnt 10 Stunden später.
        self::assertEqualsWithDelta(10 * 3600, $wartend[0], 60);
    }

    public function testAmNaechstenTagEntstehtDieBewertung(): void
    {
        $this->llmEinsetzen(tageslimit: 1);
        $sichtung = $this->trefferMitProfilAnlegen();
        $this->em()->persist(new LlmVerbrauch($sichtung->getJobsuchender(), LlmZweck::Probe, 'claude-haiku-5-5', 1, 1, self::berlin('2026-12-10 09:00:00')));
        $this->em()->flush();
        $this->handler()(self::nachricht($sichtung));
        self::assertSame([], $this->anbieter->anfragen);

        // Die Message kommt am nächsten Tag wieder; dann ist das Limit frei.
        self::mockTime(self::berlin('2026-12-11 00:00:30'));
        $this->llmUhr->modify('2026-12-11 00:00:30');
        $this->handler()(self::nachricht($sichtung));

        self::assertCount(1, $this->anbieter->anfragen);
        self::assertSame([[55, 'Neu bewertet.', '2026-12-11 00:00']], $this->bewertungen());
    }

    public function testVoruebergehenderFehlerDesAnbietersWirdVomMessengerWiederholt(): void
    {
        $this->anbieter->fehler = new LlmFehler(LlmFehlergrund::Serverfehler, 'HTTP 529 overloaded_error');
        $this->llmEinsetzen();
        $sichtung = $this->trefferMitProfilAnlegen();

        $this->nachrichtSchicken(self::nachricht($sichtung));
        $this->workerLaufenLassen(4);

        self::assertCount(4, $this->anbieter->anfragen, 'ein Versuch und drei Wiederholungen');
        self::assertSame([], $this->bewertungen());
        self::assertSame(1, $this->anzahlIn('failed'));
    }

    public function testUngueltigeAntwortWirdNichtWiederholt(): void
    {
        $this->anbieter->daten = self::antwort(['score' => 140]);
        $this->llmEinsetzen();
        $sichtung = $this->trefferMitProfilAnlegen();

        $this->nachrichtSchicken(self::nachricht($sichtung));
        $this->workerLaufenLassen(1);

        self::assertCount(1, $this->anbieter->anfragen, 'nur ein Call');
        self::assertSame([], $this->bewertungen());
        self::assertSame(0, $this->anzahlIn('async'));
        self::assertSame(0, $this->anzahlIn('failed'));
        self::assertSame([], $this->wartendeNachrichten());
    }

    /**
     * Ersetzt das LLM im Container durch eines mit der Attrappe; muss vor dem ersten Zugriff auf den Handler laufen.
     */
    private function llmEinsetzen(int $tageslimit = 300): void
    {
        $this->llmUhr = new MockClock(self::berlin(self::JETZT));
        self::getContainer()->set(Llm::class, $this->llmBauen($this->anbieter, $tageslimit, $this->llmUhr));
    }

    private function handler(): TrefferNeuBewertenMessageHandler
    {
        return self::getContainer()->get(TrefferNeuBewertenMessageHandler::class);
    }

    private static function nachricht(Sichtung $sichtung): TrefferNeuBewerten
    {
        return new TrefferNeuBewerten((int) $sichtung->getId(), self::berlin(self::ANGEFORDERT));
    }

    private function nachrichtSchicken(object $nachricht): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch($nachricht);
    }

    private function workerLaufenLassen(int $limit): void
    {
        $kernel = self::$kernel;
        self::assertNotNull($kernel);
        $worker = new CommandTester((new Application($kernel))->find('messenger:consume'));
        $worker->execute(['receivers' => ['async'], '--limit' => $limit, '--time-limit' => 5, '--sleep' => 0.05]);
    }

    private function anzahlIn(string $transport): int
    {
        $transport = self::getContainer()->get('messenger.transport.'.$transport);
        self::assertInstanceOf(MessageCountAwareInterface::class, $transport);

        return $transport->getMessageCount();
    }

    /**
     * Messages im Transport `async`, die erst später verfügbar werden, mit ihrer Wartezeit in Sekunden.
     *
     * @return list<float>
     */
    private function wartendeNachrichten(): array
    {
        /** @var list<string|float> $wartezeiten */
        $wartezeiten = $this->em()->getConnection()->fetchFirstColumn(
            "SELECT EXTRACT(EPOCH FROM available_at - created_at) FROM messenger_messages WHERE queue_name = 'default' AND available_at > created_at + INTERVAL '1 minute' ORDER BY id",
        );

        return array_map(floatval(...), $wartezeiten);
    }

    /**
     * @return list<array{int, string, string}> Score, Begründung und Zeitpunkt (Berlin) aller Bewertungen, älteste zuerst
     */
    private function bewertungen(): array
    {
        $this->em()->clear();

        return array_map(
            static fn (Bewertung $bewertung): array => [
                $bewertung->getScore(),
                $bewertung->getBegruendung(),
                $bewertung->getErstelltAm()->setTimezone(new \DateTimeZone('Europe/Berlin'))->format('Y-m-d H:i'),
            ],
            self::getContainer()->get(BewertungRepository::class)->findBy([], ['erstelltAm' => 'ASC', 'id' => 'ASC']),
        );
    }

    private function trefferMitProfilAnlegen(bool $mitProfil = true, bool $apiKey = true): Sichtung
    {
        $jobsuchender = $this->jobsuchendenAnlegen('anna@example.org');
        if ($mitProfil) {
            $this->profilAnlegen($jobsuchender);
        }
        if ($apiKey) {
            $this->apiKeyHinterlegen($jobsuchender);
        }

        $am = new \DateTimeImmutable('2026-12-01 10:00:00');
        $stelle = new Stelle('Muster GmbH', 'PHP-Entwickler', $am);
        $stelle->setBeschreibung('Wir suchen Verstärkung für Symfony.');
        $sichtung = new Sichtung($jobsuchender, $stelle, $am);
        $sichtung->ergebnisUebernehmen(new Sichtungsergebnis([1], []), $am);
        $this->em()->persist($stelle);
        $this->em()->persist($sichtung);
        $this->em()->flush();

        return $sichtung;
    }

    private function profilAnlegen(Jobsuchender $jobsuchender): void
    {
        $this->em()->persist(new Kandidatenprofil($jobsuchender, 'PHP und Symfony seit 2019', 'Hybrid', new \DateTimeImmutable('2026-12-01 09:00:00')));
        $this->em()->flush();
    }

    private function bewertungAnlegen(Sichtung $sichtung, string $amInBerlin): void
    {
        $this->em()->persist(new Bewertung($sichtung, Bewertungsantwort::pruefen(self::antwort()), 'claude-haiku-5-5', 1, self::berlin($amInBerlin)));
        $this->em()->flush();
    }

    private function neuGeladen(Sichtung $sichtung): Sichtung
    {
        $this->em()->clear();
        $geladen = $this->em()->find(Sichtung::class, $sichtung->getId());
        self::assertInstanceOf(Sichtung::class, $geladen);

        return $geladen;
    }

    private static function berlin(string $zeit): \DateTimeImmutable
    {
        return new \DateTimeImmutable($zeit, new \DateTimeZone('Europe/Berlin'));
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
            'contra' => ['Vor Ort'],
            'datengrundlage' => 'gut',
            'aus_text' => ['tech_stack' => ['PHP', 'Symfony']],
        ], $ersetzen);
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
