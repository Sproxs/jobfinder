<?php

declare(strict_types=1);

namespace App\Tests\Controller;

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
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;

/**
 * „Neu bewerten“ in der Detailansicht und „alle offenen neu bewerten“ mit Rückfrage (Konzept § 4.6, § 4.7).
 * Das LLM ist eine Attrappe; bewertet wird im Worker, hier über den Handler.
 */
final class NeuBewertenControllerTest extends WebTestCase
{
    use AsyncNachrichten;
    use ClockSensitiveTrait;
    use JobsuchendeAnlegen;
    use LlmBauen;
    use TestzustandZuruecksetzen;

    private const string JETZT = '2026-12-10 14:00:00';

    private KernelBrowser $client;
    private LlmAnbieterAttrappe $anbieter;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        self::mockTime(self::berlin(self::JETZT));
        $this->anbieter = new LlmAnbieterAttrappe(daten: [
            'score' => 55,
            'begruendung' => 'Nach dem neuen Lebenslauf weniger passend.',
            'pro' => ['Symfony'],
            'contra' => ['Vor Ort'],
            'datengrundlage' => 'mittel',
            'aus_text' => [],
        ]);
    }

    public function testOhneAnmeldungGehtEsZurAnmeldung(): void
    {
        $this->client->request('GET', '/treffer/neu-bewerten');

        self::assertResponseRedirects('/anmelden');
    }

    public function testNeuBewertenErzeugtEineZusaetzlicheBewertungUndDieAlteBleibt(): void
    {
        $this->llmEinsetzen();
        $anna = $this->anmelden('anna@example.org');
        $sichtung = $this->trefferAnlegen($anna, 'PHP-Entwickler');
        $this->bewertungAnlegen($sichtung, 78, '2026-12-02 10:00:00');

        $crawler = $this->client->request('GET', '/treffer/'.$sichtung->getId());
        $button = $crawler->filter('form.detail-neu-bewerten button');
        self::assertSame('Neu bewerten', trim($button->text()));
        self::assertNull($button->attr('disabled'));
        $this->client->submit($button->form());

        self::assertResponseRedirects('/treffer/'.$sichtung->getId(), 303);
        $nachrichten = $this->asyncNachrichten(TrefferNeuBewerten::class);
        self::assertCount(1, $nachrichten, 'eine Message an den Worker');
        self::assertSame($sichtung->getId(), $nachrichten[0]->sichtungId);
        self::assertSame([], $this->anbieter->anfragen, 'bewertet wird erst im Worker');
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('Neue Bewertung angefordert', $crawler->filter('.hinweis.erfolg')->text());

        // Der Worker bewertet
        self::getContainer()->get(TrefferNeuBewertenMessageHandler::class)($nachrichten[0]);

        $crawler = $this->client->request('GET', '/treffer/'.$sichtung->getId());
        self::assertSame('Score 55', trim($crawler->filter('#bewertung > .bewertung .bewertung-score')->text()));
        self::assertSame(['Score 78'], $crawler->filter('details.fruehere-bewertungen .bewertung-score')->each(static fn (Crawler $s): string => trim($s->text())));
        self::assertSame([78, 55], $this->scores($sichtung), 'die alte bleibt');
    }

    public function testNeuBewertenAmTageslimitNenntDenNaechstenTag(): void
    {
        $this->llmEinsetzen(tageslimit: 1);
        $anna = $this->anmelden('anna@example.org');
        $sichtung = $this->trefferAnlegen($anna, 'PHP-Entwickler');
        $this->verbrauchAnlegen($anna, 1);

        $crawler = $this->client->request('GET', '/treffer/'.$sichtung->getId());
        $this->client->submit($crawler->filter('form.detail-neu-bewerten')->form());

        self::assertCount(1, $this->asyncNachrichten(TrefferNeuBewerten::class));
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('sie entsteht am nächsten Tag', $crawler->filter('.hinweis.erfolg')->text());
    }

    public function testNeuBewertenMitUngueltigemTokenErgibt403(): void
    {
        $this->llmEinsetzen();
        $anna = $this->anmelden('anna@example.org');
        $sichtung = $this->trefferAnlegen($anna, 'PHP-Entwickler');
        $notizenToken = (string) $this->client->request('GET', '/treffer/'.$sichtung->getId())->filter('form.detail-notizen input[name="_token"]')->attr('value');

        $this->client->request('POST', '/treffer/'.$sichtung->getId().'/neu-bewerten', ['_token' => 'falsch']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/treffer/'.$sichtung->getId().'/neu-bewerten');
        self::assertResponseStatusCodeSame(403);
        // das Token der Notizen gilt nicht fürs Neubewerten
        $this->client->request('POST', '/treffer/'.$sichtung->getId().'/neu-bewerten', ['_token' => $notizenToken]);
        self::assertResponseStatusCodeSame(403);

        self::assertSame([], $this->asyncNachrichten(TrefferNeuBewerten::class));
    }

    public function testNeuBewertenEinesFremdenTreffersErgibt404(): void
    {
        $this->llmEinsetzen();
        $bernd = $this->mitProfil($this->jobsuchendenAnlegen('bernd@example.org'));
        $berndsTreffer = $this->trefferAnlegen($bernd, 'Bernds Treffer');
        $anna = $this->anmelden('anna@example.org');
        $annasTreffer = $this->trefferAnlegen($anna, 'Annas Treffer');
        $token = (string) $this->client->request('GET', '/treffer/'.$annasTreffer->getId())->filter('form.detail-neu-bewerten input[name="_token"]')->attr('value');

        $this->client->request('POST', '/treffer/'.$berndsTreffer->getId().'/neu-bewerten', ['_token' => $token]);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('POST', '/treffer/999999/neu-bewerten', ['_token' => $token]);
        self::assertResponseStatusCodeSame(404);

        self::assertSame([], $this->asyncNachrichten(TrefferNeuBewerten::class));
    }

    public function testVerworfenerTrefferLaesstSichNichtNeuBewerten(): void
    {
        $this->llmEinsetzen();
        $anna = $this->anmelden('anna@example.org');
        $sichtung = $this->trefferAnlegen($anna, 'PHP-Entwickler', Bewerbungsstand::Verworfen);

        $crawler = $this->client->request('GET', '/treffer/'.$sichtung->getId());
        self::assertNotNull($crawler->filter('form.detail-neu-bewerten button')->attr('disabled'));
        self::assertStringContainsString(NeuBewerten::NICHT_BEWERTBAR, $crawler->filter('#neu-bewerten-gesperrt')->text());

        $this->client->request('POST', '/treffer/'.$sichtung->getId().'/neu-bewerten', ['_token' => $this->token($crawler, 'form.detail-neu-bewerten')]);
        self::assertSame([], $this->asyncNachrichten(TrefferNeuBewerten::class));
    }

    public function testRueckfrageNenntAnzahlUndRestlichesTageslimit(): void
    {
        $this->llmEinsetzen(tageslimit: 3);
        $anna = $this->anmelden('anna@example.org');
        $offene = [
            $this->trefferAnlegen($anna, 'Neu 1'),
            $this->trefferAnlegen($anna, 'Neu 2'),
            $this->trefferAnlegen($anna, 'Neu 3'),
            $this->trefferAnlegen($anna, 'Interessant', Bewerbungsstand::Interessant),
        ];
        $this->trefferAnlegen($anna, 'Beworben', Bewerbungsstand::Beworben);
        $this->trefferAnlegen($anna, 'Verworfen', Bewerbungsstand::Verworfen);
        $this->verbrauchAnlegen($anna, 1);

        $crawler = $this->client->request('GET', '/treffer/neu-bewerten');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('4 offene Treffer (Neu, Interessant) werden neu bewertet', self::text($crawler->filter('.rueckfrage-anzahl')));
        self::assertSame('Restliches Tageslimit heute: 2 von 3 LLM-Calls.', self::text($crawler->filter('.rueckfrage-tageslimit')));
        self::assertSame('2 Treffer gehen über das restliche Tageslimit und werden am nächsten Tag nachgeholt.', self::text($crawler->filter('.rueckfrage-naechster-tag')));
        $button = $crawler->filter('#alle-neu-bewerten-bestaetigen button');
        self::assertSame('Ja, 4 neu bewerten', trim($button->text()));
        self::assertSame([], $this->asyncNachrichten(TrefferNeuBewerten::class), 'die Rückfrage allein startet nichts');

        $this->client->submit($button->form());

        self::assertResponseRedirects('/', 303);
        $ids = array_map(static fn (TrefferNeuBewerten $n): int => $n->sichtungId, $this->asyncNachrichten(TrefferNeuBewerten::class));
        sort($ids);
        self::assertSame(array_map(static fn (Sichtung $s): int => (int) $s->getId(), $offene), $ids);
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('4 offene Treffer werden neu bewertet.', $crawler->filter('.hinweis.erfolg')->text());
    }

    public function testWasUeberDasLimitGehtWirdAmNaechstenTagNachgeholt(): void
    {
        $this->llmEinsetzen(tageslimit: 2);
        $anna = $this->anmelden('anna@example.org');
        foreach (['Neu 1', 'Neu 2', 'Neu 3'] as $titel) {
            $this->trefferAnlegen($anna, $titel);
        }

        $crawler = $this->client->request('GET', '/treffer/neu-bewerten');
        $this->client->submit($crawler->filter('#alle-neu-bewerten-bestaetigen')->form());
        $handler = self::getContainer()->get(TrefferNeuBewertenMessageHandler::class);
        foreach ($this->asyncNachrichten(TrefferNeuBewerten::class) as $nachricht) {
            $handler($nachricht);
        }

        self::assertCount(2, $this->anbieter->anfragen, 'heute nur bis zum Limit');
        self::assertSame(2, $this->anzahlBewertungen());
        self::assertSame(1, $this->wartetAufMorgen(), 'einer wartet auf den nächsten Tag');
    }

    public function testRueckfrageOhneUeberhangUndMitEinemTreffer(): void
    {
        $this->llmEinsetzen();
        $anna = $this->anmelden('anna@example.org');
        $this->trefferAnlegen($anna, 'Neu');

        $crawler = $this->client->request('GET', '/treffer/neu-bewerten');

        self::assertStringContainsString('1 offener Treffer (Neu, Interessant) wird neu bewertet', self::text($crawler->filter('.rueckfrage-anzahl')));
        self::assertSame('Restliches Tageslimit heute: 300 von 300 LLM-Calls.', self::text($crawler->filter('.rueckfrage-tageslimit')));
        self::assertCount(0, $crawler->filter('.rueckfrage-naechster-tag'));
    }

    public function testOhneOffeneTrefferIstDerButtonAus(): void
    {
        $this->llmEinsetzen();
        $anna = $this->anmelden('anna@example.org');
        $this->trefferAnlegen($anna, 'Beworben', Bewerbungsstand::Beworben);

        $crawler = $this->client->request('GET', '/treffer/neu-bewerten');

        self::assertStringContainsString('keine offenen Treffer', $crawler->filter('.rueckfrage-anzahl')->text());
        self::assertNotNull($crawler->filter('#alle-neu-bewerten-bestaetigen button')->attr('disabled'));
    }

    public function testAlleOffenenMitUngueltigemTokenErgibt403(): void
    {
        $this->llmEinsetzen();
        $anna = $this->anmelden('anna@example.org');
        $this->trefferAnlegen($anna, 'Neu');

        $this->client->request('POST', '/treffer/neu-bewerten', ['_token' => 'falsch']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/treffer/neu-bewerten');
        self::assertResponseStatusCodeSame(403);

        self::assertSame([], $this->asyncNachrichten(TrefferNeuBewerten::class));
    }

    public function testDieTrefferlisteFuehrtZurRueckfrage(): void
    {
        $this->llmEinsetzen();
        $anna = $this->anmelden('anna@example.org');
        $this->trefferAnlegen($anna, 'Neu');

        $crawler = $this->client->request('GET', '/');

        $link = $crawler->filter('.alle-neu-bewerten-leiste a#alle-neu-bewerten');
        self::assertSame('alle offenen neu bewerten', trim($link->text()));
        self::assertSame('/treffer/neu-bewerten', $link->attr('href'));
        self::assertCount(1, $crawler->filter('#alle-neu-bewerten'), 'genau einmal auf der Seite');
    }

    public function testDerHinweisAufEinGeaendertesKandidatenprofilFuehrtZurRueckfrage(): void
    {
        $this->llmEinsetzen();
        $anna = $this->anmelden('anna@example.org', profilGeaendertAm: '2026-12-05 10:00:00');
        $this->bewertungAnlegen($this->trefferAnlegen($anna, 'Alt bewertet'), 60, '2026-12-02 10:00:00');

        $crawler = $this->client->request('GET', '/');

        $link = $crawler->filter('#kandidatenprofil-geaendert a#alle-neu-bewerten');
        self::assertSame('alle offenen neu bewerten', trim($link->text()));
        self::assertSame('/treffer/neu-bewerten', $link->attr('href'));
        self::assertCount(1, $crawler->filter('#alle-neu-bewerten'), 'genau einmal auf der Seite');
    }

    public function testOhneKandidatenprofilSindBeideButtonsAusMitHinweis(): void
    {
        $this->llmEinsetzen();
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->client->loginUser($anna);
        $sichtung = $this->trefferAnlegen($anna, 'PHP-Entwickler');

        // Trefferliste
        $crawler = $this->client->request('GET', '/');
        $button = $crawler->filter('#alle-neu-bewerten');
        self::assertSame('button', $button->nodeName());
        self::assertNotNull($button->attr('disabled'));
        self::assertStringContainsString(NeuBewerten::OHNE_KANDIDATENPROFIL, $crawler->filter('#alle-neu-bewerten-gesperrt')->text());
        self::assertSame('/kandidatenprofil', $crawler->filter('#alle-neu-bewerten-gesperrt a')->attr('href'));

        // Detailansicht
        $crawler = $this->client->request('GET', '/treffer/'.$sichtung->getId());
        self::assertNotNull($crawler->filter('form.detail-neu-bewerten button')->attr('disabled'));
        self::assertStringContainsString(NeuBewerten::OHNE_KANDIDATENPROFIL, $crawler->filter('#neu-bewerten-gesperrt')->text());
        $detailToken = $this->token($crawler, 'form.detail-neu-bewerten');

        // Rückfrage
        $crawler = $this->client->request('GET', '/treffer/neu-bewerten');
        self::assertNotNull($crawler->filter('#alle-neu-bewerten-bestaetigen button')->attr('disabled'));
        self::assertStringContainsString(NeuBewerten::OHNE_KANDIDATENPROFIL, $crawler->filter('#neu-bewerten-gesperrt')->text());
        $alleToken = $this->token($crawler, '#alle-neu-bewerten-bestaetigen');

        // Auch am Button vorbei geht nichts an den Worker
        $this->client->request('POST', '/treffer/'.$sichtung->getId().'/neu-bewerten', ['_token' => $detailToken]);
        self::assertResponseRedirects('/treffer/'.$sichtung->getId(), 303);
        self::assertStringContainsString(NeuBewerten::OHNE_KANDIDATENPROFIL, $this->client->followRedirect()->filter('.hinweis.fehler')->text());
        $this->client->request('POST', '/treffer/neu-bewerten', ['_token' => $alleToken]);
        self::assertResponseRedirects('/treffer/neu-bewerten', 303);
        self::assertStringContainsString(NeuBewerten::OHNE_KANDIDATENPROFIL, $this->client->followRedirect()->filter('.hinweis.fehler')->text());
        self::assertSame([], $this->asyncNachrichten(TrefferNeuBewerten::class));
    }

    public function testOhneApiKeySindBeideButtonsAus(): void
    {
        $this->llmEinsetzen();
        $anna = $this->anmelden('anna@example.org');
        $this->apiKeyEntfernen($anna);
        $sichtung = $this->trefferAnlegen($anna, 'PHP-Entwickler');

        $crawler = $this->client->request('GET', '/');
        self::assertNotNull($crawler->filter('#alle-neu-bewerten')->attr('disabled'));
        self::assertStringContainsString(ApiKeyZustand::Fehlt->hinweis(), $crawler->filter('#alle-neu-bewerten-gesperrt')->text());

        $crawler = $this->client->request('GET', '/treffer/'.$sichtung->getId());
        self::assertNotNull($crawler->filter('form.detail-neu-bewerten button')->attr('disabled'));
        self::assertStringContainsString(ApiKeyZustand::Fehlt->hinweis(), $crawler->filter('#neu-bewerten-gesperrt')->text());
        self::assertSame('/einstellungen', $crawler->filter('#neu-bewerten-gesperrt a')->attr('href'));

        $this->postAmButtonVorbeiWirdAbgelehnt($sichtung, $crawler, ApiKeyZustand::Fehlt);
    }

    public function testMitUngueltigemApiKeySindBeideButtonsAusUndEinPostSchicktNichts(): void
    {
        $this->llmEinsetzen();
        $anna = $this->anmelden('anna@example.org', profilGeaendertAm: '2026-12-05 10:00:00');
        $sichtung = $this->trefferAnlegen($anna, 'PHP-Entwickler');
        $this->bewertungAnlegen($sichtung, 60, '2026-12-02 10:00:00');
        $this->apiKeyAlsUngueltigMarkieren($anna, self::berlin('2026-12-09 10:00:00'));

        $crawler = $this->client->request('GET', '/');
        self::assertCount(0, $crawler->filter('#kandidatenprofil-geaendert'), 'kein Hinweis auf das geänderte Kandidatenprofil');
        self::assertNotNull($crawler->filter('#alle-neu-bewerten')->attr('disabled'));
        self::assertStringContainsString(ApiKeyZustand::Ungueltig->hinweis(), $crawler->filter('#alle-neu-bewerten-gesperrt')->text());

        $crawler = $this->client->request('GET', '/treffer/'.$sichtung->getId());
        self::assertNotNull($crawler->filter('form.detail-neu-bewerten button')->attr('disabled'));
        self::assertStringContainsString(ApiKeyZustand::Ungueltig->hinweis(), $crawler->filter('#neu-bewerten-gesperrt')->text());

        $this->postAmButtonVorbeiWirdAbgelehnt($sichtung, $crawler, ApiKeyZustand::Ungueltig);
    }

    public function testMitNichtEntschluesselbaremApiKeySindBeideButtonsAusUndEinPostSchicktNichts(): void
    {
        $this->llmEinsetzen();
        $anna = $this->anmelden('anna@example.org', profilGeaendertAm: '2026-12-05 10:00:00');
        $sichtung = $this->trefferAnlegen($anna, 'PHP-Entwickler');
        $this->bewertungAnlegen($sichtung, 60, '2026-12-02 10:00:00');
        $this->apiKeyNichtEntschluesselbar($anna);

        $crawler = $this->client->request('GET', '/');
        self::assertCount(0, $crawler->filter('#kandidatenprofil-geaendert'), 'kein Hinweis auf das geänderte Kandidatenprofil');
        self::assertNotNull($crawler->filter('#alle-neu-bewerten')->attr('disabled'));
        self::assertStringContainsString(ApiKeyZustand::NeuEingeben->hinweis(), $crawler->filter('#alle-neu-bewerten-gesperrt')->text());

        $crawler = $this->client->request('GET', '/treffer/'.$sichtung->getId());
        self::assertNotNull($crawler->filter('form.detail-neu-bewerten button')->attr('disabled'));
        self::assertStringContainsString(ApiKeyZustand::NeuEingeben->hinweis(), $crawler->filter('#neu-bewerten-gesperrt')->text());

        $this->postAmButtonVorbeiWirdAbgelehnt($sichtung, $crawler, ApiKeyZustand::NeuEingeben);
    }

    /**
     * Ohne gültigen Key schicken weder „Neu bewerten“ noch „alle offenen neu bewerten“ eine Message, auch nicht mit
     * gültigem CSRF-Token am Button vorbei.
     */
    private function postAmButtonVorbeiWirdAbgelehnt(Sichtung $sichtung, Crawler $detail, ApiKeyZustand $zustand): void
    {
        $detailToken = $this->token($detail, 'form.detail-neu-bewerten');
        $crawler = $this->client->request('GET', '/treffer/neu-bewerten');
        self::assertNotNull($crawler->filter('#alle-neu-bewerten-bestaetigen button')->attr('disabled'));
        self::assertSame('/einstellungen', $crawler->filter('#neu-bewerten-gesperrt a')->attr('href'));
        $alleToken = $this->token($crawler, '#alle-neu-bewerten-bestaetigen');

        $this->client->request('POST', '/treffer/'.$sichtung->getId().'/neu-bewerten', ['_token' => $detailToken]);
        self::assertResponseRedirects('/treffer/'.$sichtung->getId(), 303);
        self::assertStringContainsString($zustand->hinweis(), $this->client->followRedirect()->filter('.hinweis.fehler')->text());
        $this->client->request('POST', '/treffer/neu-bewerten', ['_token' => $alleToken]);
        self::assertResponseRedirects('/treffer/neu-bewerten', 303);
        self::assertStringContainsString($zustand->hinweis(), $this->client->followRedirect()->filter('.hinweis.fehler')->text());

        self::assertSame([], $this->asyncNachrichten(TrefferNeuBewerten::class));
        self::assertSame([], $this->anbieter->anfragen);
    }

    private function llmEinsetzen(int $tageslimit = 300): void
    {
        self::getContainer()->set(Llm::class, $this->llmBauen($this->anbieter, $tageslimit));
    }

    private function anmelden(string $email, string $profilGeaendertAm = '2026-12-01 09:00:00'): Jobsuchender
    {
        $jobsuchender = $this->mitProfil($this->jobsuchendenAnlegen($email), $profilGeaendertAm);
        $this->client->loginUser($jobsuchender);

        return $jobsuchender;
    }

    private function mitProfil(Jobsuchender $jobsuchender, string $geaendertAm = '2026-12-01 09:00:00'): Jobsuchender
    {
        $this->em()->persist(new Kandidatenprofil($jobsuchender, 'PHP und Symfony seit 2019', 'Hybrid', self::berlin($geaendertAm)));
        $this->em()->flush();
        $this->apiKeyHinterlegen($jobsuchender);

        return $jobsuchender;
    }

    private function trefferAnlegen(Jobsuchender $jobsuchender, string $titel, Bewerbungsstand $stand = Bewerbungsstand::Neu): Sichtung
    {
        $am = new \DateTimeImmutable('2026-12-01 10:00:00');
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

    private function bewertungAnlegen(Sichtung $sichtung, int $score, string $amInBerlin): void
    {
        $antwort = Bewertungsantwort::pruefen(['score' => $score, 'begruendung' => 'Passt.', 'pro' => [], 'contra' => [], 'datengrundlage' => 'gut', 'aus_text' => []]);
        $this->em()->persist(new Bewertung($sichtung, $antwort, 'claude-haiku-5-5', 1, self::berlin($amInBerlin)));
        $this->em()->flush();
    }

    private function verbrauchAnlegen(Jobsuchender $jobsuchender, int $anzahl): void
    {
        for ($i = 0; $i < $anzahl; ++$i) {
            $this->em()->persist(new LlmVerbrauch($jobsuchender, LlmZweck::Bewerten, 'claude-haiku-5-5', 1, 1, self::berlin('2026-12-10 09:00:00')));
        }
        $this->em()->flush();
    }

    /**
     * @return list<int> Scores aller Bewertungen der Sichtung, älteste zuerst
     */
    private function scores(Sichtung $sichtung): array
    {
        /** @var list<int|string> $scores */
        $scores = $this->em()->getConnection()->fetchFirstColumn('SELECT score FROM bewertung WHERE sichtung_id = ? ORDER BY erstellt_am, id', [$sichtung->getId()]);

        return array_map(intval(...), $scores);
    }

    private function anzahlBewertungen(): int
    {
        /** @var int|string $anzahl */
        $anzahl = $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM bewertung');

        return (int) $anzahl;
    }

    /**
     * Messages im Transport `async`, die mindestens eine Stunde später verfügbar werden.
     */
    private function wartetAufMorgen(): int
    {
        /** @var int|string $anzahl */
        $anzahl = $this->em()->getConnection()->fetchOne(
            "SELECT COUNT(*) FROM messenger_messages WHERE queue_name = 'default' AND available_at > created_at + INTERVAL '1 hour'",
        );

        return (int) $anzahl;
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
