<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Anschreiben;
use App\Entity\Ansprechpartner;
use App\Entity\Jobsuchender;
use App\Entity\Kandidatenprofil;
use App\Entity\LlmVerbrauch;
use App\Entity\LlmZweck;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Message\AnschreibenEntwerfen;
use App\MessageHandler\AnschreibenEntwerfenMessageHandler;
use App\Repository\AnschreibenRepository;
use App\Service\Anschreiben\Anschreibenverwaltung;
use App\Service\Llm\ApiKeyVerschluesselung;
use App\Service\Llm\Llm;
use App\Service\Llm\LlmAnfrage;
use App\Service\Llm\LlmFehler;
use App\Service\Llm\LlmFehlergrund;
use App\Service\Sichtung\Sichtungsergebnis;
use App\Tests\AsyncNachrichten;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\LlmAnbieterAttrappe;
use App\Tests\LlmBauen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Anschreiben per KI entwerfen (Konzept § 4.11, #215): Knopf in der Detailansicht, Entwurf im Worker mit
 * `prompts/anschreiben.md` und LLM_MODELL_ANSCHREIBEN, frei bearbeitbar und verschlüsselt gespeichert, „Neu entwerfen“
 * mit Rückfrage, eigenes Tageslimit und nur mit eigenem API-Key. Das LLM ist eine Attrappe, ohne Netz.
 */
final class AnschreibenControllerTest extends WebTestCase
{
    use AsyncNachrichten;
    use ClockSensitiveTrait;
    use JobsuchendeAnlegen;
    use LlmBauen;
    use TestzustandZuruecksetzen;

    private const string JETZT = '2026-12-15 14:00:00';
    private const string ENTWURF = "Sehr geehrte Damen und Herren,\n\nmit großem Interesse habe ich Ihre Anzeige gelesen.\n\nMit freundlichen Grüßen\nErika Musterfrau";

    private KernelBrowser $client;
    private LlmAnbieterAttrappe $anbieter;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        self::mockTime(new \DateTimeImmutable(self::JETZT, new \DateTimeZone('Europe/Berlin')));
        $this->anbieter = new LlmAnbieterAttrappe(modell: 'claude-sonnet-5-5', daten: ['anschreiben' => self::ENTWURF]);
    }

    public function testEntwerfenLaeuftImWorkerUndDieSeiteZeigtErstWirdEntworfenDannDenText(): void
    {
        $this->llmEinsetzen();
        $anna = $this->anmelden('anna@example.org', musteranschreiben: 'Liebe Leute, ich schreibe gern locker.');
        $treffer = $this->trefferAnlegen($anna, 'PHP-Entwickler (m/w/d)', 'Wir suchen Symfony-Erfahrung.');
        $this->ansprechpartnerAnlegen($treffer, 'Petra Personal', 'Teamleitung Recruiting', 'petra.personal@example.org', '+49 30 1234567');
        $this->ansprechpartnerAnlegen($treffer, 'Max Fachbereich');

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        $knopf = $crawler->filter('#anschreiben form.anschreiben-entwerfen button');
        self::assertSame('Anschreiben entwerfen', trim($knopf->text()));
        self::assertNull($knopf->attr('disabled'));
        $this->client->submit($knopf->form());

        self::assertResponseRedirects('/treffer/'.$treffer->getId().'#anschreiben', 303);
        $nachrichten = $this->asyncNachrichten(AnschreibenEntwerfen::class);
        self::assertCount(1, $nachrichten, 'eine Message an den Worker');
        self::assertSame($treffer->getId(), $nachrichten[0]->sichtungId);
        self::assertSame([], $this->anbieter->anfragen, 'entworfen wird erst im Worker');

        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('wird entworfen', $crawler->filter('.hinweis.erfolg')->text());
        $warten = $crawler->filter('#anschreiben .anschreiben-wird-entworfen');
        self::assertCount(1, $warten);
        self::assertSame('nachladen', $warten->attr('data-controller'));
        self::assertSame('/treffer/'.$treffer->getId().'/anschreiben', $warten->attr('data-nachladen-url-value'));
        self::assertNotNull($crawler->filter('#anschreiben .anschreiben-entwerfen button')->attr('disabled'));
        self::assertStringContainsString(Anschreibenverwaltung::ENTWURF_LAEUFT, $crawler->filter('#anschreiben-gesperrt')->text());

        // Der Worker entwirft
        self::getContainer()->get(AnschreibenEntwerfenMessageHandler::class)($nachrichten[0]);

        $anfrage = $this->einzigeAnfrage();
        self::assertSame(LlmZweck::Anschreiben, $anfrage->zweck);
        self::assertSame('claude-sonnet-5-5', $anfrage->modell);
        self::assertStringContainsString('Anschreibens', $anfrage->systemprompt);
        self::assertStringContainsString('Erika Musterfrau, PHP seit 2015', $anfrage->eingabe);
        self::assertStringContainsString('Remote bevorzugt', $anfrage->eingabe);
        self::assertStringContainsString('Liebe Leute, ich schreibe gern locker.', $anfrage->eingabe);
        self::assertStringContainsString('PHP-Entwickler (m/w/d)', $anfrage->eingabe);
        self::assertStringContainsString('Wir suchen Symfony-Erfahrung.', $anfrage->eingabe);
        // Ansprechpartner gehen mit allen Angaben an das LLM (Entscheidung des PO vom 15.12.2026, Konzept § 4.11)
        self::assertStringContainsString("<ansprechpartner>\n<name>Petra Personal</name>\n<rolle>Teamleitung Recruiting</rolle>\n<email>petra.personal@example.org</email>\n<telefon>+49 30 1234567</telefon>\n</ansprechpartner>", $anfrage->eingabe);
        self::assertStringContainsString("<ansprechpartner>\n<name>Max Fachbereich</name>\n</ansprechpartner>", $anfrage->eingabe);
        self::assertSame([self::TEST_API_KEY], $this->anbieter->apiKeys);

        // Die Seite fragt den Abschnitt nach und bekommt den Text
        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId().'/anschreiben');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('turbo-frame#anschreiben-inhalt'));
        self::assertCount(0, $crawler->filter('.anschreiben-wird-entworfen'));
        self::assertSame(self::ENTWURF, $crawler->filter('textarea#anschreiben_text')->text(null, false));

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertSame(self::ENTWURF, $crawler->filter('#anschreiben textarea#anschreiben_text')->text(null, false));
        self::assertStringContainsString('mit claude-sonnet-5-5', $crawler->filter('#anschreiben .anschreiben-stand')->text());

        $verbrauch = $this->em()->getRepository(LlmVerbrauch::class)->findAll();
        self::assertCount(1, $verbrauch);
        self::assertSame(LlmZweck::Anschreiben, $verbrauch[0]->getZweck());
        self::assertSame('claude-sonnet-5-5', $verbrauch[0]->getModell());

        $roh = $this->textRoh($treffer);
        self::assertStringNotContainsString('Interesse', $roh, 'der Text steht nur verschlüsselt in der Datenbank');
    }

    public function testDerEntwurfIstFreiBearbeitbarWirdVerschluesseltGespeichertUndLaesstSichKopieren(): void
    {
        $this->llmEinsetzen();
        $anna = $this->anmelden('anna@example.org');
        $treffer = $this->trefferAnlegen($anna, 'PHP-Entwickler');
        $this->entwurfSchreiben($treffer);

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        $formular = $crawler->filter('#anschreiben form.anschreiben-formular');
        self::assertSame('kopieren', $formular->attr('data-controller'));
        $kopieren = $formular->filter('button.anschreiben-kopieren');
        self::assertSame('Kopieren', trim($kopieren->text()));
        self::assertSame('kopieren#kopieren', $kopieren->attr('data-action'));
        self::assertSame('quelle', $formular->filter('textarea')->attr('data-kopieren-target'));

        $this->client->submit($formular->selectButton('Anschreiben speichern')->form(), ['text' => "  Mein eigener Text.\r\nZweite Zeile.  "]);

        self::assertResponseRedirects('/treffer/'.$treffer->getId().'#anschreiben', 303);
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.erfolg', 'Anschreiben gespeichert.');
        self::assertSame("Mein eigener Text.\nZweite Zeile.", $crawler->filter('textarea#anschreiben_text')->text(null, false));
        self::assertStringContainsString('entworfen am', $crawler->filter('.anschreiben-stand')->text(), 'der letzte KI-Schritt bleibt vermerkt');

        $roh = $this->textRoh($treffer);
        self::assertStringNotContainsString('eigener Text', $roh);
        self::assertSame("Mein eigener Text.\nZweite Zeile.", self::getContainer()->get(ApiKeyVerschluesselung::class)->entschluesseln($roh));
    }

    public function testEinAnschreibenVonHandGehtAuchOhneApiKey(): void
    {
        $anna = $this->anmelden('anna@example.org', apiKey: false);
        $treffer = $this->trefferAnlegen($anna, 'PHP-Entwickler');

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        $this->client->submit($crawler->filter('#anschreiben form.anschreiben-formular')->form(), ['text' => 'Von Hand geschrieben.']);

        $crawler = $this->client->followRedirect();
        self::assertSame('Von Hand geschrieben.', $crawler->filter('textarea#anschreiben_text')->text(null, false));
        self::assertStringNotContainsString('entworfen am', $crawler->filter('.anschreiben-stand')->text());
    }

    public function testNeuEntwerfenFragtVorherUndErsetztDenBearbeitetenTextErstNachDerRueckfrage(): void
    {
        $this->llmEinsetzen();
        $anna = $this->anmelden('anna@example.org');
        $treffer = $this->trefferAnlegen($anna, 'PHP-Entwickler');
        $this->entwurfSchreiben($treffer);
        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        $this->client->submit($crawler->filter('#anschreiben form.anschreiben-formular')->form(), ['text' => 'Mein bearbeiteter Text.']);

        // Mit Text ist der Knopf ein Link zur Rückfrage
        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertCount(0, $crawler->filter('#anschreiben form.anschreiben-entwerfen'));
        $link = $crawler->filter('#anschreiben a.anschreiben-neu-entwerfen');
        self::assertSame('Neu entwerfen', trim($link->text()));
        self::assertSame('/treffer/'.$treffer->getId().'/anschreiben/neu-entwerfen', $link->attr('href'));

        // Ein POST ohne Bestätigung führt nur zur Rückfrage
        $this->client->request('POST', '/treffer/'.$treffer->getId().'/anschreiben/entwerfen', ['_token' => $this->token($crawler, 'anschreiben-speichern')]);
        self::assertResponseStatusCodeSame(403, 'ein fremdes Token gilt nicht');
        $rueckfrage = $this->client->request('GET', '/treffer/'.$treffer->getId().'/anschreiben/neu-entwerfen');
        $token = $rueckfrage->filter('#neu-entwerfen-bestaetigen input[name="_token"]')->attr('value');
        $this->client->request('POST', '/treffer/'.$treffer->getId().'/anschreiben/entwerfen', ['_token' => $token]);
        self::assertResponseRedirects('/treffer/'.$treffer->getId().'/anschreiben/neu-entwerfen', 303);
        self::assertSame([], $this->asyncNachrichten(AnschreibenEntwerfen::class), 'ohne Bestätigung keine Message');

        $rueckfrage = $this->client->followRedirect();
        self::assertStringContainsString('ersetzt den bisherigen Text samt deinen Änderungen', $rueckfrage->filter('#rueckfrage-neu-entwerfen')->text());
        $this->client->submit($rueckfrage->filter('#neu-entwerfen-bestaetigen')->form());

        self::assertResponseRedirects('/treffer/'.$treffer->getId().'#anschreiben', 303);
        $nachrichten = $this->asyncNachrichten(AnschreibenEntwerfen::class);
        self::assertCount(1, $nachrichten);
        $this->anbieter->daten = ['anschreiben' => 'Ganz neuer Entwurf.'];
        self::getContainer()->get(AnschreibenEntwerfenMessageHandler::class)($nachrichten[0]);
        self::assertStringContainsString('<ansprechpartner>(keine angegeben)</ansprechpartner>', $this->anbieter->anfragen[\count($this->anbieter->anfragen) - 1]->eingabe, 'ohne Ansprechpartner ein Platzhalter');

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertSame('Ganz neuer Entwurf.', $crawler->filter('textarea#anschreiben_text')->text(null, false));
    }

    public function testScheitertDerEntwurfBleibtDerTextUndDieSeiteSagtEs(): void
    {
        $this->llmEinsetzen();
        $anna = $this->anmelden('anna@example.org');
        $treffer = $this->trefferAnlegen($anna, 'PHP-Entwickler');
        $this->entwurfSchreiben($treffer);

        $this->anbieter->fehler = new LlmFehler(LlmFehlergrund::Serverfehler, 'HTTP 529 overloaded_error');
        $this->entwurfSchreiben($treffer, ersetzen: true);

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertSame(self::ENTWURF, $crawler->filter('textarea#anschreiben_text')->text(null, false), 'der bisherige Text bleibt');
        self::assertStringContainsString('nicht erreichbar oder überlastet', $crawler->filter('#anschreiben .anschreiben-fehler')->text());
        self::assertCount(2, $this->em()->getRepository(LlmVerbrauch::class)->findAll(), 'der gescheiterte Call zählt');
    }

    public function testEineUnbrauchbareAntwortLaesstDenTextUnveraendert(): void
    {
        $this->llmEinsetzen();
        $anna = $this->anmelden('anna@example.org');
        $treffer = $this->trefferAnlegen($anna, 'PHP-Entwickler');
        $this->anbieter->daten = ['anschreiben' => '   '];

        $this->entwurfSchreiben($treffer);

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertSame('', $crawler->filter('textarea#anschreiben_text')->text(null, false));
        self::assertStringContainsString('unbrauchbar', $crawler->filter('.anschreiben-fehler')->text());
        self::assertSame('Anschreiben entwerfen', trim($crawler->filter('#anschreiben form.anschreiben-entwerfen button')->text()));
    }

    public function testEineUeberholteMessageEntwirftNichts(): void
    {
        $this->llmEinsetzen();
        $anna = $this->anmelden('anna@example.org');
        $treffer = $this->trefferAnlegen($anna, 'PHP-Entwickler');
        $this->entwurfSchreiben($treffer);

        // Dieselbe Message noch einmal (wiederholte Zustellung): Der Entwurf ist schon da
        self::getContainer()->get(AnschreibenEntwerfenMessageHandler::class)(new AnschreibenEntwerfen((int) $treffer->getId(), new \DateTimeImmutable(self::JETZT, new \DateTimeZone('Europe/Berlin'))));

        self::assertCount(1, $this->anbieter->anfragen);
    }

    public function testEinLiegengebliebenerEntwurfUeberschreibtKeinenSpaeterVonHandGespeichertenText(): void
    {
        // Die Uhr in der Zeitzone von PHP: Die Spalte speichert die Uhrzeit ohne Zeitzone, und Doctrine liest sie in
        // dieser Zeitzone zurück. In der CI ist das UTC, im Image Europe/Berlin; sonst gälte der Entwurf dort eine
        // Stunde länger als laufend.
        self::mockTime(new \DateTimeImmutable(self::JETZT));
        $this->llmEinsetzen();
        $anna = $this->anmelden('anna@example.org');
        $treffer = $this->trefferAnlegen($anna, 'PHP-Entwickler');
        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        $this->client->submit($crawler->filter('#anschreiben form.anschreiben-entwerfen')->form());
        $nachrichten = $this->asyncNachrichten(AnschreibenEntwerfen::class);
        self::assertCount(1, $nachrichten);

        // Der Worker steht; nach ENTWURF_HOECHSTENS_MINUTEN gilt der Entwurf als liegengeblieben
        $uhr = Clock::get();
        self::assertInstanceOf(MockClock::class, $uhr);
        $uhr->sleep((Anschreiben::ENTWURF_HOECHSTENS_MINUTEN + 1) * 60);
        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        $this->client->submit($crawler->filter('#anschreiben form.anschreiben-formular')->form(), ['text' => 'Von Hand geschrieben.']);
        self::assertResponseRedirects();
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('Anschreiben gespeichert.', $crawler->filter('.hinweis.erfolg')->text());

        $this->em()->clear();
        $anschreiben = self::getContainer()->get(AnschreibenRepository::class)->vonSichtung($this->em()->find(Sichtung::class, $treffer->getId()) ?? throw new \LogicException());
        self::assertNotNull($anschreiben);
        self::assertNull($anschreiben->getEntwurfAngefordertAm(), 'Speichern von Hand verwirft die offene Anforderung');

        // Jetzt kommt die alte Message doch noch an
        self::getContainer()->get(AnschreibenEntwerfenMessageHandler::class)($nachrichten[0]);

        self::assertSame([], $this->anbieter->anfragen, 'keine Anfrage an das LLM');
        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertSame('Von Hand geschrieben.', $crawler->filter('textarea#anschreiben_text')->text(null, false), 'der Text bleibt unverändert');
    }

    public function testDasTageslimitFuerAnschreibenSchaltetDenKnopfAusUndZaehltGetrenntVomBewerten(): void
    {
        $this->llmEinsetzen(tageslimit: 1, tageslimitAnschreiben: 1);
        $anna = $this->anmelden('anna@example.org');
        $treffer = $this->trefferAnlegen($anna, 'PHP-Entwickler');
        // Das Tageslimit fürs Bewerten ist erreicht; Anschreiben gehen trotzdem
        $this->verbrauchAnlegen($anna, LlmZweck::Bewerten);

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertStringContainsString('Heute noch 1 von 1 Entwürfen', $crawler->filter('#anschreiben .anschreiben-entwerfen')->text());
        $this->verbrauchAnlegen($anna, LlmZweck::Anschreiben);

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        $knopf = $crawler->filter('#anschreiben .anschreiben-entwerfen button');
        self::assertNotNull($knopf->attr('disabled'));
        $hinweis = $crawler->filter('#anschreiben-gesperrt');
        self::assertStringContainsString('Tageslimit für Anschreiben (1 pro Tag) ist heute erreicht', $hinweis->text());
        self::assertSame('/einstellungen', $hinweis->filter('a')->attr('href'));

        $this->postAmKnopfVorbei($treffer);
        self::assertSelectorTextContains('.hinweis.fehler', 'Tageslimit für Anschreiben');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function sperren(): iterable
    {
        yield 'ohne API-Key' => ['ohne-key', Anschreibenverwaltung::OHNE_API_KEY];
        yield 'nur mit KI-Freigabe' => ['nur-freigabe', Anschreibenverwaltung::NUR_FREIGABE];
        yield 'mit ungültigem Key' => ['ungueltig', 'API-Key ungültig'];
        yield 'ohne Lebenslauf' => ['ohne-lebenslauf', Anschreibenverwaltung::OHNE_KANDIDATENPROFIL];
        yield 'wartendes Konto' => ['wartend', Anschreibenverwaltung::KONTO_WARTET];
        // Anmelden geht in der Löschfrist nicht (testInDerLoeschfristGehtKeineAnmeldungUndKeinEntwurf), und der
        // Löschantrag beendet alle Sitzungen. Hier überlebt eine Sitzung trotzdem: Knopf und Controller sperren auch dann.
        yield 'in der Löschfrist' => ['loeschfrist', Anschreibenverwaltung::KONTO_IN_LOESCHFRIST];
    }

    #[DataProvider('sperren')]
    public function testOhneVoraussetzungIstDerKnopfAusMitHinweisUndEinPostSchicktNichts(string $fall, string $hinweis): void
    {
        $this->llmEinsetzen();
        $anna = $this->anmelden('anna@example.org', apiKey: 'ohne-key' !== $fall && 'nur-freigabe' !== $fall, lebenslauf: 'ohne-lebenslauf' === $fall ? '' : 'Erika Musterfrau, PHP seit 2015', zugelassen: 'wartend' !== $fall);
        if ('nur-freigabe' === $fall) {
            $admin = $this->jobsuchendenAnlegen('admin@example.org', istAdmin: true);
            $this->apiKeyHinterlegen($admin);
            $this->kiFreigabeAnlegen($anna, $admin);
        }
        if ('ungueltig' === $fall) {
            $this->apiKeyAlsUngueltigMarkieren($anna, new \DateTimeImmutable('2026-12-14 10:00:00'));
        }
        $treffer = $this->trefferAnlegen($anna, 'PHP-Entwickler');
        if ('loeschfrist' === $fall) {
            // Direkt an der Entität: Das Passwort bleibt, die Sitzung aus loginUser() also gültig
            $anna->loeschungBeantragen(new \DateTimeImmutable('2026-12-15 09:00:00'));
            $this->em()->flush();
        }

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertResponseIsSuccessful();
        $knopf = $crawler->filter('#anschreiben .anschreiben-entwerfen button');
        self::assertNotNull($knopf->attr('disabled'));
        self::assertStringContainsString($hinweis, $crawler->filter('#anschreiben-gesperrt')->text());
        self::assertCount(1, $crawler->filter('#anschreiben textarea#anschreiben_text'), 'von Hand schreiben geht immer');

        $this->postAmKnopfVorbei($treffer);
        self::assertSelectorTextContains('.hinweis.fehler', $hinweis);
        self::assertSame([], $this->anbieter->anfragen);
    }

    /**
     * In der Löschfrist kann sich niemand anmelden (Konzept § 4.1): Ohne Sitzung führen Seite und POST zur Anmeldung,
     * und es geht nichts an den Worker. Eine Message aus der Zeit vor dem Löschantrag schickt nichts an Anthropic.
     */
    public function testInDerLoeschfristGehtKeineAnmeldungUndKeinEntwurf(): void
    {
        $this->llmEinsetzen();
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->apiKeyHinterlegen($anna);
        $treffer = $this->trefferAnlegen($anna, 'PHP-Entwickler');
        $anna->loeschungBeantragen(new \DateTimeImmutable('2026-12-15 09:00:00'));
        $this->em()->flush();

        self::assertSame(Anschreibenverwaltung::KONTO_IN_LOESCHFRIST, self::getContainer()->get(Anschreibenverwaltung::class)->sperrgrund($treffer));

        // Anmelden mit richtigem Passwort scheitert
        $this->client->request('GET', '/anmelden');
        $this->client->submitForm('Anmelden', ['email' => 'anna@example.org', 'passwort' => self::TEST_PASSWORT]);
        self::assertResponseRedirects('/anmelden');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.fehler', 'Für dieses Konto ist die Löschung beantragt');

        // Ohne Anmeldung kein Knopf und kein Entwurf
        $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertResponseRedirects('/anmelden');
        $this->client->request('POST', '/treffer/'.$treffer->getId().'/anschreiben/entwerfen', ['_token' => 'egal', 'ersetzen' => '1']);
        self::assertResponseRedirects('/anmelden');
        self::assertSame([], $this->asyncNachrichten(AnschreibenEntwerfen::class), 'nichts an den Worker');

        // Auch eine Message aus der Zeit davor schickt nichts an Anthropic (die Anfragen haben den EntityManager geleert)
        $treffer = $this->em()->find(Sichtung::class, $treffer->getId());
        self::assertNotNull($treffer);
        $anschreiben = new Anschreiben($treffer, new \DateTimeImmutable(self::JETZT));
        $anschreiben->entwurfAnfordern(new \DateTimeImmutable(self::JETZT));
        $this->em()->persist($anschreiben);
        $this->em()->flush();
        self::getContainer()->get(AnschreibenEntwerfenMessageHandler::class)(new AnschreibenEntwerfen((int) $treffer->getId(), new \DateTimeImmutable(self::JETZT)));
        self::assertSame([], $this->anbieter->anfragen);
    }

    public function testFremderTreffer404UndUngueltigesToken403(): void
    {
        $this->llmEinsetzen();
        $bert = $this->jobsuchendenAnlegen('bert@example.org');
        $fremder = $this->trefferAnlegen($bert, 'Fremde Stelle');
        $anna = $this->anmelden('anna@example.org');
        $treffer = $this->trefferAnlegen($anna, 'PHP-Entwickler');

        foreach (['GET' => ['/anschreiben', '/anschreiben/neu-entwerfen'], 'POST' => ['/anschreiben', '/anschreiben/entwerfen']] as $methode => $pfade) {
            foreach ($pfade as $pfad) {
                $this->client->request($methode, '/treffer/'.$fremder->getId().$pfad);
                self::assertResponseStatusCodeSame(404, $methode.' '.$pfad);
            }
        }

        $this->client->request('POST', '/treffer/'.$treffer->getId().'/anschreiben/entwerfen', ['_token' => 'falsch']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/treffer/'.$treffer->getId().'/anschreiben', ['_token' => 'falsch', 'text' => 'x']);
        self::assertResponseStatusCodeSame(403);
        self::assertSame([], $this->asyncNachrichten(AnschreibenEntwerfen::class));
        self::assertNull(self::getContainer()->get(AnschreibenRepository::class)->vonSichtung($treffer));
    }

    public function testOhneServerSchluesselLaesstSichNichtsSpeichernUndNichtsEntwerfen(): void
    {
        self::getContainer()->set(ApiKeyVerschluesselung::class, new ApiKeyVerschluesselung(''));
        $anna = $this->anmelden('anna@example.org', apiKey: false, profil: false);
        $treffer = $this->trefferAnlegen($anna, 'PHP-Entwickler');

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertCount(1, $crawler->filter('#anschreiben .anschreiben-ohne-schluessel'));
        self::assertCount(0, $crawler->filter('#anschreiben textarea'));
        self::assertStringContainsString('LLM_KEY_SCHLUESSEL', $crawler->filter('#anschreiben-gesperrt')->text());
    }

    private function postAmKnopfVorbei(Sichtung $treffer): void
    {
        // Das Token des Entwerfens steht nicht auf der Seite, wenn der Knopf aus ist; die Rückfrage hat es immer
        $rueckfrage = $this->client->request('GET', '/treffer/'.$treffer->getId().'/anschreiben/neu-entwerfen');
        $token = (string) $rueckfrage->filter('#neu-entwerfen-bestaetigen input[name="_token"]')->attr('value');
        $this->client->request('POST', '/treffer/'.$treffer->getId().'/anschreiben/entwerfen', ['_token' => $token, 'ersetzen' => '1']);
        self::assertResponseRedirects('/treffer/'.$treffer->getId().'#anschreiben', 303);
        self::assertSame([], $this->asyncNachrichten(AnschreibenEntwerfen::class), 'ein POST am Knopf vorbei schickt nichts an den Worker');
        $this->client->followRedirect();
    }

    /**
     * Fordert den Entwurf über die Seite an und lässt den Worker ihn schreiben.
     */
    private function entwurfSchreiben(Sichtung $treffer, bool $ersetzen = false): void
    {
        if ($ersetzen) {
            $rueckfrage = $this->client->request('GET', '/treffer/'.$treffer->getId().'/anschreiben/neu-entwerfen');
            $this->client->submit($rueckfrage->filter('#neu-entwerfen-bestaetigen')->form());
        } else {
            $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
            $this->client->submit($crawler->filter('#anschreiben form.anschreiben-entwerfen')->form());
        }
        $nachrichten = $this->asyncNachrichten(AnschreibenEntwerfen::class);
        self::assertNotEmpty($nachrichten);
        self::getContainer()->get(AnschreibenEntwerfenMessageHandler::class)($nachrichten[\count($nachrichten) - 1]);
        // Die Message ist verarbeitet; aus dem Transport nehmen, damit der nächste Schritt nur neue sieht
        self::getContainer()->get(Connection::class)->executeStatement('DELETE FROM messenger_messages');
        // Eine neue Anforderung in derselben Sekunde wäre nicht von der alten zu unterscheiden
        $uhr = Clock::get();
        self::assertInstanceOf(MockClock::class, $uhr);
        $uhr->sleep(1);
    }

    private function einzigeAnfrage(): LlmAnfrage
    {
        self::assertCount(1, $this->anbieter->anfragen);

        return $this->anbieter->anfragen[0];
    }

    private function llmEinsetzen(int $tageslimit = 300, int $tageslimitAnschreiben = 20): void
    {
        self::getContainer()->set(Llm::class, $this->llmBauen($this->anbieter, $tageslimit, standardTageslimitAnschreiben: $tageslimitAnschreiben));
    }

    private function anmelden(string $email, bool $apiKey = true, string $lebenslauf = 'Erika Musterfrau, PHP seit 2015', string $musteranschreiben = '', bool $zugelassen = true, bool $profil = true): Jobsuchender
    {
        $jobsuchender = $this->jobsuchendenAnlegen($email, zugelassen: $zugelassen);
        if ($apiKey) {
            $this->apiKeyHinterlegen($jobsuchender);
        }
        if ($profil) {
            $kandidatenprofil = new Kandidatenprofil($jobsuchender, $lebenslauf, 'Remote bevorzugt', new \DateTimeImmutable('2026-12-01 09:00:00'));
            $kandidatenprofil->musteranschreibenAendern($musteranschreiben);
            $this->em()->persist($kandidatenprofil);
            $this->em()->flush();
        }
        $this->client->loginUser($jobsuchender);

        return $jobsuchender;
    }

    private function trefferAnlegen(Jobsuchender $jobsuchender, string $titel, ?string $beschreibung = null): Sichtung
    {
        $am = new \DateTimeImmutable('2026-12-01 10:00:00');
        $stelle = new Stelle('Muster GmbH', $titel, $am);
        if (null !== $beschreibung) {
            $stelle->setBeschreibung($beschreibung);
        }
        $sichtung = new Sichtung($jobsuchender, $stelle, $am);
        $sichtung->ergebnisUebernehmen(new Sichtungsergebnis([1], []), $am);
        $this->em()->persist($stelle);
        $this->em()->persist($sichtung);
        $this->em()->flush();

        return $sichtung;
    }

    private function ansprechpartnerAnlegen(Sichtung $treffer, string $name, ?string $rolle = null, ?string $email = null, ?string $telefon = null): void
    {
        $verschluesselung = self::getContainer()->get(ApiKeyVerschluesselung::class);
        $verschluesselt = static fn (?string $klartext): ?string => null === $klartext ? null : $verschluesselung->verschluesseln($klartext);
        $this->em()->persist(new Ansprechpartner($treffer, $verschluesselung->verschluesseln($name), $verschluesselt($rolle), $verschluesselt($email), $verschluesselt($telefon), new \DateTimeImmutable(self::JETZT)));
        $this->em()->flush();
    }

    private function verbrauchAnlegen(Jobsuchender $jobsuchender, LlmZweck $zweck): void
    {
        $this->em()->persist(new LlmVerbrauch($jobsuchender, $zweck, 'claude-haiku-5-5', 1, 1, new \DateTimeImmutable('2026-12-15 09:00:00', new \DateTimeZone('Europe/Berlin'))));
        $this->em()->flush();
    }

    private function textRoh(Sichtung $treffer): string
    {
        $text = self::getContainer()->get(Connection::class)->fetchOne('SELECT text FROM anschreiben WHERE sichtung_id = :id', ['id' => $treffer->getId()]);
        self::assertIsString($text);

        return $text;
    }

    private function token(Crawler $crawler, string $formular): string
    {
        return (string) $crawler->filter('form.'.('anschreiben-speichern' === $formular ? 'anschreiben-formular' : $formular).' input[name="_token"]')->attr('value');
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
