<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\AboSchluessel;
use App\Entity\AnschreibenUeber;
use App\Entity\Anzeige;
use App\Entity\Bewerbungsstand;
use App\Entity\Jobsuchender;
use App\Entity\LlmVerbrauch;
use App\Entity\LlmZweck;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Entity\StellenOrt;
use App\Message\AboAuftraegeErsetzen;
use App\Message\WebseiteAbrufen;
use App\Message\WebseitenwahlErsatz;
use App\MessageHandler\AboAuftraegeErsetzenMessageHandler;
use App\MessageHandler\WebseiteAbrufenMessageHandler;
use App\MessageHandler\WebseitenwahlErsatzMessageHandler;
use App\Service\Bewerbungsadresse\Abrufergebnis;
use App\Service\Bewerbungsadresse\Adressauswahl;
use App\Service\Bewerbungsadresse\Bewerbungsadressen;
use App\Service\Bewerbungsadresse\Bewerbungsadresssuche;
use App\Service\Bewerbungsadresse\LlmWebseitenwahl;
use App\Service\Bewerbungsadresse\Originalanzeige;
use App\Service\Bewerbungsadresse\Originalanzeigenablage;
use App\Service\Bewerbungsadresse\Textlesung;
use App\Service\Bewerbungsadresse\Textlesungsablage;
use App\Service\Bewerbungsadresse\Webseitenablage;
use App\Service\Bewerbungsadresse\Webseitenstand;
use App\Service\Bewerbungsadresse\Webseitensuche;
use App\Service\Bewerbungsadresse\Webseitensuchen;
use App\Service\Llm\Llm;
use App\Service\Llm\Prompts;
use App\Service\Sichtung\Sichtungsergebnis;
use App\Service\StelleHinzufuegen\AbgerufeneSeite;
use App\Service\StelleHinzufuegen\Seitenabruf;
use App\Service\StelleHinzufuegen\SeitenabrufFehlgeschlagen;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\LlmAnbieterAttrappe;
use App\Tests\LlmBauen;
use App\Tests\SeitenabrufAttrappe;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;

/**
 * Die Bewerbungsadresse auf der Webseite der Firma (#327, Konzept § 4.12): wann gesucht wird, was der Suchauftrag an
 * das Claude-Abo enthält, Abruf durch den Jobfinder, Auswahl durch die KI, Weg über den API-Key ohne Websuche (F6),
 * Ersatz nach 4 Stunden, höchstens einmal je Anzeige und höchstens 20 wartende je Konto; Detailansicht und Zählung. LLM
 * und Seitenabruf sind Attrappen, ohne Netz.
 */
final class WebseitensucheTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use JobsuchendeAnlegen;
    use LlmBauen;
    use TestzustandZuruecksetzen;

    private const string JETZT = '2026-12-31 10:00:00';
    /** Kein Link und keine Adresse zum Bewerben, nur eine Adresse für Rückfragen: Ihre Domain ist der einzige Hinweis */
    private const string TEXT = "Wir suchen einen PHP-Entwickler (m/w/d) in Musterstadt.\n\nFragen zur Stelle beantwortet gern personal@muster-gmbh.example.";
    private const string START = 'https://www.muster-gmbh.example/';
    private const string KARRIERE = 'https://www.muster-gmbh.example/karriere';
    private const string MAILDOMAIN = 'https://muster-gmbh.example/';
    private const array WAHL = ['bewerbungsadresse' => 'bewerbung@muster-gmbh.example', 'begruendung' => 'Die Karriereseite bittet um Bewerbungen dorthin.'];

    private KernelBrowser $client;
    private LlmAnbieterAttrappe $anbieter;
    private SeitenabrufAttrappe $seiten;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        self::mockTime(new \DateTimeImmutable(self::JETZT, new \DateTimeZone('Europe/Berlin')));
        $this->anbieter = new LlmAnbieterAttrappe(daten: self::WAHL);
        self::getContainer()->set(Llm::class, $this->llmBauen($this->anbieter));
        $this->seiten = new SeitenabrufAttrappe();
        $this->seiten->fehler = SeitenabrufFehlgeschlagen::httpStatus(404);
        foreach ([self::START, self::MAILDOMAIN] as $start) {
            $this->seiten->proUrl[$start.'robots.txt'] = SeitenabrufFehlgeschlagen::httpStatus(404);
            $this->seiten->proUrl[$start] = new AbgerufeneSeite('<h1>Willkommen bei der Muster GmbH</h1><a href="/karriere">Karriere</a>', 'text/html', 'utf-8');
        }
        $this->seiten->proUrl[self::MAILDOMAIN.'karriere'] = new AbgerufeneSeite('<p>Bewerbungen bitte an bewerbung@muster-gmbh.example senden.</p>', 'text/html', 'utf-8');
        $this->seiten->proUrl[self::KARRIERE] = new AbgerufeneSeite('<p>Bewerbungen bitte an bewerbung@muster-gmbh.example senden.</p>', 'text/html', 'utf-8');
        self::getContainer()->set(Seitenabruf::class, $this->seiten);
    }

    public function testUeberDasAboSuchtDieAufgabeDieWebseiteDerJobfinderRuftSieAbUndDieKiWaehlt(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::Abo, apiKey: false);
        $schluessel = $this->schluesselAnlegen($anna);
        [$treffer, $anzeige] = $this->treffer($anna);

        self::assertSame(Webseitenstand::SucheOffen, $this->suchen($treffer)?->stand);
        self::assertSame([], $this->seiten->urls, 'noch nichts abgerufen');

        $auftrag = $this->einzigerAuftrag($schluessel);
        self::assertSame('webseite_suchen', $auftrag['art']);
        self::assertSame('Webseite der Firma suchen', $auftrag['bezeichnung']);
        self::assertSame(\sprintf('webseite-%d-20261231100000', $anzeige->getId()), $auftrag['id']);
        self::assertSame(LlmWebseitenwahl::schemaSuche(), $auftrag['schema']);
        self::assertSame(self::getContainer()->get(Prompts::class)->laden(LlmWebseitenwahl::PROMPT_SUCHE)->text, $auftrag['systemprompt']);
        self::assertSame(
            "<firma>Muster GmbH</firma>\n<ort>Musterstadt</ort>\n<links_aus_der_anzeige>\n[]\n</links_aus_der_anzeige>\n<maildomains_aus_der_anzeige>\n[\"muster-gmbh.example\"]\n</maildomains_aus_der_anzeige>",
            $auftrag['eingabe'],
            'nur Firmenname, Ort, Links und Mail-Domains aus der Anzeige, nichts vom Jobsuchenden',
        );

        $this->api('POST', '/api/abo/auftraege/'.$auftrag['id'], $schluessel, ['antwort' => ['links' => [self::START, 'https://www.stepstone.de/cmp/muster'], 'begruendung' => 'Die Webseite der Firma.']]);
        self::assertSame(['ergebnis' => 'uebernommen'], $this->jsonAntwort());
        $suche = $this->suche($anzeige);
        self::assertSame(Webseitenstand::AbrufOffen, $suche->stand);
        self::assertSame([self::START], $suche->links, 'Jobportale fallen weg');
        self::assertTrue($suche->mitWebsuche);

        $this->workerArbeitet();

        self::assertSame([self::START.'robots.txt', self::START, self::KARRIERE], $this->seiten->urls, 'der Jobfinder ruft selbst ab, mit robots.txt und der Karriereseite');
        $suche = $this->suche($anzeige);
        self::assertSame(Webseitenstand::Abgerufen, $suche->stand);
        self::assertTrue($suche->auswahl->istOffen(), 'die Auswahl wartet auf das Abo');
        $auswahl = $this->einzigerAuftrag($schluessel);
        self::assertSame('adresse_von_webseite', $auswahl['art']);
        self::assertIsString($auswahl['id']);
        self::assertMatchesRegularExpression(\sprintf('/^webseitenadresse-%d-20261231\\d{6}$/', $anzeige->getId()), $auswahl['id']);
        self::assertIsString($auswahl['eingabe']);
        self::assertStringContainsString('bewerbung@muster-gmbh.example', $auswahl['eingabe']);
        self::assertStringContainsString('karriere', $auswahl['eingabe'], 'mit der Seite');

        $this->api('POST', '/api/abo/auftraege/'.$auswahl['id'], $schluessel, ['antwort' => self::WAHL]);
        self::assertSame(['ergebnis' => 'uebernommen'], $this->jsonAntwort());

        self::assertSame('bewerbung@muster-gmbh.example', $this->erkannt($treffer));
        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertSame('bewerbung@muster-gmbh.example', $crawler->filter('#bewerbungsadresse-wirksam .bewerbungsadresse-adresse')->text());
        self::assertStringContainsString('erkannt auf der Webseite der Firma', $crawler->filter('#bewerbungsadresse-wirksam')->text());
        self::assertSame(self::KARRIERE, $crawler->filter('#bewerbungsadresse-webseite')->attr('href'));
        self::assertStringContainsString('am 31.12.2026', $crawler->filter('#bewerbungsadresse-wirksam')->text());
        self::assertStringContainsString('Begründung: Die Karriereseite bittet um Bewerbungen dorthin.', $crawler->filter('#webseitensuche')->text());

        $ausgabe = $this->zaehlung();
        self::assertMatchesRegularExpression('/von der Webseite der Firma\s+1\s/', $ausgabe);
        self::assertMatchesRegularExpression('/Bewerbungsadresse gewählt\s+1\s/', $ausgabe);
        self::assertStringNotContainsString('bewerbung@muster-gmbh.example', $ausgabe);

        $this->seiten->urls = [];
        self::assertSame(Webseitenstand::Abgerufen, $this->suchen($treffer)?->stand, 'höchstens einmal je Anzeige');
        self::assertSame([], $this->seiten->urls);
        $this->api('GET', '/api/abo/auftraege', $schluessel);
        self::assertSame(['auftraege' => []], $this->jsonAntwort());
        self::assertSame(0, $this->em()->getRepository(LlmVerbrauch::class)->count([]), 'das Abo zählt nicht im Verbrauch');
    }

    public function testUeberDenApiKeyOhneWebsucheNurMitDenHinweisenAusDerAnzeige(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::ApiKey);
        [$treffer, $anzeige] = $this->treffer($anna);

        $suche = $this->suchen($treffer);

        self::assertSame(Webseitenstand::AbrufOffen, $suche?->stand);
        self::assertSame([self::MAILDOMAIN], $suche->links, 'die Domain der Adresse aus der Anzeige');
        self::assertFalse($suche->mitWebsuche);
        $this->workerArbeitet();

        self::assertSame('bewerbung@muster-gmbh.example', $this->erkannt($treffer));
        self::assertCount(1, $this->anbieter->anfragen, 'nur die Auswahl, keine Websuche');
        self::assertSame(LlmZweck::BewerbungsadresseWebseite, $this->anbieter->anfragen[0]->zweck);
        $verbrauch = $this->em()->getRepository(LlmVerbrauch::class)->findAll();
        self::assertCount(1, $verbrauch);
        self::assertSame(LlmZweck::BewerbungsadresseWebseite, $verbrauch[0]->getZweck());
        self::assertSame(Webseitenstand::Abgerufen, $this->suche($anzeige)->stand);
    }

    /**
     * #363, Regel 6: Die Detailansicht nennt je Seite, wie der Abruf ausging, und die richtige Ursache, wenn keine Seite
     * gelesen wurde.
     */
    public function testDieDetailansichtNenntJeSeiteDenZustandUndDieUrsache(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::ApiKey);
        [$treffer] = $this->treffer($anna);
        $this->seiten->proUrl[self::MAILDOMAIN.'robots.txt'] = new AbgerufeneSeite("User-agent: *\nDisallow: /", 'text/plain', 'utf-8');

        $this->suchen($treffer);
        $this->workerArbeitet();

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertSame(['von der Firma nicht erlaubt'], $crawler->filter('#webseitensuche .webseite-zustand')->each(static fn ($knoten): string => $knoten->text()));
        self::assertStringContainsString('Die Firma erlaubt den Abruf ihrer Seiten nicht (robots.txt); gelesen wurde keine', $crawler->filter('#webseitensuche')->text());
        self::assertStringNotContainsString('Firmennamen', $crawler->filter('#webseitensuche')->text(), 'nicht der Firmenname als Ursache');
    }

    /**
     * #363, K4: Der Abruf im Worker bekommt die Orte der Stelle. Endet der Firmenname der Anzeige auf den Ort, genügt auf
     * der Seite der Name ohne Ort mit Rechtsform.
     */
    public function testFirmennameOhneOrtDerStelleZaehltImAbruf(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::ApiKey);
        [$treffer, $anzeige] = $this->treffer($anna, 'Muster GmbH München', ort: 'München');

        $this->suchen($treffer);
        $this->workerArbeitet();

        self::assertTrue($this->suche($anzeige)->firmaGenannt(), 'die Seiten nennen „Muster GmbH“, die Anzeige „Muster GmbH München“ mit Ort München');
        self::assertSame('bewerbung@muster-gmbh.example', $this->erkannt($treffer));
    }

    /**
     * #364, Regel 1: Der Abruf im Worker bekommt den Titel der Stelle. Auf einer Übersicht mit mehreren Stellen ruft er
     * so die Seite der passenden Stelle ab, nicht die einer anderen.
     */
    public function testDerAbrufBekommtDenTitelUndRuftDieSeiteDerStelleAb(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::ApiKey);
        [$treffer, $anzeige] = $this->treffer($anna);
        $this->seiten->proUrl[self::MAILDOMAIN.'karriere'] = new AbgerufeneSeite('<h1>Karriere bei der Muster GmbH</h1><ul>'
            .'<li><a href="/karriere/stellen/lagerist">Lagerist (m/w/d)</a></li>'
            .'<li><a href="/karriere/stellen/php-entwickler">PHP-Entwickler (m/w/d)</a></li></ul>', 'text/html', 'utf-8');
        $this->seiten->proUrl[self::MAILDOMAIN.'karriere/stellen/php-entwickler'] = new AbgerufeneSeite('<h1>PHP-Entwickler (m/w/d)</h1><p>Bewerbungen bitte an bewerbung@muster-gmbh.example senden.</p>', 'text/html', 'utf-8');

        $this->suchen($treffer);
        $this->workerArbeitet();

        self::assertContains(self::MAILDOMAIN.'karriere/stellen/php-entwickler', $this->seiten->urls, 'die Seite der Stelle „PHP-Entwickler (m/w/d)“');
        self::assertNotContains(self::MAILDOMAIN.'karriere/stellen/lagerist', $this->seiten->urls);
        self::assertSame(self::MAILDOMAIN.'karriere/stellen/php-entwickler', $this->suche($anzeige)->fundseiten['bewerbung@muster-gmbh.example'] ?? null);
    }

    public function testDieDetailansichtNenntSeitenMitKaumTextNichtLesbar(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::ApiKey);
        [$treffer] = $this->treffer($anna);

        $this->suchen($treffer);
        $this->workerArbeitet();

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertSame(['nicht lesbar', 'nicht lesbar'], $crawler->filter('#webseitensuche .webseite-zustand')->each(static fn ($knoten): string => $knoten->text()), 'beide Seiten der Attrappe haben unter 200 Zeichen');
    }

    public function testOhneHinweiseUndOhneAboKeineSeite(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::ApiKey);
        [$treffer] = $this->treffer($anna, text: 'Wir suchen einen PHP-Entwickler (m/w/d). Fragen an erika.muster@gmail.com.');

        self::assertSame(Webseitenstand::KeineSeite, $this->suchen($treffer)?->stand, 'Freemail ist kein Hinweis auf die Webseite');
        self::assertSame([], $this->seiten->urls);
        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertStringContainsString('nicht gefunden', $crawler->filter('#webseitensuche')->text());
    }

    public function testNichtGesuchtBeiEigenerAngabeAuchEntfernt(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::ApiKey);
        [$eigene] = $this->treffer($anna, 'Eigen GmbH');
        $sichtung = $this->em()->find(Sichtung::class, $eigene->getId()) ?? self::fail();
        self::getContainer()->get(Bewerbungsadressen::class)->entfernen($sichtung);

        self::assertNull($this->suchen($eigene), 'F7: eigene Angabe (auch entfernt) geht vor');
        self::assertSame([], $this->seiten->urls);
    }

    public function testNichtGesuchtWennDerTextEineAdresseNennt(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::ApiKey);
        [$imText] = $this->treffer($anna, 'Text GmbH', text: 'Bitte senden Sie Ihre Bewerbung an jobs@text-gmbh.example.');

        self::assertNull($this->suchen($imText), 'Adresse im Text');
        self::assertSame([], $this->seiten->urls);
    }

    public function testNieGesuchtWennDieAnzeigeMailAusschliesst(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::ApiKey);
        [$ausgeschlossen] = $this->treffer($anna, 'Portal GmbH', lesung: Adressauswahl::gewaehlt(null, 'Nur über das Portal.', true));

        self::assertNull($this->suchen($ausgeschlossen), 'E4: die Anzeige schließt Mail aus');
        self::assertSame([], $this->seiten->urls);
    }

    public function testNichtGesuchtSolangeDieKiDenTextNochLiest(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::ApiKey);
        [$liestNoch] = $this->treffer($anna, 'Liest GmbH', lesung: Adressauswahl::offen(1, new \DateTimeImmutable(self::JETZT)));

        self::assertNull($this->suchen($liestNoch), 'F1: die KI liest den Text noch');
        self::assertSame([], $this->seiten->urls);
    }

    public function testNurSolangeDieStelleAusgeschriebenIst(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::ApiKey);
        [$beendet, $anzeige] = $this->treffer($anna, 'Beendet GmbH');
        $stelle = $this->em()->find(Stelle::class, $anzeige->getStelle()->getId()) ?? self::fail();
        $stelle->alsNichtMehrAusgeschriebenMarkieren(new \DateTimeImmutable('2026-12-30 10:00:00'));
        $this->em()->flush();

        self::assertNull($this->suchen($beendet), 'E3: nur solange die Stelle ausgeschrieben ist');
        self::assertSame([], $this->seiten->urls);
    }

    /**
     * Kriterium 10 (F5): höchstens einmal je Anzeige, auch nach „nicht gefunden“ nicht erneut.
     */
    public function testHoechstensEinmalJeAnzeigeAuchNachNichtGefunden(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::ApiKey);
        [$gefunden] = $this->treffer($anna);
        self::assertSame(Webseitenstand::AbrufOffen, $this->suchen($gefunden)?->stand);
        $this->workerArbeitet();
        $this->seiten->urls = [];
        $anfragen = \count($this->anbieter->anfragen);

        self::assertSame(Webseitenstand::Abgerufen, $this->suchen($gefunden)?->stand);
        $this->workerArbeitet();
        self::assertSame([], $this->seiten->urls, 'nichts erneut abgerufen');
        self::assertCount($anfragen, $this->anbieter->anfragen, 'keine zweite Auswahl');

        [$nichtGefunden] = $this->treffer($anna, 'Leer GmbH', text: 'Wir suchen einen PHP-Entwickler (m/w/d).');
        $erste = $this->suchen($nichtGefunden);
        self::assertSame(Webseitenstand::KeineSeite, $erste?->stand);
        $erneut = $this->suchen($nichtGefunden) ?? self::fail('keine Suche');
        self::assertSame(Webseitenstand::KeineSeite, $erneut->stand, 'auch nach „nicht gefunden“ nicht erneut');
        self::assertSame([], $this->seiten->urls);
    }

    /**
     * Mangel 1 der Prüfung von PR #338: Nennt die Originalanzeige eine Bewerbungsadresse oder verlangt sie das Portal,
     * wird nicht gesucht und nichts abgerufen.
     */
    public function testNichtGesuchtWennDieOriginalanzeigeEineAdresseNennt(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::ApiKey);
        [$treffer, $anzeige] = $this->treffer($anna);
        $this->originalanzeigeSpeichern($anzeige, 'Bewerbungen bitte an jobs@muster-gmbh.example senden.');

        self::assertSame('jobs@muster-gmbh.example', $this->erkannt($treffer), 'Adresse aus der Originalanzeige');
        self::assertNull($this->suchen($treffer));
        self::assertNull($this->em()->find(Anzeige::class, $anzeige->getId())?->getWebseitensuche());
        self::assertSame([], $this->seiten->urls);
    }

    public function testNichtGesuchtWennDieOriginalanzeigeDasPortalVerlangt(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::ApiKey);
        [$treffer, $anzeige] = $this->treffer($anna);
        $this->originalanzeigeSpeichern($anzeige, 'Bitte bewerben Sie sich ausschließlich über unser Bewerberportal.');

        self::assertNull($this->suchen($treffer), 'E4: die Originalanzeige schließt Mail aus');
        self::assertNull($this->em()->find(Anzeige::class, $anzeige->getId())?->getWebseitensuche());
        self::assertSame([], $this->seiten->urls);
    }

    /**
     * Hinweis der Prüfung von PR #338: Passt der Treffer nicht mehr, wenn der Worker die Seiten abgerufen hat, wählt die
     * KI nicht (kein Call); die Auswahl bleibt offen, bis ein passender Treffer sie übernimmt.
     */
    public function testKeineAuswahlWennDerTrefferNachDemAbrufNichtMehrPasst(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::ApiKey);
        [$treffer, $anzeige] = $this->treffer($anna);
        self::assertSame(Webseitenstand::AbrufOffen, $this->suchen($treffer)?->stand);
        $sichtung = $this->em()->find(Sichtung::class, $treffer->getId()) ?? self::fail();
        $sichtung->standWechseln(Bewerbungsstand::Verworfen, new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();
        $this->em()->clear();

        $this->workerArbeitet();

        $suche = $this->suche($anzeige);
        self::assertSame(Webseitenstand::Abgerufen, $suche->stand);
        self::assertTrue($suche->auswahl->istOffen(), 'wartet auf einen passenden Treffer');
        self::assertSame([], $this->anbieter->anfragen, 'kein Call für einen Treffer, der nicht mehr passt');
    }

    public function testNurFuerPassendeTrefferImLaufDesAbrufs(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::ApiKey);
        [, $unterSchwelle] = $this->treffer($anna, 'Knapp GmbH', stand: Bewerbungsstand::Neu);
        [, $passend] = $this->treffer($anna, 'Muster GmbH', stand: Bewerbungsstand::Interessant);

        $tester = new CommandTester((new Application(self::$kernel ?? self::fail()))->find('app:originalanzeigen:abrufen'));
        $tester->execute([]);
        $this->em()->clear();

        self::assertNull($this->em()->find(Anzeige::class, $unterSchwelle->getId())?->getWebseitensuche(), 'neu ohne Score: kein passender Treffer');
        self::assertSame(Webseitenstand::AbrufOffen, $this->suche($passend)->stand, 'im Lauf nach der Originalanzeige');
    }

    public function testHoechstensZwanzigWartendeJeKonto(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::Abo, apiKey: false);
        for ($i = 1; $i <= Webseitensuchen::HOECHSTENS_WARTEND; ++$i) {
            [$treffer] = $this->treffer($anna, 'Firma '.$i.' GmbH');
            self::assertSame(Webseitenstand::SucheOffen, $this->suchen($treffer)?->stand);
        }
        [$einundzwanzig, $anzeige] = $this->treffer($anna, 'Firma 21 GmbH');

        self::assertNull($this->suchen($einundzwanzig));
        self::assertNull($this->em()->find(Anzeige::class, $anzeige->getId())?->getWebseitensuche(), 'wartet auf einen späteren Lauf');
    }

    public function testErsatzNachVierStundenOhneWebsucheUndAuswahlUeberDenApiKey(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::AboMitErsatz);
        $schluessel = $this->schluesselAnlegen($anna);
        [$treffer, $anzeige] = $this->treffer($anna);
        self::assertSame(Webseitenstand::SucheOffen, $this->suchen($treffer)?->stand);

        self::mockTime(new \DateTimeImmutable('2026-12-31 13:59:00', new \DateTimeZone('Europe/Berlin')));
        $this->ersetzenLaeuft();
        self::assertSame(Webseitenstand::SucheOffen, $this->suche($anzeige)->stand, 'vor 4 Stunden wartet sie auf das Abo');

        self::mockTime(new \DateTimeImmutable('2026-12-31 14:00:00', new \DateTimeZone('Europe/Berlin')));
        $this->ersetzenLaeuft();
        $suche = $this->suche($anzeige);
        self::assertSame(Webseitenstand::AbrufOffen, $suche->stand);
        self::assertSame([self::MAILDOMAIN], $suche->links, 'ohne Websuche, nur die Hinweise aus der Anzeige (F6)');
        self::assertFalse($suche->mitWebsuche);

        $this->workerArbeitet();
        self::assertSame('bewerbung@muster-gmbh.example', $this->erkannt($treffer), 'die Auswahl geht danach gleich über den eigenen Key');
        self::assertSame([LlmZweck::BewerbungsadresseWebseite], array_map(static fn ($anfrage) => $anfrage->zweck, $this->anbieter->anfragen));
        $this->api('GET', '/api/abo/auftraege', $schluessel);
        self::assertSame(['auftraege' => []], $this->jsonAntwort());
    }

    public function testEineVerwaisteSucheUebernimmtDerTrefferEinesAnderenKontos(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::Abo, apiKey: false);
        [$treffer, $anzeige] = $this->treffer($anna);
        self::assertSame(Webseitenstand::SucheOffen, $this->suchen($treffer)?->stand);
        $bert = $this->anmelden('bert@example.org', AnschreibenUeber::ApiKey);
        $stelle = $this->em()->find(Stelle::class, $anzeige->getStelle()->getId()) ?? self::fail();
        $this->weitererTreffer($bert, $stelle, Bewerbungsstand::Interessant);
        $sichtung = $this->em()->find(Sichtung::class, $treffer->getId()) ?? self::fail();
        $this->em()->remove($sichtung);
        $this->em()->flush();
        $this->em()->clear();

        $this->ersetzenLaeuft();

        $suche = $this->suche($anzeige);
        self::assertSame(Webseitenstand::AbrufOffen, $suche->stand, 'Bert übernimmt über seinen API-Key, ohne Websuche');
        self::assertFalse($suche->mitWebsuche);
    }

    /**
     * @return array{Sichtung, Anzeige}
     */
    private function treffer(Jobsuchender $jobsuchender, string $firma = 'Muster GmbH', string $text = self::TEXT, Bewerbungsstand $stand = Bewerbungsstand::Interessant, ?Adressauswahl $lesung = null, string $ort = 'Musterstadt'): array
    {
        $am = new \DateTimeImmutable('2026-12-01 10:00:00');
        $stelle = new Stelle($firma, 'PHP-Entwickler (m/w/d)', $am);
        $stelle->setBeschreibung($text, $am);
        $anzeige = new Anzeige($stelle, 'ba', 'ref-'.bin2hex(random_bytes(4)), $am);
        $anzeige->setRohdaten(['suche' => [], 'details' => ['stellenangebotsBeschreibung' => $text]]);
        $this->em()->persist($stelle);
        $this->em()->persist($anzeige);
        $this->em()->persist(new StellenOrt($stelle, $ort, '00000', null, null));
        // Die KI hat den Text schon gelesen und keine Adresse gefunden (#326), sofern nicht anders angegeben
        self::getContainer()->get(Textlesungsablage::class)->speichern($anzeige, new Textlesung(Textlesungsablage::pruefsumme($text), $lesung ?? Adressauswahl::gewaehlt(null, 'Keine Adresse zum Bewerben.')));
        $sichtung = $this->weitererTreffer($jobsuchender, $stelle, $stand);
        $this->em()->clear();

        return [$sichtung, $anzeige];
    }

    private function originalanzeigeSpeichern(Anzeige $anzeige, string $text): void
    {
        $frisch = $this->em()->find(Anzeige::class, $anzeige->getId()) ?? self::fail();
        $adressen = (new Bewerbungsadresssuche())->imText($text)->ausOriginalanzeige(null);
        self::getContainer()->get(Originalanzeigenablage::class)->speichern($frisch, new Originalanzeige('https://muster-gmbh.example/jobs/1', new \DateTimeImmutable('2026-12-30 10:00:00'), Abrufergebnis::Gelesen, $adressen));
        $this->em()->flush();
        $this->em()->clear();
    }

    private function weitererTreffer(Jobsuchender $jobsuchender, Stelle $stelle, Bewerbungsstand $stand): Sichtung
    {
        $verwaltet = $this->em()->find(Jobsuchender::class, $jobsuchender->getId()) ?? self::fail();
        $am = new \DateTimeImmutable('2026-12-01 10:00:00');
        $sichtung = new Sichtung($verwaltet, $stelle, $am);
        $sichtung->ergebnisUebernehmen(new Sichtungsergebnis([1], []), $am);
        $sichtung->standWechseln($stand, $am);
        // „Gemerkt“ allein passt seit #344 nur ab der Schwelle; passend ohne Score macht erst der Wunsch „Bewerben“
        if (Bewerbungsstand::Interessant === $stand) {
            $sichtung->bewerbenWuenschen($am);
        }
        $this->em()->persist($sichtung);
        $this->em()->flush();

        return $sichtung;
    }

    private function suchen(Sichtung $treffer): ?Webseitensuche
    {
        $this->em()->clear();
        $sichtung = $this->em()->find(Sichtung::class, $treffer->getId()) ?? self::fail();
        $suche = self::getContainer()->get(Webseitensuchen::class)->fuerTreffer($sichtung);
        $this->em()->flush();
        $this->em()->clear();

        return $suche;
    }

    private function suche(Anzeige $anzeige): Webseitensuche
    {
        $this->em()->clear();
        $frisch = $this->em()->find(Anzeige::class, $anzeige->getId()) ?? self::fail();

        return self::getContainer()->get(Webseitenablage::class)->lesen($frisch) ?? self::fail('keine Suche');
    }

    private function erkannt(Sichtung $treffer): ?string
    {
        $this->em()->clear();
        $sichtung = $this->em()->find(Sichtung::class, $treffer->getId()) ?? self::fail();

        return self::getContainer()->get(Bewerbungsadressen::class)->erkannt($sichtung)->bewerbungsadresse()?->adresse;
    }

    private function zaehlung(): string
    {
        $tester = new CommandTester((new Application(self::$kernel ?? self::fail()))->find('app:bewerbungsadressen:zaehlen'));
        $tester->execute([]);

        return $tester->getDisplay();
    }

    private function ersetzenLaeuft(): void
    {
        self::getContainer()->get(AboAuftraegeErsetzenMessageHandler::class)(new AboAuftraegeErsetzen());
        $this->em()->clear();
    }

    private function workerArbeitet(): void
    {
        $async = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(ListableReceiverInterface::class, $async);
        foreach ([...$async->all()] as $umschlag) {
            $nachricht = $umschlag->getMessage();
            if ($nachricht instanceof WebseiteAbrufen) {
                self::getContainer()->get(WebseiteAbrufenMessageHandler::class)($nachricht);
            } elseif ($nachricht instanceof WebseitenwahlErsatz) {
                self::getContainer()->get(WebseitenwahlErsatzMessageHandler::class)($nachricht);
            }
            $async->ack($umschlag);
        }
        $this->em()->clear();
    }

    /**
     * @return array<mixed>
     */
    private function einzigerAuftrag(string $schluessel): array
    {
        $this->api('GET', '/api/abo/auftraege', $schluessel);
        $auftraege = $this->jsonAntwort()['auftraege'] ?? null;
        self::assertIsArray($auftraege);
        self::assertCount(1, $auftraege);
        self::assertIsArray($auftraege[0]);

        return $auftraege[0];
    }

    /**
     * @param array<string, mixed>|null $koerper
     */
    private function api(string $methode, string $pfad, string $schluessel, ?array $koerper = null): void
    {
        $this->client->request($methode, $pfad, server: ['HTTP_AUTHORIZATION' => 'Bearer '.$schluessel, 'CONTENT_TYPE' => 'application/json'], content: null === $koerper ? null : json_encode($koerper, \JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<mixed>
     */
    private function jsonAntwort(): array
    {
        $daten = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($daten);

        return $daten;
    }

    private function anmelden(string $email, AnschreibenUeber $ueber, bool $apiKey = true): Jobsuchender
    {
        $jobsuchender = $this->jobsuchendenAnlegen($email);
        if ($apiKey) {
            $this->apiKeyHinterlegen($jobsuchender);
        }
        $verwaltet = $this->em()->find(Jobsuchender::class, $jobsuchender->getId()) ?? self::fail();
        $verwaltet->automatischBewerbenFreigeben(new \DateTimeImmutable('2026-12-29 09:00:00'));
        $verwaltet->anschreibenUeberAendern($ueber);
        $this->em()->flush();
        $this->client->loginUser($jobsuchender);

        return $jobsuchender;
    }

    private function schluesselAnlegen(Jobsuchender $jobsuchender): string
    {
        $klartext = 'jfabo_'.bin2hex(random_bytes(16));
        $verwaltet = $this->em()->find(Jobsuchender::class, $jobsuchender->getId()) ?? self::fail();
        $this->em()->persist(new AboSchluessel($verwaltet, AboSchluessel::hashFuer($klartext), new \DateTimeImmutable('2026-12-29 09:00:00')));
        $this->em()->flush();

        return $klartext;
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
