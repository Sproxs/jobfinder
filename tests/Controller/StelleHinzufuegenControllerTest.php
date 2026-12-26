<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Anzeige;
use App\Entity\Jobsuchender;
use App\Entity\KiFunktion;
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
use App\Service\StelleHinzufuegen\HttpSeitenabruf;
use App\Service\StelleHinzufuegen\Seitenabruf;
use App\Service\StelleHinzufuegen\SeitenabrufFehlgeschlagen;
use App\Service\StelleHinzufuegen\UrlVorausfuellen;
use App\Tests\AsyncNachrichten;
use App\Tests\GeocoderAttrappe;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\LlmAnbieterAttrappe;
use App\Tests\LlmBauen;
use App\Tests\NamensaufloesungAttrappe;
use App\Tests\SeitenabrufAttrappe;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * Seite „Stelle hinzufügen“ (Konzept § 4.3 „Manuell“, § 4.7 Punkt 4): Text oder Link → „Vorausfüllen“ → Formular →
 * bestätigen. LLM, Geocoder und Seitenabruf sind Attrappen; der Seitenabruf liefert gespeicherte Seiten aus
 * tests/Fixtures/manuell/.
 */
final class StelleHinzufuegenControllerTest extends WebTestCase
{
    use AsyncNachrichten;
    use ClockSensitiveTrait;
    use JobsuchendeAnlegen;
    use LlmBauen;
    use TestzustandZuruecksetzen;

    private const string TEXT = "Muster GmbH sucht PHP-Entwickler (m/w/d) in 82377 Penzberg.\n\nAufgaben: Symfony.";
    private const string LINK = 'https://www.firma.example/jobs/4711';

    private KernelBrowser $client;
    private LlmAnbieterAttrappe $anbieter;
    private GeocoderAttrappe $geocoder;
    private Seitenabruf $seitenabruf;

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
        $this->seitenabruf = SeitenabrufAttrappe::mitFixture('karriereseite.html');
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

    public function testIstVorausfuellenInDerKiFreigabeNichtFreigegebenLaesstSichDasFormularVonHandAusfuellen(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $admin = $this->jobsuchendenAnlegen('admin@example.org', istAdmin: true);
        $this->apiKeyHinterlegen($admin);
        $this->kiFreigabeAnlegen($anna, $admin, funktionen: [KiFunktion::Bewerten]);

        $crawler = $this->client->request('GET', '/stelle-hinzufuegen');
        self::assertNotNull($crawler->filter('form.vorausfuellen button')->attr('disabled'));
        self::assertStringContainsString('Vorausfüllen ist in deiner KI-Freigabe nicht freigegeben', $crawler->filter('#vorausfuellen-aus')->text());
        self::assertNull($crawler->filter('#angaben form button[type="submit"]')->attr('disabled'), 'das Formular lässt sich absenden');

        $this->client->submit($crawler->filter('#angaben form')->form([
            'stelle_hinzufuegen[firma]' => 'Beispiel AG',
            'stelle_hinzufuegen[titel]' => 'Backend-Entwickler',
            'stelle_hinzufuegen[orte]' => 'München',
            'stelle_hinzufuegen[beschreibung]' => 'Von Hand abgetippt.',
        ]));

        $stelle = $this->einzigeStelle()->fuer($anna);
        self::assertSame('Beispiel AG', $stelle->getFirma());
        self::assertSame('Backend-Entwickler', $stelle->getTitel());
        self::assertSame('Von Hand abgetippt.', $stelle->getBeschreibung());
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('h1', 'Backend-Entwickler');
        self::assertStringContainsString('Bewertung läuft', $crawler->filter('.hinweis.erfolg')->text(), 'Bewerten ist freigegeben');
        self::assertSame([], array_filter($this->anbieter->anfragen, static fn ($anfrage): bool => LlmZweck::Vorausfuellen === $anfrage->zweck), 'kein Call zum Vorausfüllen');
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

    public function testSeiteZeigtDasFeldFuerDenLink(): void
    {
        $this->anmelden('anna@example.org', mitKey: true);

        $crawler = $this->client->request('GET', '/stelle-hinzufuegen');

        $formular = $crawler->filter('#anzeigenlink form.per-link');
        self::assertSame('/stelle-hinzufuegen/url', $formular->attr('action'));
        self::assertSame('url', $formular->filter('input[name="link"]')->attr('type'));
        self::assertSame('Abrufen und vorausfüllen', $formular->filter('button')->text());
        self::assertNull($formular->filter('button')->attr('disabled'));
        self::assertSelectorNotExists('#link-fehler');
    }

    public function testPerLinkWirdVorausgefuelltUndDerLinkWirdLinkDerAnzeige(): void
    {
        $anna = $this->anmelden('anna@example.org', mitKey: true);

        $crawler = $this->perLink(self::LINK);

        self::assertResponseIsSuccessful();
        self::assertInstanceOf(SeitenabrufAttrappe::class, $this->seitenabruf);
        self::assertSame([self::LINK], $this->seitenabruf->urls);
        self::assertCount(1, $this->anbieter->anfragen);
        self::assertStringStartsWith("<anzeige>\n# PHP-Entwickler (m/w/d) Symfony\n\n- Beispiel Software GmbH", $this->anbieter->anfragen[0]->eingabe, 'das LLM bekommt den lesbaren Text der Seite');
        self::assertSelectorTextContains('#angaben .hinweis.erfolg', 'Vorausgefüllt aus der Seite der Anzeige');
        self::assertSame('Muster GmbH', $this->feld($crawler, 'firma'));
        self::assertSame('PHP-Entwickler (m/w/d)', $this->feld($crawler, 'titel'));
        self::assertSame("82377 Penzberg\nMünchen", $this->feld($crawler, 'orte'));
        self::assertSame(self::LINK, $this->feld($crawler, 'url'));
        self::assertSame(self::LINK, $crawler->filter('input[name="link"]')->attr('value'));

        $this->client->submit($crawler->filter('#angaben form')->form());

        $stelle = $this->einzigeStelle()->fuer($anna);
        self::assertSame('Muster GmbH', $stelle->getFirma());
        self::assertSame(self::LINK, $stelle->getAnzeigen()[0]->getUrl());
        self::assertSame('manuell', $stelle->getAnzeigen()[0]->getQuelle());
    }

    public function testOhneGueltigenApiKeyHoltDieSeiteDenTextTrotzdemAbUndLegtIhnInDieBeschreibung(): void
    {
        $this->anmelden('anna@example.org');

        $crawler = $this->client->request('GET', '/stelle-hinzufuegen');
        self::assertSame('Abrufen', $crawler->filter('form.per-link button')->text());
        self::assertNull($crawler->filter('form.per-link button')->attr('disabled'), 'Abrufen geht auch ohne Key');
        $crawler = $this->client->submit($crawler->filter('form.per-link')->form(['link' => self::LINK]));

        self::assertResponseIsSuccessful();
        self::assertInstanceOf(SeitenabrufAttrappe::class, $this->seitenabruf);
        self::assertSame([self::LINK], $this->seitenabruf->urls);
        self::assertSame([], $this->anbieter->anfragen, 'kein LLM-Call');
        self::assertSame([], $this->em()->getRepository(LlmVerbrauch::class)->findAll());
        $hinweis = $crawler->filter('#angaben .hinweis.warnung')->text();
        self::assertStringContainsString('Kein API-Key', $hinweis);
        self::assertStringContainsString('Der Text der Seite steht in der Beschreibung', $hinweis);
        self::assertSame('', $this->feld($crawler, 'firma'));
        self::assertSame('', $this->feld($crawler, 'titel'));
        self::assertSame('', $this->feld($crawler, 'orte'));
        self::assertStringStartsWith("# PHP-Entwickler (m/w/d) Symfony\n\n- Beispiel Software GmbH\n", $this->feld($crawler, 'beschreibung'));
        self::assertStringNotContainsString('dataLayer', $this->feld($crawler, 'beschreibung'));
        self::assertSame(self::LINK, $this->feld($crawler, 'url'));
    }

    public function testScheitertDerAbrufSagtDieSeiteDasUndBietetDasEinfuegenAlsTextAn(): void
    {
        $this->seitenabruf = SeitenabrufAttrappe::mitFehler(SeitenabrufFehlgeschlagen::httpStatus(404));
        $this->anmelden('anna@example.org', mitKey: true);

        $crawler = $this->perLink(self::LINK);

        self::assertResponseStatusCodeSame(422);
        $fehler = $crawler->filter('#anzeigenlink #link-fehler');
        self::assertStringContainsString('Die Seite antwortet mit HTTP 404.', $fehler->text());
        self::assertStringContainsString('füge ihn unten ein', $fehler->text());
        self::assertSame('#text', $fehler->filter('a')->attr('href'));
        self::assertNotNull($crawler->filter('textarea[name="text"]')->attr('autofocus'), 'der Cursor steht im Textfeld');
        self::assertSame(self::LINK, $crawler->filter('input[name="link"]')->attr('value'), 'der Link bleibt stehen');
        self::assertSame(self::LINK, $this->feld($crawler, 'url'), 'der Link steht schon im Formular');
        self::assertCount(0, $this->anbieter->anfragen);

        // Der Text wird eingefügt: Der Link geht mit und wird Link der Anzeige.
        $crawler = $this->client->submit($crawler->filter('form.vorausfuellen')->form(['text' => self::TEXT]));

        self::assertResponseIsSuccessful();
        self::assertSame('Muster GmbH', $this->feld($crawler, 'firma'));
        self::assertSame(self::LINK, $this->feld($crawler, 'url'));
        self::assertStringContainsString(self::TEXT, $this->anbieter->anfragen[0]->eingabe);
    }

    public function testKaumTextSagtDieSeiteDasUndBietetDasEinfuegenAlsTextAn(): void
    {
        $this->seitenabruf = SeitenabrufAttrappe::mitFixture('nur-javascript.html');
        $this->anmelden('anna@example.org', mitKey: true);

        $crawler = $this->perLink(self::LINK);

        self::assertResponseStatusCodeSame(422);
        $fehler = $crawler->filter('#link-fehler')->text();
        self::assertStringContainsString('kaum Text', $fehler);
        self::assertStringContainsString('JavaScript', $fehler);
        self::assertSame('#text', $crawler->filter('#link-fehler a')->attr('href'));
        self::assertSame([], $this->anbieter->anfragen, 'kein Call für kaum Text');
        self::assertSame('', $this->feld($crawler, 'beschreibung'));
    }

    /**
     * Ohne gültigen API-Key ist „Vorausfüllen“ am Textfeld gesperrt: Der Hinweis schickt deshalb in die Beschreibung
     * des Formulars „Angaben zur Stelle“, das sich absenden lässt.
     */
    public function testOhneApiKeyVerweistDerHinweisNachGescheitertemAbrufAufDieBeschreibung(): void
    {
        $this->seitenabruf = SeitenabrufAttrappe::mitFehler(SeitenabrufFehlgeschlagen::httpStatus(404));
        $anna = $this->anmelden('anna@example.org');

        $crawler = $this->perLink(self::LINK);

        self::assertResponseStatusCodeSame(422);
        $fehler = $crawler->filter('#anzeigenlink #link-fehler');
        self::assertStringContainsString('Die Seite antwortet mit HTTP 404.', $fehler->text());
        $this->assertHinweisVerweistAufDieBeschreibung($crawler);
        self::assertSame(self::LINK, $this->feld($crawler, 'url'), 'der Link steht schon im Formular');

        // Der Weg, den der Hinweis nennt, lässt sich absenden: Text in die Beschreibung, Rest von Hand.
        $this->client->submit($crawler->filter('#angaben form')->form([
            'stelle_hinzufuegen[firma]' => 'Muster GmbH',
            'stelle_hinzufuegen[titel]' => 'PHP-Entwickler',
            'stelle_hinzufuegen[beschreibung]' => self::TEXT,
        ]));

        $stelle = $this->einzigeStelle()->fuer($anna);
        self::assertSame(self::TEXT, $stelle->getBeschreibung());
        self::assertSame(self::LINK, $stelle->getAnzeigen()[0]->getUrl());
        self::assertSame([], $this->anbieter->anfragen);
    }

    public function testOhneApiKeyVerweistDerHinweisBeiKaumTextAufDieBeschreibung(): void
    {
        $this->seitenabruf = SeitenabrufAttrappe::mitFixture('nur-javascript.html');
        $this->anmelden('anna@example.org');

        $crawler = $this->perLink(self::LINK);

        self::assertResponseStatusCodeSame(422);
        $fehler = $crawler->filter('#link-fehler')->text();
        self::assertStringContainsString('kaum Text', $fehler);
        self::assertStringContainsString('JavaScript', $fehler);
        $this->assertHinweisVerweistAufDieBeschreibung($crawler);
        self::assertSame('', $this->feld($crawler, 'beschreibung'));
        self::assertSame([], $this->anbieter->anfragen);
    }

    public function testOhneApiKeyVerweistDerHinweisAnDerDrosselungAufDieBeschreibung(): void
    {
        $anna = $this->anmelden('anna@example.org');
        /** @var RateLimiterFactoryInterface $limiter */
        $limiter = self::getContainer()->get('limiter.url_abruf');
        $limiter->create('jobsuchender-'.$anna->getId())->consume(UrlVorausfuellen::ABRUFE_PRO_MINUTE);

        $crawler = $this->perLink(self::LINK);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Höchstens 5 Links pro Minute', $crawler->filter('#link-fehler')->text());
        $this->assertHinweisVerweistAufDieBeschreibung($crawler);
        self::assertInstanceOf(SeitenabrufAttrappe::class, $this->seitenabruf);
        self::assertSame([], $this->seitenabruf->urls);
    }

    public function testUngueltigerLinkWirdNichtAbgerufen(): void
    {
        $this->anmelden('anna@example.org', mitKey: true);

        foreach (['', 'www.firma.example/jobs', 'ftp://www.firma.example/stelle', 'javascript:alert(1)'] as $link) {
            $crawler = $this->perLink($link);

            self::assertResponseStatusCodeSame(422);
            self::assertStringContainsString('mit http:// oder https://', $crawler->filter('#link-fehler')->text(), $link);
        }
        self::assertInstanceOf(SeitenabrufAttrappe::class, $this->seitenabruf);
        self::assertSame([], $this->seitenabruf->urls);
    }

    public function testInterneAdressenRuftDerServerNichtAb(): void
    {
        $anfragen = 0;
        $this->seitenabruf = new HttpSeitenabruf(new NoPrivateNetworkHttpClient(new MockHttpClient(static function () use (&$anfragen): MockResponse {
            ++$anfragen;

            return new MockResponse('<h1>intern</h1>');
        })), new NamensaufloesungAttrappe(['localhost' => '127.0.0.1']), new NullLogger());
        $this->anmelden('anna@example.org', mitKey: true);

        foreach (['http://127.0.0.1:8080/', 'http://169.254.169.254/latest/meta-data/', 'http://[::1]/', 'http://localhost/'] as $link) {
            $crawler = $this->perLink($link);

            self::assertResponseStatusCodeSame(422);
            self::assertStringContainsString('Diese Adresse ruft der Jobfinder nicht ab', $crawler->filter('#link-fehler')->text(), $link);
        }
        self::assertSame(0, $anfragen);
    }

    public function testIstDieDrosselungErreichtSagtDieSeiteDasUndRuftNichtsAb(): void
    {
        $anna = $this->anmelden('anna@example.org', mitKey: true);
        /** @var RateLimiterFactoryInterface $limiter */
        $limiter = self::getContainer()->get('limiter.url_abruf');
        // Vier der fünf Abrufe dieser Minute sind verbraucht: Der fünfte geht noch, der sechste nicht mehr.
        $limiter->create('jobsuchender-'.$anna->getId())->consume(UrlVorausfuellen::ABRUFE_PRO_MINUTE - 1);

        $this->perLink(self::LINK);
        self::assertResponseIsSuccessful();
        self::assertInstanceOf(SeitenabrufAttrappe::class, $this->seitenabruf);
        self::assertSame([self::LINK], $this->seitenabruf->urls);
        $anfragen = \count($this->anbieter->anfragen);

        $crawler = $this->perLink(self::LINK);

        self::assertResponseStatusCodeSame(422);
        $fehler = $crawler->filter('#link-fehler');
        self::assertStringContainsString('Höchstens 5 Links pro Minute ruft der Jobfinder für dich ab. Versuch es in einer Minute noch einmal.', $fehler->text());
        self::assertSame('#text', $fehler->filter('a')->attr('href'), 'Einfügen als Text geht weiter');
        self::assertSame(self::LINK, $this->feld($crawler, 'url'));
        self::assertSame([self::LINK], $this->seitenabruf->urls, 'der gedrosselte Link wird nicht abgerufen');
        self::assertCount($anfragen, $this->anbieter->anfragen, 'kein weiterer LLM-Call');
    }

    public function testDerServerRuftSeitenNurAbgesichertAb(): void
    {
        self::assertInstanceOf(HttpSeitenabruf::class, self::getContainer()->get(Seitenabruf::class));
    }

    public function testPerLinkMitUngueltigemTokenErgibt403(): void
    {
        $this->anmelden('anna@example.org', mitKey: true);

        $this->client->request('POST', '/stelle-hinzufuegen/url', ['_token' => 'falsch', 'link' => self::LINK]);

        self::assertResponseStatusCodeSame(403);
        self::assertInstanceOf(SeitenabrufAttrappe::class, $this->seitenabruf);
        self::assertSame([], $this->seitenabruf->urls);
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
        if (!self::getContainer()->initialized(Seitenabruf::class)) {
            self::getContainer()->set(Seitenabruf::class, $this->seitenabruf);
        }

        return $jobsuchender;
    }

    private function vorausfuellen(string $text): Crawler
    {
        $crawler = $this->client->request('GET', '/stelle-hinzufuegen');

        return $this->client->submit($crawler->filter('form.vorausfuellen')->form(['text' => $text]));
    }

    private function perLink(string $link): Crawler
    {
        $crawler = $this->client->request('GET', '/stelle-hinzufuegen');

        return $this->client->submit($crawler->filter('form.per-link')->form(['link' => $link]));
    }

    /**
     * Ohne gültigen Key: Der Hinweis nennt die Beschreibung im Formular „Angaben zur Stelle“ und verlinkt sie, nicht
     * das Textfeld mit dem gesperrten „Vorausfüllen“.
     */
    private function assertHinweisVerweistAufDieBeschreibung(Crawler $crawler): void
    {
        $fehler = $crawler->filter('#link-fehler');
        self::assertStringContainsString('in die Beschreibung', $fehler->text());
        self::assertStringContainsString('Angaben zur Stelle', $fehler->text());
        self::assertStringNotContainsString('füge ihn unten ein', $fehler->text());
        self::assertSame('#stelle_hinzufuegen_beschreibung', $fehler->filter('a')->attr('href'));
        $beschreibung = $crawler->filter('#angaben form textarea#stelle_hinzufuegen_beschreibung');
        self::assertCount(1, $beschreibung, 'das Ziel des Links gibt es');
        self::assertNotNull($beschreibung->attr('autofocus'), 'der Cursor steht in der Beschreibung');
        self::assertNull($crawler->filter('textarea[name="text"]')->attr('autofocus'), 'nicht im Textfeld, das sich ohne Key nicht absenden lässt');
        self::assertNotNull($crawler->filter('form.vorausfuellen button')->attr('disabled'));
        self::assertNull($crawler->filter('#angaben form button[type="submit"]')->attr('disabled'), 'das Formular lässt sich absenden');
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
