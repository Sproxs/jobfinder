<?php

declare(strict_types=1);

namespace App\Tests\MessageHandler;

use App\Entity\Bewerbungsstand;
use App\Entity\Bewertung;
use App\Entity\Jobsuchender;
use App\Entity\Kandidatenprofil;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Message\BewertungenNachholen;
use App\MessageHandler\BewertungenNachholenMessageHandler;
use App\Repository\BewertungRepository;
use App\Service\Bewertung\Bewertungsantwort;
use App\Service\Llm\ApiKeyVerschluesselung;
use App\Service\Llm\Llm;
use App\Service\Llm\LlmAnfrage;
use App\Service\Llm\LlmFehler;
use App\Service\Llm\LlmFehlergrund;
use App\Service\Sichtung\Sichtungsergebnis;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\LlmAnbieterAttrappe;
use App\Tests\LlmBauen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;

/**
 * Stündliches Nachholen fehlender Bewertungen (Konzept § 3 „Bewerten und Nachholen“, ADR 0006 K7). Das LLM ist eine
 * Attrappe, die der Test im Container an die Stelle des echten Anbieters setzt.
 */
final class BewertungenNachholenMessageHandlerTest extends KernelTestCase
{
    use JobsuchendeAnlegen;
    use LlmBauen;
    use TestzustandZuruecksetzen;
    use ClockSensitiveTrait;

    private const string KEY_ANNA = 'sk-ant-api03-anna-0123456789abcdefghijklmnopqrstuvwxyz';
    private const string KEY_FRITZ = 'sk-ant-api03-fritz-9876543210zyxwvutsrqponmlkjihgfedcba';

    private const string JETZT = '2026-12-10 14:00:00';

    private LlmAnbieterAttrappe $anbieter;

    protected function setUp(): void
    {
        $this->anbieter = new LlmAnbieterAttrappe(daten: self::antwort());
    }

    public function testBewertetTrefferOhneBewertungAeltesteZuerstOhneVerworfeneUndAbsagen(): void
    {
        $this->llmEinsetzen();
        $anna = $this->jobsuchenderMitProfil('anna@example.org');
        $bert = $this->jobsuchenderMitProfil('bert@example.org');
        $juenger = $this->trefferAnlegen($anna, 'Jüngerer Treffer', '2026-12-05 10:00:00');
        $aeltester = $this->trefferAnlegen($bert, 'Ältester Treffer', '2026-11-28 10:00:00');
        $aelter = $this->trefferAnlegen($anna, 'Älterer Treffer', '2026-12-01 10:00:00');
        $beworben = $this->trefferAnlegen($anna, 'Beworben', '2026-12-07 10:00:00', Bewerbungsstand::Beworben);
        $this->trefferAnlegen($anna, 'Verworfen', '2026-11-20 10:00:00', Bewerbungsstand::Verworfen);
        $this->trefferAnlegen($anna, 'Absage', '2026-11-20 10:00:00', Bewerbungsstand::Absage);
        $this->sichtungOhneTrefferAnlegen($anna);
        $schonBewertet = $this->trefferAnlegen($anna, 'Schon bewertet', '2026-11-20 10:00:00');
        $this->bewertungAnlegen($schonBewertet);

        $this->nachholen();

        self::assertSame(['Ältester Treffer', 'Älterer Treffer', 'Jüngerer Treffer', 'Beworben'], $this->titelDerAnfragen());
        self::assertSame(
            [$schonBewertet->getId(), $aeltester->getId(), $aelter->getId(), $juenger->getId(), $beworben->getId()],
            $this->bewerteteSichtungen(),
        );
    }

    public function testHoertAufWennDasTageslimitErreichtIst(): void
    {
        $this->llmEinsetzen(tageslimit: 2);
        $anna = $this->jobsuchenderMitProfil('anna@example.org');
        $dritter = $this->trefferAnlegen($anna, 'Dritter', '2026-12-03 10:00:00');
        $erster = $this->trefferAnlegen($anna, 'Erster', '2026-12-01 10:00:00');
        $zweiter = $this->trefferAnlegen($anna, 'Zweiter', '2026-12-02 10:00:00');

        $this->nachholen();

        self::assertSame(['Erster', 'Zweiter'], $this->titelDerAnfragen());
        self::assertSame([$erster->getId(), $zweiter->getId()], $this->bewerteteSichtungen());
        self::assertNotContains($dritter->getId(), $this->bewerteteSichtungen());
    }

    public function testDieNaechsteStundeMachtWeiterWoDasLimitAufgehoertHat(): void
    {
        $this->llmEinsetzen(tageslimit: 1);
        $anna = $this->jobsuchenderMitProfil('anna@example.org');
        $erster = $this->trefferAnlegen($anna, 'Erster', '2026-12-01 10:00:00');
        $zweiter = $this->trefferAnlegen($anna, 'Zweiter', '2026-12-02 10:00:00');
        $this->nachholen();

        // Am nächsten Tag ist das Limit wieder frei.
        self::ensureKernelShutdown();
        $this->llmEinsetzen(tageslimit: 1, jetzt: '2026-12-11 08:00:00');
        $this->nachholen();

        self::assertSame(['Erster', 'Zweiter'], $this->titelDerAnfragen());
        self::assertSame([$erster->getId(), $zweiter->getId()], $this->bewerteteSichtungen());
    }

    /**
     * Bei leerem Guthaben höchstens eine Ablehnung je Stunde, auch bei vielen wartenden Treffern; die Ablehnung zählt
     * nicht fürs Tageslimit, eine Stunde später geht es weiter (#285).
     */
    public function testBeiLeeremGuthabenHoechstensEineAblehnungJeStundeUndSieZaehltNichtFuersLimit(): void
    {
        $this->anbieter->fehler = new LlmFehler(LlmFehlergrund::GuthabenAufgebraucht, 'HTTP 400 – Your credit balance is too low');
        $this->llmEinsetzen(tageslimit: 1);
        $anna = $this->jobsuchenderMitProfil('anna@example.org');
        $erster = $this->trefferAnlegen($anna, 'Erster', '2026-12-01 10:00:00');
        $this->trefferAnlegen($anna, 'Zweiter', '2026-12-02 10:00:00');
        $this->trefferAnlegen($anna, 'Dritter', '2026-12-03 10:00:00');

        $this->nachholen();
        self::assertSame(['Erster'], $this->titelDerAnfragen(), 'eine Ablehnung, danach pausiert der Key');
        // Noch in der Stunde: kein weiterer Call
        $this->llmEinsetzenMitSelbemLlm('2026-12-10 14:59:00');
        $this->nachholen();
        self::assertSame(['Erster'], $this->titelDerAnfragen());

        $this->anbieter->fehler = null;
        $this->llmEinsetzenMitSelbemLlm('2026-12-10 15:00:00');
        $this->nachholen();

        self::assertSame(['Erster', 'Erster'], $this->titelDerAnfragen(), 'die Ablehnung zählt nicht fürs Tageslimit 1');
        self::assertSame([$erster->getId()], $this->bewerteteSichtungen());
    }

    /**
     * Über die KI-Freigabe: Ein wegen Guthaben abgelehnter Call über den Key des Admins zählt auch in der Auswahl
     * beim Nachholen nicht fürs Tageslimit der Freigabe (#285).
     */
    public function testUeberDieKiFreigabeZaehltEineAblehnungWegenGuthabenNichtFuersLimitDerFreigabe(): void
    {
        $this->anbieter->fehler = new LlmFehler(LlmFehlergrund::GuthabenAufgebraucht, 'HTTP 400 – Your credit balance is too low');
        $this->llmEinsetzen(tageslimit: 300);
        $admin = $this->jobsuchendenAnlegen('admin@example.org', istAdmin: true);
        $this->apiKeyHinterlegen($admin, self::KEY_FRITZ);
        $anna = $this->jobsuchenderMitProfil('anna@example.org', apiKey: null);
        $this->kiFreigabeAnlegen($anna, $admin, tageslimit: 1);
        $erster = $this->trefferAnlegen($anna, 'Erster', '2026-12-01 10:00:00');

        $this->nachholen();
        self::assertSame(['Erster'], $this->titelDerAnfragen(), 'eine Ablehnung über den Key des Admins');
        self::assertSame([self::KEY_FRITZ], $this->anbieter->apiKeys);
        self::assertSame([], $this->bewerteteSichtungen());

        $this->anbieter->fehler = null;
        $this->llmEinsetzenMitSelbemLlm('2026-12-10 15:00:00');
        $this->nachholen();

        self::assertSame(['Erster', 'Erster'], $this->titelDerAnfragen(), 'die Ablehnung zählt nicht fürs Tageslimit 1 der Freigabe');
        self::assertSame([$erster->getId()], $this->bewerteteSichtungen());
    }

    public function testNurTrefferMitGueltigemKeyNachDemHinterlegenUndDieUebrigenHaltenNichtAuf(): void
    {
        $this->anbieter->beiAnfrage = static function (LlmAnfrage $anfrage): void {
            if ('fritz@example.org' === $anfrage->jobsuchender->getEmail()) {
                throw new LlmFehler(LlmFehlergrund::GuthabenAufgebraucht, 'HTTP 400 – Your credit balance is too low');
            }
        };
        $this->llmEinsetzen();
        // Anna: gültiger Key seit 02.12.; ältere Treffer bewertet sie von Hand (K7)
        $anna = $this->jobsuchenderMitProfil('anna@example.org', self::KEY_ANNA, '2026-12-02 00:00:00');
        $this->trefferAnlegen($anna, 'Anna vor dem Key', '2026-12-01 10:00:00');
        $this->trefferAnlegen($anna, 'Anna am Tag des Keys, aber davor', '2026-12-01 23:59:59');
        $annaNachher = $this->trefferAnlegen($anna, 'Anna nach dem Key', '2026-12-02 10:00:00');
        $annaSpaeter = $this->trefferAnlegen($anna, 'Anna später', '2026-12-06 10:00:00');
        // Bert: kein Key
        $bert = $this->jobsuchenderMitProfil('bert@example.org', null);
        $this->trefferAnlegen($bert, 'Bert ohne Key', '2026-12-03 10:00:00');
        // Carl: Key von Anthropic abgewiesen
        $carl = $this->jobsuchenderMitProfil('carl@example.org');
        $carl->apiKeyUngueltigMarkieren(new \DateTimeImmutable('2026-12-02 10:00:00'));
        $this->em()->flush();
        $this->trefferAnlegen($carl, 'Carl mit ungültigem Key', '2026-12-03 11:00:00');
        // Dora: Key lässt sich nicht entschlüsseln (anderer Server-Schlüssel)
        $dora = $this->jobsuchenderMitProfil('dora@example.org', null);
        $dora->apiKeyHinterlegen((new ApiKeyVerschluesselung(base64_encode(str_repeat('x', 32))))->verschluesseln(self::TEST_API_KEY), new \DateTimeImmutable('2026-01-01'));
        $this->em()->flush();
        $this->trefferAnlegen($dora, 'Dora neu eingeben', '2026-12-03 12:00:00');
        // Emil: eigenes Tageslimit 0
        $emil = $this->jobsuchenderMitProfil('emil@example.org');
        $emil->setTageslimit(0);
        $this->em()->flush();
        $this->trefferAnlegen($emil, 'Emil am Limit', '2026-12-03 13:00:00');
        // Fritz: Guthaben aufgebraucht
        $fritz = $this->jobsuchenderMitProfil('fritz@example.org', self::KEY_FRITZ);
        $this->trefferAnlegen($fritz, 'Fritz 1', '2026-12-04 10:00:00');
        $this->trefferAnlegen($fritz, 'Fritz 2', '2026-12-05 10:00:00');

        $this->nachholen();

        self::assertSame(['Anna nach dem Key', 'Fritz 1', 'Anna später'], $this->titelDerAnfragen());
        self::assertSame([self::KEY_ANNA, self::KEY_FRITZ, self::KEY_ANNA], $this->anbieter->apiKeys, 'jeder Call mit dem Key seines Jobsuchenden');
        self::assertSame([$annaNachher->getId(), $annaSpaeter->getId()], $this->bewerteteSichtungen());
        self::assertSame(0, $this->anzahlNachrichten('failed'));
    }

    public function testDasTageslimitDesEinenHaeltDenAnderenNichtAuf(): void
    {
        $this->llmEinsetzen(tageslimit: 300);
        $anna = $this->jobsuchenderMitProfil('anna@example.org', self::KEY_ANNA);
        $anna->setTageslimit(1);
        $this->em()->flush();
        $fritz = $this->jobsuchenderMitProfil('fritz@example.org', self::KEY_FRITZ);
        $this->trefferAnlegen($anna, 'Anna 1', '2026-12-01 10:00:00');
        $this->trefferAnlegen($anna, 'Anna 2', '2026-12-02 10:00:00');
        $this->trefferAnlegen($fritz, 'Fritz 1', '2026-12-03 10:00:00');
        $this->trefferAnlegen($anna, 'Anna 3', '2026-12-04 10:00:00');
        $this->trefferAnlegen($fritz, 'Fritz 2', '2026-12-05 10:00:00');

        $this->nachholen();

        self::assertSame(['Anna 1', 'Fritz 1', 'Fritz 2'], $this->titelDerAnfragen());
        self::assertSame([self::KEY_ANNA, self::KEY_FRITZ, self::KEY_FRITZ], $this->anbieter->apiKeys);
    }

    public function testWeistAnthropicDenKeyAbWerdenDieUebrigenTrefferDiesesJobsuchendenUebersprungen(): void
    {
        $this->anbieter->beiAnfrage = static function (LlmAnfrage $anfrage): void {
            if ('anna@example.org' === $anfrage->jobsuchender->getEmail()) {
                throw new LlmFehler(LlmFehlergrund::Zugang, 'HTTP 401 authentication_error');
            }
        };
        $this->llmEinsetzen();
        $anna = $this->jobsuchenderMitProfil('anna@example.org', self::KEY_ANNA);
        $fritz = $this->jobsuchenderMitProfil('fritz@example.org', self::KEY_FRITZ);
        $this->trefferAnlegen($anna, 'Anna 1', '2026-12-01 10:00:00');
        $this->trefferAnlegen($anna, 'Anna 2', '2026-12-02 10:00:00');
        $fritz1 = $this->trefferAnlegen($fritz, 'Fritz 1', '2026-12-03 10:00:00');

        $this->nachholen();
        $this->nachholen();

        self::assertSame(['Anna 1', 'Fritz 1'], $this->titelDerAnfragen(), 'nach dem 401 kein weiterer Call für Anna');
        self::assertSame([$fritz1->getId()], $this->bewerteteSichtungen());
        $anna = $this->em()->find(Jobsuchender::class, $anna->getId());
        self::assertNotNull($anna?->getApiKeyUngueltigSeit());
    }

    public function testUngueltigeAntwortenHaltenDieUebrigenNichtAuf(): void
    {
        $this->anbieter->daten = self::antwort(['score' => 140]);
        $this->llmEinsetzen();
        $anna = $this->jobsuchenderMitProfil('anna@example.org');
        $this->trefferAnlegen($anna, 'Erster', '2026-12-01 10:00:00');
        $this->trefferAnlegen($anna, 'Zweiter', '2026-12-02 10:00:00');

        $this->nachholen();

        self::assertSame(['Erster', 'Zweiter'], $this->titelDerAnfragen());
        self::assertSame([], $this->bewerteteSichtungen());
    }

    public function testJedeMessageBewertetHoechstensEinenTrefferUndSchicktDenNaechstenSchrittHinterher(): void
    {
        $this->llmEinsetzen();
        $anna = $this->jobsuchenderMitProfil('anna@example.org');
        $erster = $this->trefferAnlegen($anna, 'Erster', '2026-12-01 10:00:00');
        $this->trefferAnlegen($anna, 'Zweiter', '2026-12-02 10:00:00');

        $this->handler()(new BewertungenNachholen());

        self::assertSame(['Erster'], $this->titelDerAnfragen(), 'der Worker ist nach jedem Call wieder frei für andere Messages');
        $schritte = $this->wartendeSchritte();
        self::assertCount(1, $schritte);
        self::assertSame($erster->getId(), $schritte[0]->nachSichtungId);
        self::assertEquals(new \DateTimeImmutable('2026-12-01 10:00:00'), $schritte[0]->nachTrefferSeit);
    }

    public function testTrefferMitGleichemTrefferSeitWerdenNachIdDurchgegangen(): void
    {
        $this->llmEinsetzen();
        $anna = $this->jobsuchenderMitProfil('anna@example.org');
        $a = $this->trefferAnlegen($anna, 'A', '2026-12-01 10:00:00');
        $b = $this->trefferAnlegen($anna, 'B', '2026-12-01 10:00:00');
        $c = $this->trefferAnlegen($anna, 'C', '2026-12-01 10:00:00');

        $this->nachholen();

        self::assertSame(['A', 'B', 'C'], $this->titelDerAnfragen());
        self::assertSame([$a->getId(), $b->getId(), $c->getId()], $this->bewerteteSichtungen());
    }

    /**
     * @return iterable<string, array{LlmFehlergrund}>
     */
    public static function fehlerOhneWiederholung(): iterable
    {
        yield 'Anfrage (z. B. zu lange Eingabe)' => [LlmFehlergrund::Anfrage];
        yield 'Ablehnung' => [LlmFehlergrund::Ablehnung];
        yield 'abgeschnitten' => [LlmFehlergrund::Abgeschnitten];
        yield 'kein JSON-Objekt' => [LlmFehlergrund::UngueltigeAntwort];
    }

    #[DataProvider('fehlerOhneWiederholung')]
    public function testEinAeltesterTrefferMitFehlerBlockiertDieJuengerenNicht(LlmFehlergrund $grund): void
    {
        $this->anbieter->beiAnfrage = static function (LlmAnfrage $anfrage) use ($grund): void {
            if (str_contains($anfrage->eingabe, '<titel>Ältester</titel>')) {
                throw new LlmFehler($grund, 'nur dieser Treffer');
            }
        };
        $this->llmEinsetzen();
        $anna = $this->jobsuchenderMitProfil('anna@example.org');
        $this->trefferAnlegen($anna, 'Ältester', '2026-12-01 10:00:00');
        $zweiter = $this->trefferAnlegen($anna, 'Zweiter', '2026-12-02 10:00:00');
        $this->nachholen();

        // Die nächste Stunde versucht den ältesten wieder und bewertet einen neuen Treffer dahinter trotzdem.
        $dritter = $this->trefferAnlegen($anna, 'Dritter', '2026-12-03 10:00:00');
        $this->nachholen();

        self::assertSame(['Ältester', 'Zweiter', 'Ältester', 'Dritter'], $this->titelDerAnfragen());
        self::assertSame([$zweiter->getId(), $dritter->getId()], $this->bewerteteSichtungen());
    }

    public function testVoruebergehenderFehlerWirdVomMessengerWiederholtOhneDieUebrigenTrefferAnzufragen(): void
    {
        $this->anbieter->fehler = new LlmFehler(LlmFehlergrund::Serverfehler, 'HTTP 529 overloaded_error');
        $this->llmEinsetzen();
        $anna = $this->jobsuchenderMitProfil('anna@example.org');
        $this->trefferAnlegen($anna, 'Erster', '2026-12-01 10:00:00');
        $this->trefferAnlegen($anna, 'Zweiter', '2026-12-02 10:00:00');

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new BewertungenNachholen());
        // Erster Versuch und 3 Wiederholungen (config/packages/messenger.yaml), danach Failure-Transport.
        $this->worker(4);

        self::assertSame(['Erster', 'Erster', 'Erster', 'Erster'], $this->titelDerAnfragen());
        self::assertSame([], $this->bewerteteSichtungen());
        self::assertSame(0, $this->anzahlNachrichten('async'));
        self::assertSame(1, $this->anzahlNachrichten('failed'));
    }

    public function testNachDemVoruebergehendenFehlerGehtDieWiederholungBeimSelbenTrefferWeiter(): void
    {
        $versuche = 0;
        $this->anbieter->beiAnfrage = static function () use (&$versuche): void {
            if (1 === ++$versuche) {
                throw new LlmFehler(LlmFehlergrund::Netz, 'Zeit abgelaufen');
            }
        };
        $this->llmEinsetzen();
        $anna = $this->jobsuchenderMitProfil('anna@example.org');
        $erster = $this->trefferAnlegen($anna, 'Erster', '2026-12-01 10:00:00');
        $zweiter = $this->trefferAnlegen($anna, 'Zweiter', '2026-12-02 10:00:00');

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new BewertungenNachholen());
        // Fehlschlag, Wiederholung bewertet den ersten, Schritt für den zweiten, Schritt ohne weiteren Treffer.
        $this->worker(4);

        self::assertSame(['Erster', 'Erster', 'Zweiter'], $this->titelDerAnfragen());
        self::assertSame([$erster->getId(), $zweiter->getId()], $this->bewerteteSichtungen());
        self::assertSame(0, $this->anzahlNachrichten('failed'));
    }

    public function testErreichtesLimitLandetUeberDenWorkerNichtImFailureTransport(): void
    {
        $this->llmEinsetzen(tageslimit: 0);
        $this->trefferAnlegen($this->jobsuchenderMitProfil('anna@example.org'), 'Treffer', '2026-12-01 10:00:00');

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new BewertungenNachholen());
        $this->worker(1);

        self::assertSame([], $this->anbieter->anfragen);
        self::assertSame([], $this->bewerteteSichtungen());
        self::assertSame(0, $this->anzahlNachrichten('async'));
        self::assertSame(0, $this->anzahlNachrichten('failed'));
    }

    /**
     * Ersetzt das LLM im Container durch eines mit der Attrappe; muss vor dem ersten Zugriff auf den Handler laufen.
     */
    private function llmEinsetzen(int $tageslimit = 300, string $jetzt = self::JETZT): void
    {
        self::mockTime(new \DateTimeImmutable($jetzt, new \DateTimeZone('Europe/Berlin')));
        self::getContainer()->set(Llm::class, $this->llmBauen($this->anbieter, $tageslimit));
    }

    /**
     * Stellt nur die Uhr weiter; das LLM samt Pause im Cache bleibt (wie im selben Worker-Prozess).
     */
    private function llmEinsetzenMitSelbemLlm(string $jetzt): void
    {
        self::mockTime(new \DateTimeImmutable($jetzt, new \DateTimeZone('Europe/Berlin')));
    }

    private function handler(): BewertungenNachholenMessageHandler
    {
        return self::getContainer()->get(BewertungenNachholenMessageHandler::class);
    }

    /**
     * Ein ganzer Lauf des Nachholens: die Message des Schedulers und danach jeder Schritt, den sie hinterherschickt.
     */
    private function nachholen(): void
    {
        $this->handler()(new BewertungenNachholen());
        for ($runde = 0; $runde < 50; ++$runde) {
            $schritte = $this->wartendeSchritte();
            if ([] === $schritte) {
                return;
            }
            foreach ($schritte as $schritt) {
                $this->handler()($schritt);
            }
        }
        self::fail('Das Nachholen endet nicht.');
    }

    /**
     * Nimmt alle Schritte des Nachholens aus dem Transport async, die dort warten.
     *
     * Fragt nur, solange etwas wartet: Hat der PostgreSQL-Transport einmal nichts geliefert, wartet er danach auf
     * eine Benachrichtigung der Datenbank und liefert bis zu einer Minute lang nichts mehr.
     *
     * @return list<BewertungenNachholen>
     */
    private function wartendeSchritte(): array
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(TransportInterface::class, $transport);
        self::assertInstanceOf(MessageCountAwareInterface::class, $transport);

        $schritte = [];
        while ($transport->getMessageCount() > 0) {
            $umschlaege = [...$transport->get()];
            self::assertNotSame([], $umschlaege);
            foreach ($umschlaege as $umschlag) {
                $nachricht = $umschlag->getMessage();
                self::assertInstanceOf(BewertungenNachholen::class, $nachricht);
                $schritte[] = $nachricht;
                $transport->ack($umschlag);
            }
        }

        return $schritte;
    }

    /**
     * Lässt den Worker so viele Messages aus async verarbeiten, Fehlschläge und Wiederholungen mitgezählt.
     */
    private function worker(int $anzahl): void
    {
        $kernel = self::$kernel;
        self::assertNotNull($kernel);
        (new CommandTester((new Application($kernel))->find('messenger:consume')))
            ->execute(['receivers' => ['async'], '--limit' => $anzahl, '--time-limit' => 5, '--sleep' => 0.05]);
    }

    private function anzahlNachrichten(string $transportName): int
    {
        $transport = self::getContainer()->get('messenger.transport.'.$transportName);
        self::assertInstanceOf(MessageCountAwareInterface::class, $transport);

        return $transport->getMessageCount();
    }

    /**
     * @return list<string> Titel der Stellen in den Anfragen ans LLM, in Reihenfolge
     */
    private function titelDerAnfragen(): array
    {
        return array_map(static function (LlmAnfrage $anfrage): string {
            self::assertSame(1, preg_match('#<titel>(.*)</titel>#', $anfrage->eingabe, $treffer));

            return $treffer[1] ?? '';
        }, $this->anbieter->anfragen);
    }

    /**
     * @return list<int|null> IDs der Sichtungen aller Bewertungen, in der Reihenfolge ihres Entstehens
     */
    private function bewerteteSichtungen(): array
    {
        $this->em()->clear();

        return array_map(
            static fn (Bewertung $bewertung): ?int => $bewertung->getSichtung()->getId(),
            self::getContainer()->get(BewertungRepository::class)->findBy([], ['id' => 'ASC']),
        );
    }

    /**
     * @param string|null $apiKey null = ohne Key
     * @param string      $keyAm  „hinterlegt am“
     */
    private function jobsuchenderMitProfil(string $email, ?string $apiKey = self::TEST_API_KEY, string $keyAm = self::TEST_API_KEY_HINTERLEGT_AM): Jobsuchender
    {
        $jobsuchender = $this->jobsuchendenAnlegen($email);
        $this->em()->persist(new Kandidatenprofil($jobsuchender, 'PHP und Symfony seit 2019', 'Hybrid', new \DateTimeImmutable()));
        $this->em()->flush();
        if (null !== $apiKey) {
            $this->apiKeyHinterlegen($jobsuchender, $apiKey, $keyAm);
        }

        return $jobsuchender;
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
        $am = new \DateTimeImmutable('2026-11-20 10:00:00');
        $stelle = new Stelle('Muster GmbH', 'Kein Treffer', $am);
        $sichtung = new Sichtung($jobsuchender, $stelle, $am);
        $sichtung->ergebnisUebernehmen(new Sichtungsergebnis([], []), $am);
        $this->em()->persist($stelle);
        $this->em()->persist($sichtung);
        $this->em()->flush();
    }

    private function bewertungAnlegen(Sichtung $sichtung): void
    {
        $this->em()->persist(new Bewertung($sichtung, Bewertungsantwort::pruefen(self::antwort()), 'claude-haiku-5-5', 1, new \DateTimeImmutable('2026-11-21 10:00:00')));
        $this->em()->flush();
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
            'contra' => [],
            'datengrundlage' => 'gut',
            'aus_text' => [],
        ], $ersetzen);
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
