<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Anschreiben;
use App\Entity\Ansprechpartner;
use App\Entity\Jobsuchender;
use App\Entity\Kandidatenprofil;
use App\Entity\KiFunktion;
use App\Entity\LlmKeyHerkunft;
use App\Entity\LlmVerbrauch;
use App\Entity\LlmZweck;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Message\AnschreibenEntwerfen;
use App\Message\AnschreibenUeberarbeiten;
use App\MessageHandler\AnschreibenEntwerfenMessageHandler;
use App\MessageHandler\AnschreibenUeberarbeitenMessageHandler;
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
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/**
 * Anschreiben per KI entwerfen (Konzept § 4.11, #215) und per Anweisung überarbeiten (#216): Knopf in der
 * Detailansicht, Entwurf im Worker mit `prompts/anschreiben.md` und LLM_MODELL_ANSCHREIBEN, frei bearbeitbar und
 * verschlüsselt gespeichert, „Neu entwerfen“ mit Rückfrage, „Ändere so: …“ mit `prompts/anschreiben-ueberarbeiten.md` und „Rückgängig“, eigenes Tageslimit und nur
 * mit eigenem API-Key. Das LLM ist eine Attrappe, ohne Netz.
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
        self::assertStringContainsString('letzter KI-Schritt', $crawler->filter('.anschreiben-stand')->text(), 'der letzte KI-Schritt bleibt vermerkt');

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
        self::assertStringNotContainsString('KI-Schritt', $crawler->filter('.anschreiben-stand')->text());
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
        self::assertStringContainsString('Heute noch 1 von 1 Calls für Entwürfe und Überarbeitungen', $crawler->filter('#anschreiben .anschreiben-entwerfen')->text());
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
        yield 'KI-Freigabe ohne Anschreiben' => ['nur-freigabe', Anschreibenverwaltung::NICHT_FREIGEGEBEN];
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
     * Anschreiben über die KI-Freigabe (#288): ohne eigenen Key über den Key des Admins, mit dem Tageslimit für
     * Anschreiben der Freigabe, Entwerfen und Überarbeiten.
     */
    public function testUeberDieKiFreigabeLaufenEntwurfUndUeberarbeitungUeberDenKeyDesAdminsMitDessenTageslimit(): void
    {
        $this->llmEinsetzen(tageslimitAnschreiben: 20);
        $anna = $this->anmelden('anna@example.org', apiKey: false);
        $admin = $this->adminMitKey();
        $this->kiFreigabeAnlegen($anna, $admin, funktionen: [KiFunktion::Anschreiben], tageslimitAnschreiben: 2);
        $treffer = $this->trefferAnlegen($anna, 'PHP-Entwickler');

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        $entwerfen = $crawler->filter('#anschreiben form.anschreiben-entwerfen')->text();
        self::assertStringContainsString('über das Anthropic-Konto des Betreibers', $entwerfen);
        self::assertStringContainsString('Heute noch 2 von 2 Calls für Entwürfe und Überarbeitungen', $entwerfen, 'das Tageslimit des Wegs über die Freigabe');

        $this->entwurfSchreiben($treffer);
        $this->anbieter->daten = ['anschreiben' => 'Kürzer.'];
        $this->ueberarbeitenLassen($treffer, 'kürzer');

        self::assertSame([self::TEST_API_KEY, self::TEST_API_KEY], $this->anbieter->apiKeys, 'der Key des Admins');
        $verbrauch = $this->em()->getRepository(LlmVerbrauch::class)->findBy([], ['id' => 'ASC']);
        self::assertSame([LlmZweck::Anschreiben, LlmZweck::Ueberarbeiten], array_map(static fn (LlmVerbrauch $v): LlmZweck => $v->getZweck(), $verbrauch));
        self::assertSame([LlmKeyHerkunft::Admin, LlmKeyHerkunft::Admin], array_map(static fn (LlmVerbrauch $v): LlmKeyHerkunft => $v->getKeyHerkunft(), $verbrauch));

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertSame('Kürzer.', $crawler->filter('textarea#anschreiben_text')->text(null, false));
        $hinweis = $crawler->filter('#anschreiben-gesperrt')->text();
        self::assertStringContainsString('Tageslimit für Anschreiben über den Betreiber (2 pro Tag) ist heute erreicht', $hinweis);
        self::assertStringNotContainsString('erhöhst', $hinweis, 'über die Freigabe lässt es sich nicht erhöhen');
    }

    public function testWartenAnschreibenAufDieZustimmungIstDerKnopfAusMitHinweis(): void
    {
        $this->llmEinsetzen();
        $anna = $this->anmelden('anna@example.org', apiKey: false);
        $this->kiFreigabeAnlegen($anna, $this->adminMitKey(), zugestimmtAm: null, funktionen: [KiFunktion::Anschreiben]);
        $treffer = $this->trefferAnlegen($anna, 'PHP-Entwickler');

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertNotNull($crawler->filter('#anschreiben .anschreiben-entwerfen button')->attr('disabled'));
        self::assertStringContainsString('warten auf deine Zustimmung', $crawler->filter('#anschreiben-gesperrt')->text());
        $this->postAmKnopfVorbei($treffer);
        self::assertSame([], $this->anbieter->anfragen);
    }

    /**
     * Fehlt dem Betreiber das Guthaben, soll der Jobsuchende nichts aufladen (#288). Wie in #285 fragt der nächste
     * Versuch trotzdem an; der Text bleibt bei jedem Fehler unverändert.
     */
    public function testIstDasGuthabenDesBetreibersAufgebrauchtSagtEsDieMeldungUndDerTextBleibt(): void
    {
        $this->llmEinsetzen();
        $anna = $this->anmelden('anna@example.org', apiKey: false);
        $this->kiFreigabeAnlegen($anna, $this->adminMitKey(), funktionen: [KiFunktion::Anschreiben]);
        $treffer = $this->trefferAnlegen($anna, 'PHP-Entwickler');
        $this->entwurfSchreiben($treffer);
        $this->anbieter->fehler = new LlmFehler(LlmFehlergrund::GuthabenAufgebraucht, 'HTTP 400 invalid_request_error – Your credit balance is too low');

        $this->ueberarbeitenLassen($treffer, 'kürzer');
        $this->entwurfSchreiben($treffer, ersetzen: true);

        self::assertCount(3, $this->anbieter->anfragen, 'trotz Pause ein Call');
        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        $meldung = $crawler->filter('#anschreiben .anschreiben-fehler')->text();
        self::assertStringContainsString(Anschreibenverwaltung::GUTHABEN_BETREIBER, $meldung);
        self::assertStringNotContainsString('Lade', $meldung);
        self::assertStringNotContainsString('Claude Console', $meldung);
        self::assertSame(self::ENTWURF, $crawler->filter('textarea#anschreiben_text')->text(null, false), 'der Text bleibt');
        self::assertCount(0, $crawler->filter('#anschreiben-gesperrt'), 'nicht gesperrt');
    }

    public function testWeistAnthropicDenKeyDesBetreibersAbRuhtDieFreigabeUndDerTextBleibt(): void
    {
        $this->llmEinsetzen();
        $anna = $this->anmelden('anna@example.org', apiKey: false);
        $admin = $this->adminMitKey();
        $this->kiFreigabeAnlegen($anna, $admin, funktionen: [KiFunktion::Anschreiben]);
        $treffer = $this->trefferAnlegen($anna, 'PHP-Entwickler');
        $this->entwurfSchreiben($treffer);
        $this->anbieter->fehler = new LlmFehler(LlmFehlergrund::Zugang, 'HTTP 401 authentication_error');

        $this->ueberarbeitenLassen($treffer, 'kürzer');

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        $meldung = $crawler->filter('#anschreiben .anschreiben-fehler')->text();
        self::assertStringContainsString('API-Key des Betreibers', $meldung);
        self::assertStringNotContainsString('deinen API-Key', $meldung);
        self::assertSame(self::ENTWURF, $crawler->filter('textarea#anschreiben_text')->text(null, false), 'der Text bleibt');
        self::assertStringContainsString('KI über den Betreiber ruht', $crawler->filter('#anschreiben-gesperrt')->text());
        self::assertNotNull($this->em()->find(Jobsuchender::class, $admin->getId())?->getApiKeyUngueltigSeit());
    }

    public function testMitEigenemKeyGiltTrotzFreigabeDasEigeneTageslimitFuerAnschreiben(): void
    {
        $this->llmEinsetzen(tageslimitAnschreiben: 7);
        $anna = $this->anmelden('anna@example.org');
        $this->kiFreigabeAnlegen($anna, $this->adminMitKey(), funktionen: [KiFunktion::Anschreiben], tageslimitAnschreiben: 2);
        $treffer = $this->trefferAnlegen($anna, 'PHP-Entwickler');

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        $entwerfen = $crawler->filter('#anschreiben form.anschreiben-entwerfen')->text();
        self::assertStringContainsString('Heute noch 7 von 7', $entwerfen);
        self::assertStringContainsString('über deinen API-Key', $entwerfen);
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

    public function testUeberarbeitenSchicktDenAktuellenTextUndDieAnweisungUndErsetztDenText(): void
    {
        $this->llmEinsetzen();
        $anna = $this->anmelden('anna@example.org', musteranschreiben: 'Liebe Leute, ich schreibe gern locker.');
        $treffer = $this->trefferAnlegen($anna, 'PHP-Entwickler (m/w/d)', 'Wir suchen Symfony-Erfahrung.');
        $this->ansprechpartnerAnlegen($treffer, 'Petra Personal', 'Teamleitung Recruiting', 'petra.personal@example.org');
        $this->entwurfSchreiben($treffer);

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        $feld = $crawler->filter('#anschreiben textarea#anschreiben_anweisung');
        self::assertCount(1, $feld, 'Feld „Ändere so: …“ unter dem Anschreiben');
        self::assertSame('1000', $feld->attr('maxlength'));
        // Enter in einem einzeiligen Feld würde den ersten Submit-Knopf auslösen, also „Anschreiben speichern“, und die
        // Anweisung verwerfen. Im Formular gibt es deshalb kein Eingabefeld mit impliziter Übermittlung: In der Textarea
        // macht Enter nur einen Zeilenumbruch.
        self::assertCount(0, $crawler->filter('#anschreiben form.anschreiben-formular input:not([type="hidden"])'), 'kein Feld, in dem Enter „Anschreiben speichern“ auslöst');
        self::assertStringContainsString('Ändere so:', $crawler->filter('#anschreiben label[for="anschreiben_anweisung"]')->text());
        self::assertCount(0, $crawler->filter('#anschreiben form.anschreiben-rueckgaengig'), 'ohne vorige Fassung kein „Rückgängig“');

        // Von Hand bearbeitet, aber nicht gespeichert: Der Call bekommt den Text aus dem Feld
        $this->client->submit($crawler->filter('#anschreiben form.anschreiben-formular')->selectButton('Überarbeiten')->form(), [
            'text' => "Mein von Hand bearbeiteter Text.\r\nMit freundlichen Grüßen",
            'anweisung' => '  kürzer und förmlicher, betone Projekt X  ',
        ]);

        self::assertResponseRedirects('/treffer/'.$treffer->getId().'#anschreiben', 303);
        $nachrichten = $this->asyncNachrichten(AnschreibenUeberarbeiten::class);
        self::assertCount(1, $nachrichten, 'eine Message an den Worker');
        self::assertSame([], $this->asyncNachrichten(AnschreibenEntwerfen::class));
        self::assertCount(1, $this->anbieter->anfragen, 'überarbeitet wird erst im Worker');
        $transport = self::getContainer()->get(Connection::class)->fetchOne('SELECT string_agg(body, \'\') FROM messenger_messages');
        self::assertIsString($transport);
        self::assertStringNotContainsString('Projekt X', $transport, 'die Anweisung steht nur verschlüsselt im Transport');
        self::assertStringNotContainsString('Projekt X', json_encode((array) $nachrichten[0], \JSON_THROW_ON_ERROR));
        // Entscheidung des PO vom 17.12.2026 (Option B): Die Message trägt nur IDs, die Anweisung liegt verschlüsselt am
        // Anschreiben, bis der Worker sie verarbeitet hat
        self::assertSame(['sichtungId', 'angefordertAm'], array_keys(get_object_vars($nachrichten[0])), 'die Message trägt nur IDs');
        $anweisungRoh = $this->anweisungRoh($treffer);
        self::assertIsString($anweisungRoh, 'die Anweisung liegt am Anschreiben');
        self::assertStringNotContainsString('Projekt X', $anweisungRoh, 'nur verschlüsselt');
        self::assertStringNotContainsString('von Hand bearbeiteter', $this->textRoh($treffer), 'der Text ist verschlüsselt gespeichert');

        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('wird überarbeitet', $crawler->filter('.hinweis.erfolg')->text());
        self::assertCount(1, $crawler->filter('#anschreiben .anschreiben-wird-entworfen'));
        self::assertSame("Mein von Hand bearbeiteter Text.\nMit freundlichen Grüßen", $crawler->filter('textarea#anschreiben_text')->text(null, false));

        $this->anbieter->daten = ['anschreiben' => 'Kurz und förmlich, mit Projekt X.'];
        self::getContainer()->get(AnschreibenUeberarbeitenMessageHandler::class)($nachrichten[0]);

        self::assertCount(2, $this->anbieter->anfragen);
        self::assertNull($this->anweisungRoh($treffer), 'nach der Überarbeitung ist die Anweisung gelöscht');
        $anfrage = $this->anbieter->anfragen[1];
        self::assertSame(LlmZweck::Ueberarbeiten, $anfrage->zweck);
        self::assertSame('claude-sonnet-5-5', $anfrage->modell, 'gleiches Modell wie der Entwurf');
        self::assertStringContainsString('überarbeitest', $anfrage->systemprompt, 'eigener Prompt prompts/anschreiben-ueberarbeiten.md');
        self::assertStringContainsString("<anschreiben>\nMein von Hand bearbeiteter Text.\nMit freundlichen Grüßen\n</anschreiben>", $anfrage->eingabe);
        self::assertStringContainsString("<anweisung>\nkürzer und förmlicher, betone Projekt X\n</anweisung>", $anfrage->eingabe);
        self::assertStringContainsString('Erika Musterfrau, PHP seit 2015', $anfrage->eingabe);
        self::assertStringContainsString('Liebe Leute, ich schreibe gern locker.', $anfrage->eingabe);
        self::assertStringContainsString('Wir suchen Symfony-Erfahrung.', $anfrage->eingabe);
        self::assertStringNotContainsString('Petra Personal', $anfrage->eingabe, 'die Ansprechpartner gehen nur beim Entwurf an das LLM');
        self::assertSame([self::TEST_API_KEY, self::TEST_API_KEY], $this->anbieter->apiKeys);

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertSame('Kurz und förmlich, mit Projekt X.', $crawler->filter('textarea#anschreiben_text')->text(null, false));
        self::assertStringContainsString('letzter KI-Schritt (Entwurf oder Überarbeitung) am 15.12.2026', $crawler->filter('#anschreiben .anschreiben-stand')->text());

        $verbrauch = $this->em()->getRepository(LlmVerbrauch::class)->findBy([], ['id' => 'ASC']);
        self::assertCount(2, $verbrauch);
        self::assertSame(LlmZweck::Ueberarbeiten, $verbrauch[1]->getZweck());
        self::assertSame('claude-sonnet-5-5', $verbrauch[1]->getModell());

        $vorige = self::getContainer()->get(Connection::class)->fetchOne('SELECT vorige_fassung FROM anschreiben WHERE sichtung_id = :id', ['id' => $treffer->getId()]);
        self::assertIsString($vorige);
        self::assertStringNotContainsString('von Hand bearbeiteter', $vorige, 'die vorige Fassung steht nur verschlüsselt in der Datenbank');
    }

    public function testRueckgaengigStelltDieVorigeFassungWiederHer(): void
    {
        $this->llmEinsetzen();
        $anna = $this->anmelden('anna@example.org');
        $treffer = $this->trefferAnlegen($anna, 'PHP-Entwickler');
        $this->entwurfSchreiben($treffer);
        $this->anbieter->daten = ['anschreiben' => 'Die überarbeitete Fassung.'];
        $this->ueberarbeitenLassen($treffer, 'kürzer');

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertSame('Die überarbeitete Fassung.', $crawler->filter('textarea#anschreiben_text')->text(null, false));
        $rueckgaengig = $crawler->filter('#anschreiben form.anschreiben-rueckgaengig');
        self::assertCount(1, $rueckgaengig);
        $this->client->submit($rueckgaengig->selectButton('Rückgängig')->form());

        self::assertResponseRedirects('/treffer/'.$treffer->getId().'#anschreiben', 303);
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('vorige Fassung', $crawler->filter('.hinweis.erfolg')->text());
        self::assertSame(self::ENTWURF, $crawler->filter('textarea#anschreiben_text')->text(null, false));
        self::assertCount(2, $this->em()->getRepository(LlmVerbrauch::class)->findAll(), 'Rückgängig macht keinen Call');

        // Die überarbeitete Fassung ist jetzt die vorige; ein zweites „Rückgängig“ holt sie zurück
        $this->client->submit($crawler->filter('#anschreiben form.anschreiben-rueckgaengig')->selectButton('Rückgängig')->form());
        $crawler = $this->client->followRedirect();
        self::assertSame('Die überarbeitete Fassung.', $crawler->filter('textarea#anschreiben_text')->text(null, false));

        // Speichern von Hand behält die vorige Fassung
        $this->client->submit($crawler->filter('#anschreiben form.anschreiben-formular')->selectButton('Anschreiben speichern')->form(), ['text' => 'Von Hand nachgebessert.']);
        $crawler = $this->client->followRedirect();
        $this->client->submit($crawler->filter('#anschreiben form.anschreiben-rueckgaengig')->selectButton('Rückgängig')->form());
        $crawler = $this->client->followRedirect();
        self::assertSame(self::ENTWURF, $crawler->filter('textarea#anschreiben_text')->text(null, false));

        // Neu entwerfen ersetzt den Text ohne vorige Fassung (wie bisher, mit Rückfrage)
        $this->anbieter->daten = ['anschreiben' => 'Ganz neuer Entwurf.'];
        $this->entwurfSchreiben($treffer, ersetzen: true);
        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertSame('Ganz neuer Entwurf.', $crawler->filter('textarea#anschreiben_text')->text(null, false));
        self::assertCount(0, $crawler->filter('#anschreiben form.anschreiben-rueckgaengig'));

        // Ohne vorige Fassung ändert ein POST nichts
        $this->client->request('POST', '/treffer/'.$treffer->getId().'/anschreiben/rueckgaengig', ['_token' => $this->token($crawler, 'anschreiben-speichern')]);
        self::assertResponseRedirects('/treffer/'.$treffer->getId().'#anschreiben', 303);
        $crawler = $this->client->followRedirect();
        self::assertSame('Ganz neuer Entwurf.', $crawler->filter('textarea#anschreiben_text')->text(null, false));
    }

    public function testLeerenUndSpeichernVerwirftAuchDieVorigeFassung(): void
    {
        // Entscheidung des PO vom 17.12.2026 (Option A): „leer“ heißt wirklich leer, auch die vorige Fassung ist weg
        $this->llmEinsetzen();
        $anna = $this->anmelden('anna@example.org');
        $treffer = $this->trefferAnlegen($anna, 'PHP-Entwickler');
        $this->entwurfSchreiben($treffer);
        $this->anbieter->daten = ['anschreiben' => 'Die überarbeitete Fassung.'];
        $this->ueberarbeitenLassen($treffer, 'kürzer');

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertCount(1, $crawler->filter('#anschreiben form.anschreiben-rueckgaengig'));
        $this->client->submit($crawler->filter('#anschreiben form.anschreiben-formular')->selectButton('Anschreiben speichern')->form(), ['text' => "  \r\n "]);
        $crawler = $this->client->followRedirect();

        self::assertSame('', $crawler->filter('textarea#anschreiben_text')->text(null, false));
        self::assertCount(0, $crawler->filter('#anschreiben form.anschreiben-rueckgaengig'), 'kein „Rückgängig“ mehr');
        $vorige = self::getContainer()->get(Connection::class)->fetchOne('SELECT vorige_fassung FROM anschreiben WHERE sichtung_id = :id', ['id' => $treffer->getId()]);
        self::assertNull($vorige, 'die vorige Fassung ist auch in der Datenbank gelöscht');

        // Ein POST am Knopf vorbei holt nichts zurück
        $this->client->request('POST', '/treffer/'.$treffer->getId().'/anschreiben/rueckgaengig', ['_token' => $this->token($crawler, 'anschreiben-speichern')]);
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('keine vorige Fassung', $crawler->filter('.hinweis.fehler')->text());
        self::assertSame('', $crawler->filter('textarea#anschreiben_text')->text(null, false));
    }

    public function testScheitertDasUeberarbeitenBleibenTextUndVorigeFassungUnveraendert(): void
    {
        $this->llmEinsetzen();
        $anna = $this->anmelden('anna@example.org');
        $treffer = $this->trefferAnlegen($anna, 'PHP-Entwickler');
        $this->entwurfSchreiben($treffer);

        $this->anbieter->fehler = new LlmFehler(LlmFehlergrund::Serverfehler, 'HTTP 529 overloaded_error');
        $this->ueberarbeitenLassen($treffer, 'kürzer');
        self::assertNull($this->anweisungRoh($treffer), 'auch nach einem gescheiterten Call ist die Anweisung gelöscht');
        $this->anbieter->fehler = null;
        $this->anbieter->daten = ['anschreiben' => ''];
        $this->ueberarbeitenLassen($treffer, 'förmlicher');
        self::assertNull($this->anweisungRoh($treffer), 'auch nach einer unbrauchbaren Antwort');

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertSame(self::ENTWURF, $crawler->filter('textarea#anschreiben_text')->text(null, false), 'der bisherige Text bleibt');
        self::assertStringContainsString('unbrauchbar', $crawler->filter('#anschreiben .anschreiben-fehler')->text());
        self::assertCount(0, $crawler->filter('#anschreiben form.anschreiben-rueckgaengig'), 'keine vorige Fassung');
        self::assertCount(3, $this->em()->getRepository(LlmVerbrauch::class)->findAll(), 'die gescheiterten Calls zählen');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function ungueltigeAnweisungen(): iterable
    {
        yield 'leer' => ['   ', 'Schreib in „Ändere so“'];
        yield 'zu lang' => [str_repeat('x', 1001), '1.000 Zeichen'];
        // Im Browser 1.001 Zeichen: Jeder Umbruch zählt dort als eins, kommt aber als \r\n an
        yield 'zu lang mit Umbrüchen' => [str_repeat(str_repeat('x', 90)."\r\n", 10).str_repeat('x', 91), '1.000 Zeichen'];
    }

    public function testEineMehrzeiligeAnweisungMitTausendZeichenImBrowserGehtDurch(): void
    {
        $this->llmEinsetzen();
        $anna = $this->anmelden('anna@example.org');
        $treffer = $this->trefferAnlegen($anna, 'PHP-Entwickler');
        $this->entwurfSchreiben($treffer);

        // Eine Textarea zählt für maxlength jeden Umbruch als ein Zeichen, schickt ihn aber als \r\n
        $zeile = str_repeat('x', 90);
        $anweisung = str_repeat($zeile."\r\n", 10).$zeile;
        self::assertSame(1000, mb_strlen(str_replace("\r\n", "\n", $anweisung)), 'im Browser genau 1.000 Zeichen');
        self::assertGreaterThan(1000, mb_strlen($anweisung));

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        $this->client->request('POST', '/treffer/'.$treffer->getId().'/anschreiben/ueberarbeiten', [
            '_token' => $this->token($crawler, 'anschreiben-speichern'),
            'text' => self::ENTWURF,
            'anweisung' => $anweisung,
        ]);

        $this->client->followRedirect();
        // Der versteckte Hinweis zur Dateigröße beim Hochladen (#217) zählt nicht
        self::assertSelectorNotExists('.hinweis.fehler:not([hidden])');
        self::assertCount(1, $this->asyncNachrichten(AnschreibenUeberarbeiten::class));
    }

    #[DataProvider('ungueltigeAnweisungen')]
    public function testEineLeereOderZuLangeAnweisungSchicktNichts(string $anweisung, string $meldung): void
    {
        $this->llmEinsetzen();
        $anna = $this->anmelden('anna@example.org');
        $treffer = $this->trefferAnlegen($anna, 'PHP-Entwickler');
        $this->entwurfSchreiben($treffer);

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        $this->client->request('POST', '/treffer/'.$treffer->getId().'/anschreiben/ueberarbeiten', [
            '_token' => $this->token($crawler, 'anschreiben-speichern'),
            'text' => self::ENTWURF,
            'anweisung' => $anweisung,
        ]);

        self::assertResponseRedirects('/treffer/'.$treffer->getId().'#anschreiben', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.fehler', $meldung);
        self::assertSame([], $this->asyncNachrichten(AnschreibenUeberarbeiten::class));
    }

    public function testOhneTextGibtEsNichtsZuUeberarbeiten(): void
    {
        $this->llmEinsetzen();
        $anna = $this->anmelden('anna@example.org');
        $treffer = $this->trefferAnlegen($anna, 'PHP-Entwickler');

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertCount(0, $crawler->filter('#anschreiben textarea#anschreiben_anweisung'), 'ohne Text kein „Ändere so“');
        $this->client->request('POST', '/treffer/'.$treffer->getId().'/anschreiben/ueberarbeiten', [
            '_token' => $this->token($crawler, 'anschreiben-speichern'),
            'text' => '  ',
            'anweisung' => 'kürzer',
        ]);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.fehler', 'kein Text');
        self::assertSame([], $this->asyncNachrichten(AnschreibenUeberarbeiten::class));
    }

    #[DataProvider('sperren')]
    public function testUeberarbeitenHatDieselbenSperrenWieDasEntwerfen(string $fall, string $hinweis): void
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
        // Ein von Hand geschriebener Text geht immer
        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        $this->client->submit($crawler->filter('#anschreiben form.anschreiben-formular')->form(), ['text' => 'Von Hand geschrieben.']);
        if ('loeschfrist' === $fall) {
            // Die Anfrage hat den EntityManager geleert; deshalb das Konto neu laden
            $anna = $this->em()->find(Jobsuchender::class, $anna->getId()) ?? throw new \LogicException();
            $anna->loeschungBeantragen(new \DateTimeImmutable('2026-12-15 09:00:00'));
            $this->em()->flush();
        }

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertResponseIsSuccessful();
        self::assertNotNull($crawler->filter('#anschreiben textarea#anschreiben_anweisung')->attr('disabled'));
        self::assertNotNull($crawler->filter('#anschreiben button.anschreiben-ueberarbeiten')->attr('disabled'));
        self::assertStringContainsString($hinweis, $crawler->filter('#anschreiben-gesperrt')->text());

        $this->ueberarbeitenAmKnopfVorbei($treffer, $crawler);
        self::assertSelectorTextContains('.hinweis.fehler', $hinweis);
        self::assertSame([], $this->anbieter->anfragen);
    }

    /**
     * Aufgebrauchtes Guthaben sperrt weder „Überarbeiten“ noch „Anschreiben entwerfen“ (#285): Der Text bleibt, die
     * Meldung nennt die Claude Console, und der nächste Versuch fragt sofort wieder bei Anthropic an.
     */
    public function testBeiAufgebrauchtemGuthabenBleibenUeberarbeitenUndEntwerfenMoeglich(): void
    {
        $this->llmEinsetzen();
        $anna = $this->anmelden('anna@example.org');
        $treffer = $this->trefferAnlegen($anna, 'PHP-Entwickler');
        $this->entwurfSchreiben($treffer);
        $this->anbieter->fehler = new LlmFehler(LlmFehlergrund::GuthabenAufgebraucht, 'HTTP 400 invalid_request_error – Your credit balance is too low');
        $this->ueberarbeitenLassen($treffer, 'kürzer');
        self::assertCount(2, $this->anbieter->anfragen);

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertResponseIsSuccessful();
        $meldung = $crawler->filter('#anschreiben .anschreiben-fehler')->text();
        self::assertStringContainsString(Anschreibenverwaltung::GUTHABEN_AUFGEBRAUCHT, $meldung);
        self::assertStringContainsString('Claude Console', $meldung);
        self::assertStringContainsString('gleich noch einmal', $meldung);
        self::assertStringNotContainsString('Morgen', $meldung);
        self::assertSame(self::ENTWURF, $crawler->filter('textarea#anschreiben_text')->text(null, false), 'der Text bleibt');
        self::assertNull($crawler->filter('#anschreiben textarea#anschreiben_anweisung')->attr('disabled'));
        self::assertNull($crawler->filter('#anschreiben button.anschreiben-ueberarbeiten')->attr('disabled'));
        self::assertCount(0, $crawler->filter('#anschreiben-gesperrt'));
        self::assertCount(1, $crawler->filter('#anschreiben a.anschreiben-neu-entwerfen'), '„Neu entwerfen“ ist da');

        // Lehnt Anthropic erneut ab, bleibt der Text, und die Meldung erscheint wieder
        $this->ueberarbeitenLassen($treffer, 'förmlicher');
        self::assertCount(3, $this->anbieter->anfragen, 'trotz Pause ein Call');
        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertStringContainsString(Anschreibenverwaltung::GUTHABEN_AUFGEBRAUCHT, $crawler->filter('#anschreiben .anschreiben-fehler')->text());
        self::assertSame(self::ENTWURF, $crawler->filter('textarea#anschreiben_text')->text(null, false));

        // Nach dem Aufladen klappt es sofort
        $this->anbieter->fehler = null;
        $this->anbieter->daten = ['anschreiben' => 'Kürzer.'];
        $this->ueberarbeitenLassen($treffer, 'kürzer');
        self::assertCount(4, $this->anbieter->anfragen);
        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertSame('Kürzer.', $crawler->filter('textarea#anschreiben_text')->text(null, false));
        self::assertCount(0, $crawler->filter('#anschreiben .anschreiben-fehler'));
    }

    /**
     * Auch ohne Text: „Anschreiben entwerfen“ ist bei aufgebrauchtem Guthaben nicht gesperrt und fragt trotz Pause an (#285).
     */
    public function testEntwerfenIstBeiAufgebrauchtemGuthabenNichtGesperrt(): void
    {
        $this->llmEinsetzen();
        $anna = $this->anmelden('anna@example.org');
        $treffer = $this->trefferAnlegen($anna, 'PHP-Entwickler');
        $this->anbieter->fehler = new LlmFehler(LlmFehlergrund::GuthabenAufgebraucht, 'HTTP 400 invalid_request_error – Your credit balance is too low');
        $this->entwurfSchreiben($treffer);

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertStringContainsString(Anschreibenverwaltung::GUTHABEN_AUFGEBRAUCHT, $crawler->filter('#anschreiben .anschreiben-fehler')->text());
        self::assertCount(0, $crawler->filter('#anschreiben-gesperrt'));
        self::assertCount(1, $crawler->filter('#anschreiben form.anschreiben-entwerfen button:not([disabled])'));

        $this->anbieter->fehler = null;
        $this->entwurfSchreiben($treffer);
        self::assertCount(2, $this->anbieter->anfragen);
        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertSame(self::ENTWURF, $crawler->filter('textarea#anschreiben_text')->text(null, false));
    }

    /**
     * Ohne LLM_KEY_SCHLUESSEL lässt sich wie beim Entwerfen (#215) auch nichts überarbeiten oder zurücknehmen: Es gibt
     * weder „Ändere so“ noch „Rückgängig“, und ein POST am Knopf vorbei schickt nichts an den Worker.
     */
    public function testOhneServerSchluesselLaesstSichNichtsUeberarbeitenUndNichtsZuruecknehmen(): void
    {
        self::getContainer()->set(ApiKeyVerschluesselung::class, new ApiKeyVerschluesselung(''));
        $this->llmEinsetzen();
        $anna = $this->anmelden('anna@example.org', apiKey: false, profil: false);
        $treffer = $this->trefferAnlegen($anna, 'PHP-Entwickler');
        // Ein Anschreiben mit voriger Fassung aus der Zeit, als der Schlüssel noch gesetzt war
        $frueher = new ApiKeyVerschluesselung($this->serverSchluesselDerTestumgebung());
        $am = new \DateTimeImmutable('2026-12-14 10:00:00');
        $anschreiben = new Anschreiben($treffer, $am);
        $anschreiben->textAendern($frueher->verschluesseln(self::ENTWURF), $am);
        $anschreiben->ueberarbeitungUebernehmen($frueher->verschluesseln('Die überarbeitete Fassung.'), 'claude-sonnet-5-5', 1, $am);
        $this->em()->persist($anschreiben);
        $this->em()->flush();

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('LLM_KEY_SCHLUESSEL', $crawler->filter('#anschreiben-gesperrt')->text());
        self::assertCount(0, $crawler->filter('#anschreiben textarea#anschreiben_anweisung'));
        self::assertCount(0, $crawler->filter('#anschreiben button.anschreiben-ueberarbeiten'));
        self::assertCount(0, $crawler->filter('#anschreiben form.anschreiben-rueckgaengig'));

        $token = $this->csrfToken('anschreiben-speichern-'.$treffer->getId());
        $this->client->request('POST', '/treffer/'.$treffer->getId().'/anschreiben/ueberarbeiten', ['_token' => $token, 'text' => 'Von Hand.', 'anweisung' => 'kürzer']);
        self::assertResponseRedirects('/treffer/'.$treffer->getId().'#anschreiben', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.fehler', 'LLM_KEY_SCHLUESSEL');
        self::assertSame([], $this->asyncNachrichten(AnschreibenUeberarbeiten::class), 'nichts an den Worker');

        $this->client->request('POST', '/treffer/'.$treffer->getId().'/anschreiben/rueckgaengig', ['_token' => $token]);
        self::assertResponseRedirects('/treffer/'.$treffer->getId().'#anschreiben', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.fehler', 'keine vorige Fassung');
        self::assertSame([], $this->anbieter->anfragen);
        $roh = self::getContainer()->get(Connection::class)->fetchAssociative('SELECT text, vorige_fassung FROM anschreiben WHERE sichtung_id = :id', ['id' => $treffer->getId()]);
        self::assertIsArray($roh);
        self::assertIsString($roh['vorige_fassung']);
        self::assertIsString($roh['text']);
        self::assertSame(self::ENTWURF, $frueher->entschluesseln($roh['vorige_fassung']), 'nichts getauscht');
        self::assertSame('Die überarbeitete Fassung.', $frueher->entschluesseln($roh['text']));
    }

    public function testUeberarbeitenZaehltInsTageslimitFuerAnschreiben(): void
    {
        $this->llmEinsetzen(tageslimitAnschreiben: 2);
        $anna = $this->anmelden('anna@example.org');
        $treffer = $this->trefferAnlegen($anna, 'PHP-Entwickler');
        $this->entwurfSchreiben($treffer);
        $this->anbieter->daten = ['anschreiben' => 'Die überarbeitete Fassung.'];
        $this->ueberarbeitenLassen($treffer, 'kürzer');

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertNotNull($crawler->filter('#anschreiben button.anschreiben-ueberarbeiten')->attr('disabled'));
        self::assertStringContainsString('Tageslimit für Anschreiben (2 pro Tag) ist heute erreicht', $crawler->filter('#anschreiben-gesperrt')->text());
        // Rückgängig ist kein Call und geht weiter
        self::assertCount(1, $crawler->filter('#anschreiben form.anschreiben-rueckgaengig button:not([disabled])'));

        $this->ueberarbeitenAmKnopfVorbei($treffer, $crawler);
        self::assertSelectorTextContains('.hinweis.fehler', 'Tageslimit für Anschreiben');
        self::assertCount(2, $this->anbieter->anfragen);
    }

    public function testWaehrendEinEntwurfOderEineUeberarbeitungLaeuftSindUeberarbeitenUndRueckgaengigAus(): void
    {
        $this->llmEinsetzen();
        $anna = $this->anmelden('anna@example.org');
        $treffer = $this->trefferAnlegen($anna, 'PHP-Entwickler');
        $this->entwurfSchreiben($treffer);
        $this->anbieter->daten = ['anschreiben' => 'Die überarbeitete Fassung.'];
        $this->ueberarbeitenLassen($treffer, 'kürzer');

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        $token = $this->token($crawler, 'anschreiben-speichern');
        $rueckgaengigToken = (string) $crawler->filter('#anschreiben form.anschreiben-rueckgaengig input[name="_token"]')->attr('value');
        $this->client->submit($crawler->filter('#anschreiben form.anschreiben-formular')->selectButton('Überarbeiten')->form(), ['anweisung' => 'förmlicher']);
        self::assertCount(1, $this->asyncNachrichten(AnschreibenUeberarbeiten::class));

        $crawler = $this->client->followRedirect();
        self::assertCount(0, $crawler->filter('#anschreiben button.anschreiben-ueberarbeiten:not([disabled])'));
        self::assertCount(0, $crawler->filter('#anschreiben form.anschreiben-rueckgaengig'));

        $this->client->request('POST', '/treffer/'.$treffer->getId().'/anschreiben/ueberarbeiten', ['_token' => $token, 'text' => 'x', 'anweisung' => 'noch kürzer']);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.fehler', Anschreibenverwaltung::ENTWURF_LAEUFT);
        self::assertSelectorTextContains('.hinweis.fehler', 'Entwurf oder Überarbeitung', 'der Hinweis nennt auch die Überarbeitung');
        $this->client->request('POST', '/treffer/'.$treffer->getId().'/anschreiben/rueckgaengig', ['_token' => $rueckgaengigToken]);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.fehler', Anschreibenverwaltung::ENTWURF_LAEUFT);
        $this->client->request('POST', '/treffer/'.$treffer->getId().'/anschreiben', ['_token' => $token, 'text' => 'Von Hand.']);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.fehler', 'Entwurf oder Überarbeitung', 'auch beim Speichern');
        self::assertCount(1, $this->asyncNachrichten(AnschreibenUeberarbeiten::class));
        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertSame('Die überarbeitete Fassung.', $crawler->filter('textarea#anschreiben_text')->text(null, false));
    }

    public function testEineUeberholteUeberarbeitungAendertNichts(): void
    {
        // Die Uhr in der Zeitzone von PHP, wie in testEinLiegengebliebenerEntwurfUeberschreibtKeinenSpaeterVonHandGespeichertenText
        self::mockTime(new \DateTimeImmutable(self::JETZT));
        $this->llmEinsetzen();
        $anna = $this->anmelden('anna@example.org');
        $treffer = $this->trefferAnlegen($anna, 'PHP-Entwickler');
        $this->entwurfSchreiben($treffer);
        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        $this->client->submit($crawler->filter('#anschreiben form.anschreiben-formular')->selectButton('Überarbeiten')->form(), ['anweisung' => 'kürzer']);
        $nachrichten = $this->asyncNachrichten(AnschreibenUeberarbeiten::class);
        self::assertCount(1, $nachrichten);

        // Der Jobsuchende speichert von Hand, bevor der Worker dran ist: Das verwirft die Überarbeitung
        $uhr = Clock::get();
        self::assertInstanceOf(MockClock::class, $uhr);
        $uhr->sleep((Anschreiben::ENTWURF_HOECHSTENS_MINUTEN + 1) * 60);
        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertNotNull($this->anweisungRoh($treffer));
        $this->client->submit($crawler->filter('#anschreiben form.anschreiben-formular')->selectButton('Anschreiben speichern')->form(), ['text' => 'Von Hand geschrieben.']);
        self::assertNull($this->anweisungRoh($treffer), 'Speichern von Hand verwirft die Überarbeitung samt Anweisung');

        self::getContainer()->get(AnschreibenUeberarbeitenMessageHandler::class)($nachrichten[0]);
        self::assertCount(1, $this->anbieter->anfragen, 'kein Call für die verworfene Überarbeitung');
        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertSame('Von Hand geschrieben.', $crawler->filter('textarea#anschreiben_text')->text(null, false));
    }

    public function testRueckgaengigVerwirftEineLiegengebliebeneUeberarbeitung(): void
    {
        self::mockTime(new \DateTimeImmutable(self::JETZT));
        $this->llmEinsetzen();
        $anna = $this->anmelden('anna@example.org');
        $treffer = $this->trefferAnlegen($anna, 'PHP-Entwickler');
        $this->entwurfSchreiben($treffer);
        $entwurf = $this->client->request('GET', '/treffer/'.$treffer->getId())->filter('textarea#anschreiben_text')->text(null, false);
        $this->anbieter->daten = ['anschreiben' => 'Die überarbeitete Fassung.'];
        $this->ueberarbeitenLassen($treffer, 'kürzer');

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        $this->client->submit($crawler->filter('#anschreiben form.anschreiben-formular')->selectButton('Überarbeiten')->form(), ['anweisung' => 'förmlicher']);
        $nachrichten = $this->asyncNachrichten(AnschreibenUeberarbeiten::class);
        self::assertCount(1, $nachrichten);
        $calls = \count($this->anbieter->anfragen);

        // Die zweite Überarbeitung bleibt liegen; danach zeigt die Seite „Rückgängig“ wieder an
        $uhr = Clock::get();
        self::assertInstanceOf(MockClock::class, $uhr);
        $uhr->sleep((Anschreiben::ENTWURF_HOECHSTENS_MINUTEN + 1) * 60);
        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertNotNull($this->anweisungRoh($treffer));
        $this->client->submit($crawler->filter('#anschreiben form.anschreiben-rueckgaengig')->selectButton('Rückgängig')->form());
        self::assertResponseRedirects('/treffer/'.$treffer->getId().'#anschreiben', 303);
        self::assertNull($this->anweisungRoh($treffer), '„Rückgängig“ verwirft die Überarbeitung samt Anweisung');

        // Die späte Message ersetzt den wiederhergestellten Text nicht mehr
        $this->anbieter->daten = ['anschreiben' => 'Die späte Überarbeitung.'];
        self::getContainer()->get(AnschreibenUeberarbeitenMessageHandler::class)($nachrichten[0]);
        self::assertCount($calls, $this->anbieter->anfragen, 'kein Call für die verworfene Überarbeitung');
        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertSame($entwurf, $crawler->filter('textarea#anschreiben_text')->text(null, false));

        // Die überarbeitete Fassung ist weiter die vorige und lässt sich zurückholen
        $this->client->submit($crawler->filter('#anschreiben form.anschreiben-rueckgaengig')->selectButton('Rückgängig')->form());
        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertSame('Die überarbeitete Fassung.', $crawler->filter('textarea#anschreiben_text')->text(null, false));
    }

    public function testEinNeuerEntwurfVerwirftEineLiegengebliebeneUeberarbeitungSamtAnweisung(): void
    {
        self::mockTime(new \DateTimeImmutable(self::JETZT));
        $this->llmEinsetzen();
        $anna = $this->anmelden('anna@example.org');
        $treffer = $this->trefferAnlegen($anna, 'PHP-Entwickler');
        $this->entwurfSchreiben($treffer);
        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        $this->client->submit($crawler->filter('#anschreiben form.anschreiben-formular')->selectButton('Überarbeiten')->form(), ['anweisung' => 'kürzer']);
        $ueberarbeiten = $this->asyncNachrichten(AnschreibenUeberarbeiten::class);
        self::assertCount(1, $ueberarbeiten);
        self::assertNotNull($this->anweisungRoh($treffer));

        // Die Überarbeitung bleibt liegen; der Jobsuchende entwirft neu
        $uhr = Clock::get();
        self::assertInstanceOf(MockClock::class, $uhr);
        $uhr->sleep((Anschreiben::ENTWURF_HOECHSTENS_MINUTEN + 1) * 60);
        $this->anbieter->daten = ['anschreiben' => 'Ganz neuer Entwurf.'];
        $rueckfrage = $this->client->request('GET', '/treffer/'.$treffer->getId().'/anschreiben/neu-entwerfen');
        $this->client->submit($rueckfrage->filter('#neu-entwerfen-bestaetigen')->form());
        self::assertNull($this->anweisungRoh($treffer), 'die neue Anforderung verwirft die Anweisung');

        // Die späte Überarbeitung macht keinen Call
        $calls = \count($this->anbieter->anfragen);
        self::getContainer()->get(AnschreibenUeberarbeitenMessageHandler::class)($ueberarbeiten[0]);
        self::assertCount($calls, $this->anbieter->anfragen);
        $entwerfen = $this->asyncNachrichten(AnschreibenEntwerfen::class);
        self::getContainer()->get(AnschreibenEntwerfenMessageHandler::class)($entwerfen[\count($entwerfen) - 1]);
        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertSame('Ganz neuer Entwurf.', $crawler->filter('textarea#anschreiben_text')->text(null, false));
        self::assertNull($this->anweisungRoh($treffer));
    }

    public function testUeberarbeitenUndRueckgaengigFremderTreffer404UndUngueltigesToken403(): void
    {
        $this->llmEinsetzen();
        $bert = $this->jobsuchendenAnlegen('bert@example.org');
        $fremder = $this->trefferAnlegen($bert, 'Fremde Stelle');
        $anna = $this->anmelden('anna@example.org');
        $treffer = $this->trefferAnlegen($anna, 'PHP-Entwickler');

        foreach (['/anschreiben/ueberarbeiten', '/anschreiben/rueckgaengig'] as $pfad) {
            $this->client->request('POST', '/treffer/'.$fremder->getId().$pfad, ['_token' => 'falsch', 'anweisung' => 'kürzer']);
            self::assertResponseStatusCodeSame(404, $pfad);
            $this->client->request('POST', '/treffer/'.$treffer->getId().$pfad, ['_token' => 'falsch', 'anweisung' => 'kürzer', 'text' => 'x']);
            self::assertResponseStatusCodeSame(403, $pfad);
        }
        self::assertSame([], $this->asyncNachrichten(AnschreibenUeberarbeiten::class));
    }

    /**
     * Fordert die Überarbeitung über die Seite an (mit dem Text, der im Feld steht) und lässt den Worker sie schreiben.
     */
    private function ueberarbeitenLassen(Sichtung $treffer, string $anweisung): void
    {
        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        $this->client->submit($crawler->filter('#anschreiben form.anschreiben-formular')->selectButton('Überarbeiten')->form(), ['anweisung' => $anweisung]);
        self::assertResponseRedirects('/treffer/'.$treffer->getId().'#anschreiben', 303);
        $nachrichten = $this->asyncNachrichten(AnschreibenUeberarbeiten::class);
        self::assertCount(1, $nachrichten);
        self::getContainer()->get(AnschreibenUeberarbeitenMessageHandler::class)($nachrichten[0]);
        self::getContainer()->get(Connection::class)->executeStatement('DELETE FROM messenger_messages');
        $uhr = Clock::get();
        self::assertInstanceOf(MockClock::class, $uhr);
        $uhr->sleep(1);
    }

    private function ueberarbeitenAmKnopfVorbei(Sichtung $treffer, Crawler $crawler): void
    {
        $this->client->request('POST', '/treffer/'.$treffer->getId().'/anschreiben/ueberarbeiten', [
            '_token' => $this->token($crawler, 'anschreiben-speichern'),
            'text' => $crawler->filter('textarea#anschreiben_text')->text(null, false),
            'anweisung' => 'kürzer',
        ]);
        self::assertResponseRedirects('/treffer/'.$treffer->getId().'#anschreiben', 303);
        self::assertSame([], $this->asyncNachrichten(AnschreibenUeberarbeiten::class), 'ein POST am Knopf vorbei schickt nichts an den Worker');
        $this->client->followRedirect();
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

    private function adminMitKey(): Jobsuchender
    {
        $admin = $this->jobsuchendenAnlegen('admin@example.org', istAdmin: true);
        $this->apiKeyHinterlegen($admin);

        return $admin;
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

    /**
     * Die Anweisung, wie sie in der Datenbank steht (verschlüsselt); null = keine.
     */
    private function anweisungRoh(Sichtung $treffer): ?string
    {
        $anweisung = self::getContainer()->get(Connection::class)->fetchOne('SELECT anweisung FROM anschreiben WHERE sichtung_id = :id', ['id' => $treffer->getId()]);
        self::assertTrue(null === $anweisung || \is_string($anweisung));

        return $anweisung;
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

    private function serverSchluesselDerTestumgebung(): string
    {
        $schluessel = $_SERVER['LLM_KEY_SCHLUESSEL'] ?? $_ENV['LLM_KEY_SCHLUESSEL'] ?? null;
        self::assertIsString($schluessel);

        return $schluessel;
    }

    /**
     * Ein gültiges CSRF-Token der Sitzung des Test-Clients, auch für Formulare, die die Seite nicht ausgibt: erzeugt
     * mit dem Token-Manager auf der Session der letzten Anfrage (wie in KiFreigabeControllerTest).
     */
    private function csrfToken(string $id): string
    {
        $session = $this->client->getRequest()->getSession();
        $anfrage = new Request();
        $anfrage->setSession($session);
        $stapel = self::getContainer()->get(RequestStack::class);
        $stapel->push($anfrage);
        try {
            $tokenManager = self::getContainer()->get('security.csrf.token_manager');
            self::assertInstanceOf(CsrfTokenManagerInterface::class, $tokenManager);
            $token = $tokenManager->getToken($id)->getValue();
        } finally {
            $stapel->pop();
        }
        $session->save();

        return $token;
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
