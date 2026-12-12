<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Anzeige;
use App\Entity\Jobsuchender;
use App\Entity\LlmVerbrauch;
use App\Entity\LlmZweck;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Message\TrefferBewerten;
use App\Service\Geocoding\Geocoder;
use App\Service\Geocoding\Geocodierung;
use App\Service\Llm\Llm;
use App\Service\Llm\LlmFehler;
use App\Service\Llm\LlmFehlergrund;
use App\Tests\AsyncNachrichten;
use App\Tests\GeocoderAttrappe;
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
 * Seite „Stelle hinzufügen“ (Konzept § 4.3 „Manuell“, § 4.7 Punkt 4): Text → „Vorausfüllen“ → Formular → bestätigen.
 * LLM und Geocoder sind Attrappen.
 */
final class StelleHinzufuegenControllerTest extends WebTestCase
{
    use AsyncNachrichten;
    use ClockSensitiveTrait;
    use JobsuchendeAnlegen;
    use LlmBauen;
    use TestzustandZuruecksetzen;

    private const string TEXT = "Muster GmbH sucht PHP-Entwickler (m/w/d) in 82377 Penzberg.\n\nAufgaben: Symfony.";

    private KernelBrowser $client;
    private LlmAnbieterAttrappe $anbieter;
    private GeocoderAttrappe $geocoder;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        self::mockTime(new \DateTimeImmutable('2026-12-10 14:00:00', new \DateTimeZone('Europe/Berlin')));
        $this->anbieter = new LlmAnbieterAttrappe(daten: [
            'firma' => 'Muster GmbH',
            'titel' => 'PHP-Entwickler (m/w/d)',
            'orte' => ['82377 Penzberg', 'München'],
            'beschreibung' => "## Aufgaben\n\nSymfony.",
        ]);
        $this->geocoder = new GeocoderAttrappe(Geocodierung::gefunden(47.7529, 11.3766));
    }

    public function testOhneAnmeldungGehtEsZurAnmeldung(): void
    {
        $this->client->request('GET', '/stelle-hinzufuegen');

        self::assertResponseRedirects('/anmelden');
    }

    public function testDieNavigationVerlinktDieSeite(): void
    {
        $this->anmelden('anna@example.org');

        $crawler = $this->client->request('GET', '/');

        $link = $crawler->filter('nav.navigation a:contains("Stelle hinzufügen")');
        self::assertCount(1, $link);
        self::assertSame('/stelle-hinzufuegen', $link->attr('href'));
    }

    public function testSeiteZeigtTextfeldUndLeeresFormular(): void
    {
        $this->anmelden('anna@example.org', mitKey: true);

        $crawler = $this->client->request('GET', '/stelle-hinzufuegen');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Stelle hinzufügen');
        self::assertCount(1, $crawler->filter('form.vorausfuellen textarea[name="text"]'));
        self::assertNull($crawler->filter('form.vorausfuellen button')->attr('disabled'), '„Vorausfüllen“ ist an');
        self::assertSelectorNotExists('#vorausfuellen-aus');
        foreach (['firma', 'titel', 'url'] as $feld) {
            self::assertSame('', (string) $crawler->filter(\sprintf('input[name="stelle_hinzufuegen[%s]"]', $feld))->attr('value'));
        }
        foreach (['orte', 'beschreibung'] as $feld) {
            self::assertSame('', $crawler->filter(\sprintf('textarea[name="stelle_hinzufuegen[%s]"]', $feld))->text());
        }
    }

    public function testVorausfuellenFuelltDasFormularVorUndAllesBleibtAenderbar(): void
    {
        $anna = $this->anmelden('anna@example.org', mitKey: true);

        $crawler = $this->vorausfuellen(self::TEXT);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#angaben .hinweis.erfolg', 'Vorausgefüllt');
        self::assertSame('Muster GmbH', $this->feld($crawler, 'firma'));
        self::assertSame('PHP-Entwickler (m/w/d)', $this->feld($crawler, 'titel'));
        self::assertSame("82377 Penzberg\nMünchen", $this->feld($crawler, 'orte'));
        self::assertSame("## Aufgaben\n\nSymfony.", $this->feld($crawler, 'beschreibung'));
        self::assertSame('', $this->feld($crawler, 'url'));
        self::assertSame(self::TEXT, $crawler->filter('textarea[name="text"]')->text(null, false), 'der Text bleibt stehen');
        foreach (['firma', 'titel', 'orte', 'beschreibung', 'url'] as $feld) {
            $element = $crawler->filter(\sprintf('[name="stelle_hinzufuegen[%s]"]', $feld));
            self::assertNull($element->attr('readonly'));
            self::assertNull($element->attr('disabled'));
        }

        self::assertCount(1, $this->anbieter->anfragen);
        self::assertSame(LlmZweck::Vorausfuellen, $this->anbieter->anfragen[0]->zweck);
        $verbrauch = $this->em()->getRepository(LlmVerbrauch::class)->findAll();
        self::assertCount(1, $verbrauch);
        self::assertSame(LlmZweck::Vorausfuellen, $verbrauch[0]->getZweck());
        self::assertSame($anna->getId(), $verbrauch[0]->getJobsuchender()->getId());
    }

    public function testVorausgefuelltGeaendertUndBestaetigt(): void
    {
        $anna = $this->anmelden('anna@example.org', mitKey: true);
        $crawler = $this->vorausfuellen(self::TEXT);

        $this->client->submit($crawler->filter('#angaben form')->form([
            'stelle_hinzufuegen[titel]' => 'Senior PHP-Entwickler (m/w/d)',
            'stelle_hinzufuegen[url]' => 'https://example.org/jobs/42',
        ]));

        $stelle = $this->einzigeStelle()->fuer($anna);
        self::assertSame('Muster GmbH', $stelle->getFirma());
        self::assertSame('Senior PHP-Entwickler (m/w/d)', $stelle->getTitel());
        self::assertSame(['Penzberg', 'München'], array_map(static fn ($o): string => $o->getLabel(), $stelle->getOrte()));
        $anzeigen = $stelle->getAnzeigen();
        self::assertCount(1, $anzeigen);
        self::assertSame('manuell', $anzeigen[0]->getQuelle());
        self::assertSame('https://example.org/jobs/42', $anzeigen[0]->getUrl());

        $sichtung = $this->em()->getRepository(Sichtung::class)->findOneBy(['stelle' => $stelle->getId()]);
        self::assertNotNull($sichtung);
        self::assertResponseRedirects('/treffer/'.$sichtung->getId(), 303);
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('h1', 'Senior PHP-Entwickler (m/w/d)');
        self::assertStringContainsString('ist jetzt ein Treffer', $crawler->filter('.hinweis.erfolg')->text());
        self::assertStringContainsString('Die Bewertung läuft im Hintergrund', $crawler->filter('.hinweis.erfolg')->text());
        self::assertStringContainsString('manuell', $crawler->filter('.detail-anzeigen')->text());
        self::assertSame([$sichtung->getId()], array_map(static fn (TrefferBewerten $n): int => $n->sichtungId, $this->asyncNachrichten(TrefferBewerten::class)));

        $crawler = $this->client->request('GET', '/');
        self::assertSame(['Senior PHP-Entwickler (m/w/d)'], $crawler->filter('.treffer-titel')->each(static fn (Crawler $t): string => trim($t->text())));
        self::assertStringContainsString('manuell aufgenommen', $crawler->filter('.treffer-etiketten')->text());
    }

    public function testAmTageslimitKommtDasFormularLeerMitDemTextInDerBeschreibung(): void
    {
        $anna = $this->anmelden('anna@example.org', mitKey: true);
        $anna->setTageslimit(0);
        $this->em()->flush();

        $crawler = $this->vorausfuellen(self::TEXT);

        self::assertResponseIsSuccessful();
        self::assertSame([], $this->anbieter->anfragen, 'kein Call');
        self::assertStringContainsString('Tageslimit', $crawler->filter('#angaben .hinweis.warnung')->text());
        self::assertSame('', $this->feld($crawler, 'firma'));
        self::assertSame('', $this->feld($crawler, 'titel'));
        self::assertSame('', $this->feld($crawler, 'orte'));
        self::assertSame(self::TEXT, $this->feld($crawler, 'beschreibung'));
    }

    public function testScheitertDerCallKommtDasFormularLeerMitDemText(): void
    {
        $this->anmelden('anna@example.org', mitKey: true);
        $this->anbieter->fehler = new LlmFehler(LlmFehlergrund::Netz, 'Timeout');

        $crawler = $this->vorausfuellen(self::TEXT);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('nicht geklappt', $crawler->filter('#angaben .hinweis.warnung')->text());
        self::assertSame('', $this->feld($crawler, 'firma'));
        self::assertSame(self::TEXT, $this->feld($crawler, 'beschreibung'));
    }

    public function testOhneApiKeyIstVorausfuellenAusMitHinweisUndLinkZuDenEinstellungen(): void
    {
        $this->anmelden('anna@example.org');

        $crawler = $this->client->request('GET', '/stelle-hinzufuegen');

        self::assertNotNull($crawler->filter('form.vorausfuellen button')->attr('disabled'));
        $hinweis = $crawler->filter('#vorausfuellen-aus');
        self::assertStringContainsString('Kein API-Key', $hinweis->text());
        self::assertSame('/einstellungen#api-key', $hinweis->filter('a')->attr('href'));
    }

    public function testOhneApiKeyFindetAuchPerPostKeinCallStatt(): void
    {
        $this->anmelden('anna@example.org');

        $crawler = $this->client->request('POST', '/stelle-hinzufuegen/vorausfuellen', [
            '_token' => $this->csrfToken(),
            'text' => self::TEXT,
        ]);

        self::assertResponseIsSuccessful();
        self::assertSame([], $this->anbieter->anfragen);
        self::assertSame([], $this->em()->getRepository(LlmVerbrauch::class)->findAll());
        self::assertSame(self::TEXT, $this->feld($crawler, 'beschreibung'));
    }

    public function testOhneApiKeyLaesstSichDasFormularVonHandAusfuellenUndBestaetigen(): void
    {
        $anna = $this->anmelden('anna@example.org');

        $crawler = $this->client->request('GET', '/stelle-hinzufuegen');
        $this->client->submit($crawler->filter('#angaben form')->form([
            'stelle_hinzufuegen[firma]' => 'Beispiel AG',
            'stelle_hinzufuegen[titel]' => 'Backend-Entwickler',
            'stelle_hinzufuegen[orte]' => "München\n\n80331 München",
            'stelle_hinzufuegen[beschreibung]' => 'Von Hand abgetippt.',
        ]));

        $stelle = $this->einzigeStelle()->fuer($anna);
        self::assertSame('Beispiel AG', $stelle->getFirma());
        self::assertSame('Backend-Entwickler', $stelle->getTitel());
        self::assertSame('Von Hand abgetippt.', $stelle->getBeschreibung());
        self::assertSame(['München', '80331 München'], $this->geocoder->anfragen, 'Orte werden geocodiert');
        self::assertNull($stelle->getAnzeigen()[0]->getUrl());
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('h1', 'Backend-Entwickler');
        self::assertStringNotContainsString('Bewertung läuft', $crawler->filter('.hinweis.erfolg')->text());
        self::assertSame([], $this->anbieter->anfragen);
    }

    public function testFirmaUndTitelSindPflicht(): void
    {
        $this->anmelden('anna@example.org');

        $crawler = $this->client->request('GET', '/stelle-hinzufuegen');
        $crawler = $this->client->submit($crawler->filter('#angaben form')->form([
            'stelle_hinzufuegen[firma]' => '  ',
            'stelle_hinzufuegen[titel]' => '',
            'stelle_hinzufuegen[beschreibung]' => 'Etwas Text',
        ]));

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Bitte gib die Firma an.', $crawler->filter('#angaben')->text());
        self::assertStringContainsString('Bitte gib den Titel an.', $crawler->filter('#angaben')->text());
        self::assertSame('Etwas Text', $this->feld($crawler, 'beschreibung'), 'die Eingaben bleiben');
        self::assertSame([], $this->em()->getRepository(Stelle::class)->findAll());
        self::assertSame([], $this->em()->getRepository(Anzeige::class)->findAll());
    }

    public function testLinkNurMitHttpOderHttps(): void
    {
        $this->anmelden('anna@example.org');

        $crawler = $this->client->request('GET', '/stelle-hinzufuegen');
        $crawler = $this->client->submit($crawler->filter('#angaben form')->form([
            'stelle_hinzufuegen[firma]' => 'Beispiel AG',
            'stelle_hinzufuegen[titel]' => 'Backend-Entwickler',
            'stelle_hinzufuegen[url]' => 'javascript:alert(1)',
        ]));

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('vollständigen Link', $crawler->filter('#angaben')->text());
        self::assertSame([], $this->em()->getRepository(Stelle::class)->findAll());
    }

    public function testHoechstensZehnOrte(): void
    {
        $this->anmelden('anna@example.org');

        $crawler = $this->client->request('GET', '/stelle-hinzufuegen');
        $crawler = $this->client->submit($crawler->filter('#angaben form')->form([
            'stelle_hinzufuegen[firma]' => 'Beispiel AG',
            'stelle_hinzufuegen[titel]' => 'Backend-Entwickler',
            'stelle_hinzufuegen[orte]' => implode("\n", array_map(static fn (int $i): string => 'Ort '.$i, range(1, 11))),
        ]));

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Höchstens 10 Orte', $crawler->filter('#angaben')->text());
        self::assertSame([], $this->geocoder->anfragen);
    }

    public function testVorausfuellenOhneTextZeigtEinenFehler(): void
    {
        $this->anmelden('anna@example.org', mitKey: true);

        $crawler = $this->vorausfuellen('   ');

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Bitte füge den Text einer Anzeige ein.', $crawler->filter('#anzeigentext')->text());
        self::assertSame([], $this->anbieter->anfragen);
    }

    public function testVorausfuellenMitUngueltigemTokenErgibt403(): void
    {
        $this->anmelden('anna@example.org', mitKey: true);

        $this->client->request('POST', '/stelle-hinzufuegen/vorausfuellen', ['_token' => 'falsch', 'text' => self::TEXT]);

        self::assertResponseStatusCodeSame(403);
        self::assertSame([], $this->anbieter->anfragen);
    }

    public function testBestaetigenMitUngueltigemTokenLegtNichtsAn(): void
    {
        $this->anmelden('anna@example.org');

        $this->client->request('POST', '/stelle-hinzufuegen', ['stelle_hinzufuegen' => [
            'firma' => 'Beispiel AG',
            'titel' => 'Backend-Entwickler',
            '_token' => 'falsch',
        ]]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame([], $this->em()->getRepository(Stelle::class)->findAll());
    }

    public function testFremdeDatenSindNieZuSehen(): void
    {
        $anna = $this->anmelden('anna@example.org', mitKey: true);
        $crawler = $this->vorausfuellen(self::TEXT);
        $this->client->submit($crawler->filter('#angaben form')->form());
        $this->client->followRedirect();
        $annasTreffer = $this->em()->getRepository(Sichtung::class)->findOneBy(['jobsuchender' => $anna->getId()]);
        self::assertNotNull($annasTreffer);
        $anfragenVonAnna = \count($this->anbieter->anfragen);

        $this->anmelden('ben@example.org');

        // Die Seite zeigt Ben nichts von Anna, und Annas Key gilt nicht für ihn.
        $crawler = $this->client->request('GET', '/stelle-hinzufuegen');
        self::assertStringNotContainsString('Muster GmbH', $crawler->filter('main')->text());
        self::assertSame('', $crawler->filter('textarea[name="text"]')->text());
        self::assertNotNull($crawler->filter('form.vorausfuellen button')->attr('disabled'));
        $this->client->request('POST', '/stelle-hinzufuegen/vorausfuellen', ['_token' => $this->csrfToken(), 'text' => self::TEXT]);
        self::assertCount($anfragenVonAnna, $this->anbieter->anfragen, 'kein Call für Ben, auch nicht mit Annas Key');

        // Annas Treffer ist nicht Bens Treffer.
        $this->client->request('GET', '/treffer/'.$annasTreffer->getId());
        self::assertResponseStatusCodeSame(404);
        $crawler = $this->client->request('GET', '/');
        self::assertCount(0, $crawler->filter('.treffer-titel'));
    }

    private function anmelden(string $email, bool $mitKey = false): Jobsuchender
    {
        $jobsuchender = $this->jobsuchendenAnlegen($email);
        if ($mitKey) {
            $this->apiKeyHinterlegen($jobsuchender);
        }
        $this->client->loginUser($jobsuchender);
        if (!self::getContainer()->initialized(Llm::class)) {
            self::getContainer()->set(Llm::class, $this->llmBauen($this->anbieter));
        }
        if (!self::getContainer()->initialized(Geocoder::class)) {
            self::getContainer()->set(Geocoder::class, $this->geocoder);
        }

        return $jobsuchender;
    }

    private function vorausfuellen(string $text): Crawler
    {
        $crawler = $this->client->request('GET', '/stelle-hinzufuegen');

        return $this->client->submit($crawler->filter('form.vorausfuellen')->form(['text' => $text]));
    }

    private function csrfToken(): string
    {
        $crawler = $this->client->request('GET', '/stelle-hinzufuegen');

        return (string) $crawler->filter('form.vorausfuellen input[name="_token"]')->attr('value');
    }

    private function feld(Crawler $crawler, string $feld): string
    {
        $element = $crawler->filter(\sprintf('[name="stelle_hinzufuegen[%s]"]', $feld));

        return 'textarea' === $element->nodeName() ? $element->text(null, false) : (string) $element->attr('value');
    }

    private function einzigeStelle(): Stelle
    {
        $this->em()->clear();
        $stellen = $this->em()->getRepository(Stelle::class)->findAll();
        self::assertCount(1, $stellen);

        return $stellen[0];
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
