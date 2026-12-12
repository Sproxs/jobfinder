<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Bewerbungsstand;
use App\Entity\Jobsuchender;
use App\Entity\Kandidatenprofil;
use App\Entity\LlmVerbrauch;
use App\Entity\LlmZweck;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Message\TrefferNeuBewerten;
use App\MessageHandler\TrefferNeuBewertenMessageHandler;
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
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Knopf „ältere Treffer bewerten“ mit Rückfrage (ADR 0006, K7 und Q4; Konzept § 4.6): getrennt von „alle offenen neu
 * bewerten“, nur mit gültigem API-Key. Das LLM ist eine Attrappe; bewertet wird im Worker, hier über den Handler.
 */
final class AeltereTrefferControllerTest extends WebTestCase
{
    use AsyncNachrichten;
    use ClockSensitiveTrait;
    use JobsuchendeAnlegen;
    use LlmBauen;
    use TestzustandZuruecksetzen;

    private const string JETZT = '2026-12-10 14:00:00';
    private const string KEY_AM = '2026-12-05 10:00:00';
    private const string VORHER = '2026-12-01 10:00:00';
    private const string NACHHER = '2026-12-06 10:00:00';

    private KernelBrowser $client;
    private LlmAnbieterAttrappe $anbieter;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        self::mockTime(self::berlin(self::JETZT));
        $this->anbieter = new LlmAnbieterAttrappe(daten: [
            'score' => 71,
            'begruendung' => 'Passt.',
            'pro' => ['Symfony'],
            'contra' => [],
            'datengrundlage' => 'gut',
            'aus_text' => [],
        ]);
        self::getContainer()->set(Llm::class, $this->llmBauen($this->anbieter, 300));
    }

    public function testOhneAnmeldungGehtEsZurAnmeldung(): void
    {
        $this->client->request('GET', '/treffer/aeltere-bewerten');

        self::assertResponseRedirects('/anmelden');
    }

    public function testDieTrefferlisteFuehrtZurRueckfrage(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->trefferAnlegen($anna, 'Älter', self::VORHER);

        $crawler = $this->client->request('GET', '/');
        $this->client->click($crawler->filter('a#aeltere-treffer-bewerten')->link());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Ältere Treffer bewerten?');
    }

    public function testRueckfrageNenntAnzahlUndRestlichesTageslimitUndBewertetErstNachDerBestaetigung(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $anna->setTageslimit(3);
        $this->em()->flush();
        $aeltere = [
            $this->trefferAnlegen($anna, 'Älter 1', self::VORHER),
            $this->trefferAnlegen($anna, 'Älter 2', self::VORHER),
            $this->trefferAnlegen($anna, 'Älter 3', self::VORHER),
            $this->trefferAnlegen($anna, 'Älter, interessant', self::VORHER, Bewerbungsstand::Interessant),
        ];
        $this->trefferAnlegen($anna, 'Älter, beworben', self::VORHER, Bewerbungsstand::Beworben);
        $this->trefferAnlegen($anna, 'Nach dem Key', self::NACHHER);
        $this->verbrauchAnlegen($anna, 1);

        $crawler = $this->client->request('GET', '/treffer/aeltere-bewerten');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('4 ältere Treffer (Neu, Interessant) ohne Bewertung werden bewertet', self::text($crawler->filter('.rueckfrage-anzahl')));
        self::assertSame('Restliches Tageslimit heute: 2 von 3 LLM-Calls.', self::text($crawler->filter('.rueckfrage-tageslimit')));
        self::assertSame('2 Treffer gehen über das restliche Tageslimit und werden am nächsten Tag nachgeholt.', self::text($crawler->filter('.rueckfrage-naechster-tag')));
        $button = $crawler->filter('#aeltere-bewerten-bestaetigen button');
        self::assertSame('Ja, 4 bewerten', trim($button->text()));
        self::assertSame([], $this->asyncNachrichten(TrefferNeuBewerten::class), 'die Rückfrage allein startet nichts');

        $this->client->submit($button->form());

        self::assertResponseRedirects('/', 303);
        $ids = array_map(static fn (TrefferNeuBewerten $n): int => $n->sichtungId, $this->asyncNachrichten(TrefferNeuBewerten::class));
        sort($ids);
        self::assertSame(array_map(static fn (Sichtung $s): int => (int) $s->getId(), $aeltere), $ids);
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('4 ältere Treffer werden bewertet.', $crawler->filter('.hinweis.erfolg')->text());
    }

    public function testWasUeberDasLimitGehtWirdAmNaechstenTagNachgeholt(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $anna->setTageslimit(2);
        $this->em()->flush();
        foreach (['Älter 1', 'Älter 2', 'Älter 3'] as $titel) {
            $this->trefferAnlegen($anna, $titel, self::VORHER);
        }

        $crawler = $this->client->request('GET', '/treffer/aeltere-bewerten');
        $this->client->submit($crawler->filter('#aeltere-bewerten-bestaetigen')->form());
        $handler = self::getContainer()->get(TrefferNeuBewertenMessageHandler::class);
        foreach ($this->asyncNachrichten(TrefferNeuBewerten::class) as $nachricht) {
            $handler($nachricht);
        }

        self::assertCount(2, $this->anbieter->anfragen, 'heute nur bis zum Limit');
        /** @var int|string $wartet */
        $wartet = $this->em()->getConnection()->fetchOne(
            "SELECT COUNT(*) FROM messenger_messages WHERE queue_name = 'default' AND available_at > created_at + INTERVAL '1 hour'",
        );
        self::assertSame(1, (int) $wartet, 'einer wartet auf den nächsten Tag');
        $crawler = $this->client->request('GET', '/');
        self::assertStringContainsString('1 älterer Treffer ist noch nicht bewertet', $crawler->filter('#aeltere-treffer')->text());
    }

    public function testRueckfrageMitEinemTreffer(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->trefferAnlegen($anna, 'Älter', self::VORHER);

        $crawler = $this->client->request('GET', '/treffer/aeltere-bewerten');

        self::assertStringContainsString('1 älterer Treffer (Neu, Interessant) ohne Bewertung wird bewertet', self::text($crawler->filter('.rueckfrage-anzahl')));
        self::assertSame('Restliches Tageslimit heute: 300 von 300 LLM-Calls.', self::text($crawler->filter('.rueckfrage-tageslimit')));
        self::assertCount(0, $crawler->filter('.rueckfrage-naechster-tag'));
        $this->client->submit($crawler->filter('#aeltere-bewerten-bestaetigen')->form());
        self::assertStringContainsString('1 älterer Treffer wird bewertet.', $this->client->followRedirect()->filter('.hinweis.erfolg')->text());
    }

    public function testOhneAeltereTrefferIstDerButtonAus(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->trefferAnlegen($anna, 'Nach dem Key', self::NACHHER);

        $crawler = $this->client->request('GET', '/treffer/aeltere-bewerten');

        self::assertStringContainsString('keine älteren Treffer', $crawler->filter('.rueckfrage-anzahl')->text());
        self::assertNotNull($crawler->filter('#aeltere-bewerten-bestaetigen button')->attr('disabled'));
    }

    public function testUngueltigesCsrfTokenErgibt403(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->trefferAnlegen($anna, 'Älter', self::VORHER);
        $andererToken = $this->token($this->client->request('GET', '/treffer/neu-bewerten'), '#alle-neu-bewerten-bestaetigen');

        $this->client->request('POST', '/treffer/aeltere-bewerten', ['_token' => 'falsch']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/treffer/aeltere-bewerten');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/treffer/aeltere-bewerten', ['_token' => $andererToken]);
        self::assertResponseStatusCodeSame(403, 'das Token von „alle offenen neu bewerten“ gilt nicht');

        self::assertSame([], $this->asyncNachrichten(TrefferNeuBewerten::class));
    }

    public function testOhneGueltigenKeyWirdEinPostAbgelehntUndSchicktNichts(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->trefferAnlegen($anna, 'Älter', self::VORHER);
        $token = $this->token($this->client->request('GET', '/treffer/aeltere-bewerten'), '#aeltere-bewerten-bestaetigen');

        foreach ([ApiKeyZustand::Ungueltig, ApiKeyZustand::NeuEingeben, ApiKeyZustand::Fehlt] as $zustand) {
            match ($zustand) {
                ApiKeyZustand::Ungueltig => $this->apiKeyAlsUngueltigMarkieren($anna, self::berlin('2026-12-09 10:00:00')),
                ApiKeyZustand::NeuEingeben => $this->apiKeyNichtEntschluesselbar($anna, self::KEY_AM),
                default => $this->apiKeyEntfernen($anna),
            };

            self::assertCount(0, $this->client->request('GET', '/')->filter('#aeltere-treffer-bewerten'), $zustand->value.': kein Knopf');
            $crawler = $this->client->request('GET', '/treffer/aeltere-bewerten');
            self::assertNotNull($crawler->filter('#aeltere-bewerten-bestaetigen button')->attr('disabled'), $zustand->value);
            self::assertStringContainsString($zustand->hinweis(), $crawler->filter('#aeltere-bewerten-gesperrt')->text());
            self::assertSame('/einstellungen', $crawler->filter('#aeltere-bewerten-gesperrt a')->attr('href'));

            $this->client->request('POST', '/treffer/aeltere-bewerten', ['_token' => $token]);
            self::assertResponseRedirects('/treffer/aeltere-bewerten', 303);
            self::assertStringContainsString($zustand->hinweis(), $this->client->followRedirect()->filter('.hinweis.fehler')->text());
        }

        self::assertSame([], $this->asyncNachrichten(TrefferNeuBewerten::class));
        self::assertSame([], $this->anbieter->anfragen);
    }

    public function testOhneKandidatenprofilIstDerButtonAusMitHinweis(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->apiKeyHinterlegen($anna, am: self::KEY_AM);
        $this->client->loginUser($anna);
        $this->trefferAnlegen($anna, 'Älter', self::VORHER);

        $crawler = $this->client->request('GET', '/treffer/aeltere-bewerten');
        self::assertNotNull($crawler->filter('#aeltere-bewerten-bestaetigen button')->attr('disabled'));
        self::assertStringContainsString(NeuBewerten::OHNE_KANDIDATENPROFIL, $crawler->filter('#aeltere-bewerten-gesperrt')->text());
        self::assertSame('/kandidatenprofil', $crawler->filter('#aeltere-bewerten-gesperrt a')->attr('href'));

        $this->client->request('POST', '/treffer/aeltere-bewerten', ['_token' => $this->token($crawler, '#aeltere-bewerten-bestaetigen')]);
        self::assertResponseRedirects('/treffer/aeltere-bewerten', 303);
        self::assertSame([], $this->asyncNachrichten(TrefferNeuBewerten::class));
    }

    public function testFremdeTrefferZaehlenNicht(): void
    {
        $bernd = $this->mitProfil($this->jobsuchendenAnlegen('bernd@example.org'));
        $this->trefferAnlegen($bernd, 'Bernds älterer Treffer', self::VORHER);
        $anna = $this->anmelden('anna@example.org');
        $this->trefferAnlegen($anna, 'Annas älterer Treffer', self::VORHER);

        $crawler = $this->client->request('GET', '/treffer/aeltere-bewerten');
        self::assertStringContainsString('1 älterer Treffer', self::text($crawler->filter('.rueckfrage-anzahl')));
        $this->client->submit($crawler->filter('#aeltere-bewerten-bestaetigen')->form());

        self::assertCount(1, $this->asyncNachrichten(TrefferNeuBewerten::class));
    }

    private function anmelden(string $email): Jobsuchender
    {
        $jobsuchender = $this->mitProfil($this->jobsuchendenAnlegen($email));
        $this->client->loginUser($jobsuchender);

        return $jobsuchender;
    }

    private function mitProfil(Jobsuchender $jobsuchender): Jobsuchender
    {
        $this->em()->persist(new Kandidatenprofil($jobsuchender, 'PHP und Symfony seit 2019', 'Hybrid', self::berlin('2026-11-01 09:00:00')));
        $this->em()->flush();
        $this->apiKeyHinterlegen($jobsuchender, am: self::KEY_AM);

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

    private function verbrauchAnlegen(Jobsuchender $jobsuchender, int $anzahl): void
    {
        for ($i = 0; $i < $anzahl; ++$i) {
            $this->em()->persist(new LlmVerbrauch($jobsuchender, LlmZweck::Bewerten, 'claude-haiku-5-5', 1, 1, self::berlin('2026-12-10 09:00:00')));
        }
        $this->em()->flush();
    }

    private function token(Crawler $crawler, string $formular): string
    {
        return (string) $crawler->filter($formular.' input[name="_token"]')->attr('value');
    }

    private static function text(Crawler $element): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $element->text()));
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
