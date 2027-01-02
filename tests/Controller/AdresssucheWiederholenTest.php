<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\AboSchluessel;
use App\Entity\Anschreiben;
use App\Entity\AnschreibenUeber;
use App\Entity\Anzeige;
use App\Entity\AutomatischeBewerbung;
use App\Entity\AutomatischeBewerbungZustand;
use App\Entity\Bewerbungsstand;
use App\Entity\Jobsuchender;
use App\Entity\LlmZweck;
use App\Entity\Postfach;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Entity\StellenOrt;
use App\Entity\Versandmodus;
use App\Entity\Wartegrund;
use App\Message\AdresssucheErneut;
use App\Message\WebseiteAbrufen;
use App\MessageHandler\AdresssucheErneutMessageHandler;
use App\MessageHandler\WebseiteAbrufenMessageHandler;
use App\Service\AutomatischeBewerbung\AutomatischeBewerbungVersand;
use App\Service\AutomatischeBewerbung\Bewerbungsvorbereitung;
use App\Service\Bewerbungsadresse\Abrufergebnis;
use App\Service\Bewerbungsadresse\Adressauswahl;
use App\Service\Bewerbungsadresse\Adresseinordnung;
use App\Service\Bewerbungsadresse\Adressergebnis;
use App\Service\Bewerbungsadresse\Adressfund;
use App\Service\Bewerbungsadresse\Bewerbungsadressen;
use App\Service\Bewerbungsadresse\Fundort;
use App\Service\Bewerbungsadresse\Originalanzeige;
use App\Service\Bewerbungsadresse\Originalanzeigenablage;
use App\Service\Bewerbungsadresse\Originalanzeigenlauf;
use App\Service\Bewerbungsadresse\Textlesung;
use App\Service\Bewerbungsadresse\Textlesungsablage;
use App\Service\Bewerbungsadresse\Webseite;
use App\Service\Bewerbungsadresse\Webseitenablage;
use App\Service\Bewerbungsadresse\Webseitenstand;
use App\Service\Bewerbungsadresse\Webseitensuche;
use App\Service\Llm\ApiKeyVerschluesselung;
use App\Service\Llm\Llm;
use App\Service\Sichtung\Sichtungsergebnis;
use App\Service\StelleHinzufuegen\AbgerufeneSeite;
use App\Service\StelleHinzufuegen\Seitenabruf;
use App\Service\StelleHinzufuegen\SeitenabrufFehlgeschlagen;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\LlmAnbieterAttrappe;
use App\Tests\LlmBauen;
use App\Tests\SeitenabrufAttrappe;
use App\Tests\TestzustandZuruecksetzen;
use App\Tests\Webseitenfund;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;

/**
 * Erfolglose Adresssuchen wiederholen (#366, Konzept § 4.12): einmal nach dem Deployment (Regel 1), sparsam mit bekannten
 * Links (Regel 2), nach einem kurzen Ausfall (K6), der Knopf „Erneut suchen“ (Regel 4), das bisherige Ergebnis bleibt
 * sichtbar (Regel 6) und eine gefundene Adresse macht eine wartende Bewerbung versandfertig (Regel 7). LLM und
 * Seitenabruf sind Attrappen, ohne Netz.
 */
final class AdresssucheWiederholenTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use JobsuchendeAnlegen;
    use LlmBauen;
    use TestzustandZuruecksetzen;

    private const string JETZT = '2027-01-02 10:00:00';
    /** Kein Link und keine Adresse zum Bewerben, nur eine Adresse für Rückfragen: Ihre Domain ist der einzige Hinweis */
    private const string TEXT = "Wir suchen einen PHP-Entwickler (m/w/d) in Musterstadt.\n\nFragen zur Stelle beantwortet gern personal@muster-gmbh.example.";
    private const string START = 'https://www.muster-gmbh.example/';
    private const string KARRIERE = 'https://www.muster-gmbh.example/karriere';
    private const string MAILDOMAIN = 'https://muster-gmbh.example/';
    private const string LINK = 'https://muster-gmbh.example/jobs/4711';
    private const string KARRIERESEITE = '<p>Bewerbungen bitte an bewerbung@muster-gmbh.example senden.</p>';
    private const array WAHL = ['bewerbungsadresse' => 'bewerbung@muster-gmbh.example', 'begruendung' => 'Die Karriereseite bittet um Bewerbungen dorthin.'];
    private const string MAILTEXT = "Sehr geehrte Damen und Herren,\n\nhiermit bewerbe ich mich.";

    private KernelBrowser $client;
    private LlmAnbieterAttrappe $anbieter;
    private SeitenabrufAttrappe $seiten;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->uhr(self::JETZT);
        $this->anbieter = new LlmAnbieterAttrappe(daten: self::WAHL);
        self::getContainer()->set(Llm::class, $this->llmBauen($this->anbieter));
        $this->seiten = new SeitenabrufAttrappe();
        $this->seiten->fehler = SeitenabrufFehlgeschlagen::httpStatus(404);
        foreach ([self::START, self::MAILDOMAIN] as $start) {
            $this->seiten->proUrl[$start.'robots.txt'] = SeitenabrufFehlgeschlagen::httpStatus(404);
            $this->seiten->proUrl[$start] = new AbgerufeneSeite('<h1>Willkommen bei der Muster GmbH</h1><a href="/karriere">Karriere</a>', 'text/html', 'utf-8');
        }
        $this->seiten->proUrl[self::MAILDOMAIN.'karriere'] = new AbgerufeneSeite(self::KARRIERESEITE, 'text/html', 'utf-8');
        $this->seiten->proUrl[self::KARRIERE] = new AbgerufeneSeite(self::KARRIERESEITE, 'text/html', 'utf-8');
        self::getContainer()->set(Seitenabruf::class, $this->seiten);
    }

    /**
     * Regel 1: Eine vor dem Deployment abgeschlossene Suche ohne Bewerbungsadresse läuft genau einmal neu, ohne Befehl
     * (im Lauf alle 15 Minuten), auch wenn der Lauf mehrfach startet. „Webseite nicht gefunden“ löst über das Abo einen
     * neuen Suchauftrag aus (Regel 2).
     */
    public function testEineErfolgloseSucheVonVorDemDeploymentLaeuftGenauEinmalNeu(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::Abo, apiKey: false);
        $schluessel = $this->schluesselAnlegen($anna);
        [$treffer, $anzeige] = $this->treffer($anna);
        $this->alteSuche($anzeige, Webseitensuche::keineSeite(true, new \DateTimeImmutable('2026-12-31 10:00:00')));

        $this->lauf();
        $this->lauf();

        $suche = $this->suche($anzeige);
        self::assertSame(Webseitenstand::SucheOffen, $suche->stand);
        self::assertSame(Webseitenstand::KeineSeite, $suche->vorherige?->stand, 'das bisherige Ergebnis bleibt sichtbar');
        self::assertFalse($suche->einmalWiederholen);
        $auftrag = $this->einzigerAuftrag($schluessel);
        self::assertSame('webseite_suchen', $auftrag['art'], 'ein neuer Suchauftrag, auch nach zwei Läufen nur einer');

        $this->api('POST', '/api/abo/auftraege/'.$auftrag['id'], $schluessel, ['antwort' => ['links' => [self::START], 'begruendung' => 'Die Webseite der Firma.']]);
        $this->workerArbeitet();
        $auswahl = $this->einzigerAuftrag($schluessel);
        $this->api('POST', '/api/abo/auftraege/'.$auswahl['id'], $schluessel, ['antwort' => self::WAHL]);

        self::assertSame('bewerbung@muster-gmbh.example', $this->erkannt($treffer));
        $suche = $this->suche($anzeige);
        self::assertNull($suche->vorherige);

        $this->seiten->urls = [];
        $this->uhr('2027-01-03 10:00:00');
        $this->lauf();
        self::assertSame([], $this->seiten->urls, 'nicht noch einmal');
        $this->api('GET', '/api/abo/auftraege', $schluessel);
        self::assertSame(['auftraege' => []], $this->jsonAntwort());
    }

    public function testNichtBeiGefundenerAdresse(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::ApiKey);
        [$treffer, $anzeige] = $this->treffer($anna, link: self::LINK);
        $this->alteOriginalanzeige($anzeige);
        $this->alteSuche($anzeige, Webseitenfund::gewaehlt('bewerbung@muster-gmbh.example'));

        $this->lauf();

        $this->assertNichtWiederholt($anzeige);
        self::assertSame('bewerbung@muster-gmbh.example', $this->erkannt($treffer));
    }

    public function testNichtBeiEigenerAngabe(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::ApiKey);
        [$treffer, $anzeige] = $this->treffer($anna, link: self::LINK);
        $this->alteOriginalanzeige($anzeige);
        $this->alteSuche($anzeige, Webseitensuche::keineSeite(false, new \DateTimeImmutable('2026-12-31 10:00:00')));
        $sichtung = $this->em()->find(Sichtung::class, $treffer->getId()) ?? self::fail();
        $sichtung->bewerbungsadresseSetzen(self::getContainer()->get(ApiKeyVerschluesselung::class)->verschluesseln('ich@muster-gmbh.example'), new \DateTimeImmutable('2027-01-01'));
        $this->em()->flush();

        $this->lauf();

        $this->assertNichtWiederholt($anzeige);
    }

    public function testNichtWennDieAnzeigeMailAusschliesst(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::ApiKey);
        [, $anzeige] = $this->treffer($anna, lesung: Adressauswahl::gewaehlt(null, 'Nur über das Portal.', mailAusgeschlossen: true), link: self::LINK);
        $this->alteOriginalanzeige($anzeige);
        $this->alteSuche($anzeige, Webseitensuche::keineSeite(false, new \DateTimeImmutable('2026-12-31 10:00:00')));

        $this->lauf();

        $this->assertNichtWiederholt($anzeige);
    }

    public function testNichtNachEinemVerbotDurchDieRobotsTxt(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::Abo, apiKey: false);
        [, $anzeige] = $this->treffer($anna);
        $this->alteSuche($anzeige, self::abgerufen([new Webseite(self::START, Abrufergebnis::RobotsVerboten)]));

        $this->lauf();

        $this->assertNichtWiederholt($anzeige);
    }

    public function testNichtBeiNichtMehrPassendemTreffer(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::ApiKey);
        [, $anzeige] = $this->treffer($anna, stand: Bewerbungsstand::Verworfen, link: self::LINK);
        $this->alteOriginalanzeige($anzeige);
        $this->alteSuche($anzeige, Webseitensuche::keineSeite(false, new \DateTimeImmutable('2026-12-31 10:00:00')));

        $this->lauf();

        $this->assertNichtWiederholt($anzeige);
    }

    public function testNichtBeiNichtMehrAusgeschriebenerStelle(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::ApiKey);
        [, $anzeige] = $this->treffer($anna, link: self::LINK);
        $this->alteOriginalanzeige($anzeige);
        $this->alteSuche($anzeige, Webseitensuche::keineSeite(false, new \DateTimeImmutable('2026-12-31 10:00:00')));
        $stelle = $this->em()->find(Anzeige::class, $anzeige->getId())?->getStelle() ?? self::fail();
        $stelle->alsNichtMehrAusgeschriebenMarkieren(new \DateTimeImmutable('2027-01-01'));
        $this->em()->flush();

        $this->lauf();

        $this->assertNichtWiederholt($anzeige);
    }

    /**
     * Regel 1: Auch die Originalanzeige wird einmal neu abgerufen, danach, wenn nötig, die Webseite.
     */
    public function testErstDieOriginalanzeigeDannDieWebseite(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::ApiKey);
        [$treffer, $anzeige] = $this->treffer($anna, link: self::LINK);
        $this->alteOriginalanzeige($anzeige);
        $this->alteSuche($anzeige, Webseitensuche::keineSeite(false, new \DateTimeImmutable('2026-12-31 10:00:00')));
        $this->seiten->proUrl[self::LINK] = new AbgerufeneSeite('<h1>PHP-Entwickler</h1><p>Wir freuen uns auf dich.</p>', 'text/html', 'utf-8');

        $this->lauf();
        $this->workerArbeitet();

        self::assertSame([self::MAILDOMAIN.'robots.txt', self::LINK], \array_slice($this->seiten->urls, 0, 2), 'erst die Originalanzeige');
        self::assertContains(self::MAILDOMAIN, \array_slice($this->seiten->urls, 2), 'dann die Webseite');
        self::assertFalse($this->originalanzeige($anzeige)->einmalWiederholen);
        self::assertSame('bewerbung@muster-gmbh.example', $this->erkannt($treffer));
    }

    /**
     * Regel 1: Die Originalanzeige wird nach dem Deployment nur wiederholt, wenn die Suche bis dahin abgeschlossen war.
     * Stand die Suche auf der Webseite noch aus (etwa wegen der Grenze von 20 wartenden Suchen noch nicht begonnen),
     * nicht; auch nicht, nachdem sie nach dem Deployment abgeschlossen wurde.
     */
    public function testNichtWennDieWebseiteBeimDeploymentNochAusstand(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::ApiKey);
        [, $anzeige] = $this->treffer($anna, link: self::LINK);
        $this->alteOriginalanzeige($anzeige);

        $this->lauf();
        $this->workerArbeitet();
        $this->lauf();
        $this->workerArbeitet();

        self::assertContains(self::MAILDOMAIN, $this->seiten->urls, 'die ausstehende Suche auf der Webseite läuft wie sonst');
        $originalanzeige = $this->originalanzeige($anzeige);
        self::assertTrue($originalanzeige->einmalWiederholen, 'die Originalanzeige nicht noch einmal');
        self::assertEquals(new \DateTimeImmutable('2026-12-30 10:00:00'), $originalanzeige->abgerufenAm);
        self::assertFalse($this->suche($anzeige)->einmalWiederholen);
    }

    public function testNichtWennDieWebseiteBeimDeploymentNochOffenWar(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::Abo, apiKey: false);
        [$treffer, $anzeige] = $this->treffer($anna, link: self::LINK);
        $this->alteOriginalanzeige($anzeige);
        $this->alteSuche($anzeige, Webseitensuche::sucheOffen((int) $treffer->getId(), new \DateTimeImmutable('2027-01-01 10:00:00')));

        $this->lauf();

        self::assertSame([], $this->seiten->urls);
        self::assertTrue($this->originalanzeige($anzeige)->einmalWiederholen);
    }

    /**
     * Regel 1: Verlangte die Originalanzeige das Portal, lief keine Suche auf der Webseite; die Suche war abgeschlossen,
     * die Originalanzeige wird einmal wiederholt.
     */
    public function testNachDemDeploymentAuchWennDieOriginalanzeigeDasPortalVerlangte(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::ApiKey);
        [, $anzeige] = $this->treffer($anna, link: self::LINK);
        $this->alteOriginalanzeige($anzeige, portalVerlangt: true);
        $this->seiten->proUrl[self::LINK] = new AbgerufeneSeite('<h1>PHP-Entwickler</h1><p>Bewerbungen bitte ausschließlich über unser Bewerberportal.</p>', 'text/html', 'utf-8');

        $this->lauf();
        $this->lauf();

        self::assertSame([self::LINK], array_values(array_filter($this->seiten->urls, static fn (string $url): bool => self::LINK === $url)), 'genau einmal');
        self::assertFalse($this->originalanzeige($anzeige)->einmalWiederholen);
    }

    /**
     * Regel 4: Lief keine Suche auf der Webseite, weil die Originalanzeige das Portal verlangte, ist die Suche trotzdem
     * abgeschlossen: „Erneut suchen“ erscheint und ruft die Originalanzeige noch einmal ab, je Anzeige einmal am Tag.
     */
    public function testErneutSuchenAuchOhneSucheAufDerWebseite(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::ApiKey);
        [$treffer, $anzeige] = $this->treffer($anna, link: self::LINK);
        $frisch = $this->em()->find(Anzeige::class, $anzeige->getId()) ?? self::fail();
        self::getContainer()->get(Originalanzeigenablage::class)->speichern($frisch, new Originalanzeige(self::LINK, new \DateTimeImmutable('2027-01-01 10:00:00'), Abrufergebnis::Gelesen, new Adressergebnis([], true)));
        $this->em()->flush();
        $pfad = '/treffer/'.$treffer->getId();

        $crawler = $this->client->request('GET', $pfad);
        self::assertCount(1, $crawler->filter('#erneut-suchen'));
        $token = $crawler->filter('#erneut-suchen input[name="_token"]')->attr('value');
        $this->seiten->proUrl[self::LINK] = new AbgerufeneSeite('<h1>PHP-Entwickler</h1><p>Wir freuen uns auf dich.</p>', 'text/html', 'utf-8');

        $this->client->request('POST', $pfad.'/bewerbungsadresse/erneut-suchen', ['_token' => $token]);
        self::assertResponseRedirects($pfad.'#bewerbungsadresse');
        $crawler = $this->client->followRedirect();
        self::assertCount(1, $crawler->filter('#erneut-gesucht'));
        self::assertCount(0, $crawler->filter('#erneut-suchen'));
        $this->workerArbeitet();
        $this->workerArbeitet();

        self::assertContains(self::LINK, $this->seiten->urls, 'die Originalanzeige noch einmal');
        self::assertFalse($this->originalanzeige($anzeige)->adressen->portalVerlangt);
        self::assertContains(self::MAILDOMAIN, $this->seiten->urls, 'verlangt sie das Portal nicht mehr, folgt die Webseite');
        self::assertSame('bewerbung@muster-gmbh.example', $this->erkannt($treffer));
    }

    public function testErneutSuchenOhneSucheAufDerWebseiteEinmalAmTag(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::ApiKey);
        [$treffer, $anzeige] = $this->treffer($anna, link: self::LINK);
        $frisch = $this->em()->find(Anzeige::class, $anzeige->getId()) ?? self::fail();
        self::getContainer()->get(Originalanzeigenablage::class)->speichern($frisch, new Originalanzeige(self::LINK, new \DateTimeImmutable('2027-01-01 10:00:00'), Abrufergebnis::Gelesen, new Adressergebnis([], true)));
        $this->em()->flush();
        $pfad = '/treffer/'.$treffer->getId();
        $this->seiten->proUrl[self::LINK] = new AbgerufeneSeite('<h1>PHP-Entwickler</h1><p>Bewerbungen bitte ausschließlich über unser Bewerberportal.</p>', 'text/html', 'utf-8');
        $token = $this->client->request('GET', $pfad)->filter('#erneut-suchen input[name="_token"]')->attr('value');

        $this->client->request('POST', $pfad.'/bewerbungsadresse/erneut-suchen', ['_token' => $token]);
        $this->workerArbeitet();

        self::assertTrue($this->originalanzeige($anzeige)->adressen->portalVerlangt);
        self::assertFalse($this->originalanzeige($anzeige)->erneutGewuenscht);
        self::assertCount(0, $this->client->request('GET', $pfad)->filter('#erneut-gesucht'));
        self::assertCount(0, $this->client->request('GET', $pfad)->filter('#erneut-suchen'), 'heute nicht noch einmal');
        $this->client->request('POST', $pfad.'/bewerbungsadresse/erneut-suchen', ['_token' => $token]);
        self::assertSame(0, $this->nachrichten(AdresssucheErneut::class));
        $this->uhr('2027-01-03 08:00:00');
        self::assertCount(1, $this->client->request('GET', $pfad)->filter('#erneut-suchen'), 'am nächsten Tag wieder');
    }

    /**
     * Regel 2 (F5): Die Grenze von 20 wartenden Suchen je Konto gilt auch für „Erneut suchen“. Der Wunsch bleibt stehen;
     * ist wieder Platz, beginnt ein späterer Lauf die Suche.
     */
    public function testErneutSuchenBeachtetDieGrenzeWartenderSuchen(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::Abo, apiKey: false);
        $wartende = [];
        for ($i = 0; $i < 20; ++$i) {
            [$wartend, $anzeigeWartend] = $this->treffer($anna, firma: 'Firma '.$i.' GmbH');
            $frisch = $this->em()->find(Anzeige::class, $anzeigeWartend->getId()) ?? self::fail();
            self::getContainer()->get(Webseitenablage::class)->speichern($frisch, Webseitensuche::sucheOffen((int) $wartend->getId(), new \DateTimeImmutable('2027-01-02 09:00:00')));
            $this->em()->flush();
            $wartende[] = $wartend;
        }
        [$treffer, $anzeige] = $this->treffer($anna);
        $frisch = $this->em()->find(Anzeige::class, $anzeige->getId()) ?? self::fail();
        self::getContainer()->get(Webseitenablage::class)->speichern($frisch, Webseitensuche::keineSeite(true, new \DateTimeImmutable('2027-01-01 10:00:00')));
        $this->em()->flush();
        $this->em()->clear();
        $pfad = '/treffer/'.$treffer->getId();
        $token = $this->client->request('GET', $pfad)->filter('#erneut-suchen input[name="_token"]')->attr('value');

        $this->client->request('POST', $pfad.'/bewerbungsadresse/erneut-suchen', ['_token' => $token]);
        $this->workerArbeitet();

        $suche = $this->suche($anzeige);
        self::assertSame(Webseitenstand::KeineSeite, $suche->stand, 'zurückgestellt: schon 20 wartende Suchen');
        self::assertTrue($suche->erneutGewuenscht);
        self::assertCount(1, $this->client->request('GET', $pfad)->filter('#erneut-gesucht'));

        $erster = $this->em()->find(Sichtung::class, $wartende[0]->getId()) ?? self::fail();
        $erster->standWechseln(Bewerbungsstand::Verworfen, new \DateTimeImmutable('2027-01-02 10:00:00'));
        $this->em()->flush();
        $this->lauf();

        $suche = $this->suche($anzeige);
        self::assertSame(Webseitenstand::SucheOffen, $suche->stand, 'wieder Platz: die Suche beginnt');
        self::assertFalse($suche->erneutGewuenscht);
    }

    /**
     * „Erneut suchen“ entfällt, wenn der Worker nichts mehr zu suchen hat (eigene Angabe, Treffer passt nicht mehr):
     * Dann steht nicht dauerhaft „wird gerade erneut gesucht“ da.
     */
    public function testErneutSuchenEntfaelltWennNichtsMehrZuSuchenIst(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::ApiKey);
        [$eigene, $anzeigeEigene] = $this->treffer($anna);
        [$verworfen, $anzeigeVerworfen] = $this->treffer($anna, firma: 'Zweite GmbH');
        foreach ([$anzeigeEigene, $anzeigeVerworfen] as $anzeige) {
            $frisch = $this->em()->find(Anzeige::class, $anzeige->getId()) ?? self::fail();
            self::getContainer()->get(Webseitenablage::class)->speichern($frisch, Webseitensuche::keineSeite(false, new \DateTimeImmutable('2027-01-01 10:00:00')));
        }
        $this->em()->flush();
        foreach ([$eigene, $verworfen] as $treffer) {
            $token = $this->client->request('GET', '/treffer/'.$treffer->getId())->filter('#erneut-suchen input[name="_token"]')->attr('value');
            $this->client->request('POST', '/treffer/'.$treffer->getId().'/bewerbungsadresse/erneut-suchen', ['_token' => $token]);
        }
        $sichtung = $this->em()->find(Sichtung::class, $eigene->getId()) ?? self::fail();
        $sichtung->bewerbungsadresseSetzen(self::getContainer()->get(ApiKeyVerschluesselung::class)->verschluesseln('ich@muster-gmbh.example'), new \DateTimeImmutable('2027-01-02'));
        $sichtung = $this->em()->find(Sichtung::class, $verworfen->getId()) ?? self::fail();
        $sichtung->standWechseln(Bewerbungsstand::Verworfen, new \DateTimeImmutable('2027-01-02'));
        $this->em()->flush();

        $this->workerArbeitet();

        self::assertSame([], $this->seiten->urls);
        foreach ([$anzeigeEigene, $anzeigeVerworfen] as $anzeige) {
            $suche = $this->suche($anzeige);
            self::assertFalse($suche->erneutGewuenscht);
            self::assertSame(Webseitenstand::KeineSeite, $suche->stand);
        }
    }

    /**
     * Regel 2: Sind Links schon bekannt und nannte eine Seite die Firma, ruft der Jobfinder sie ohne neuen Suchauftrag ab.
     */
    public function testBekannteLinksWerdenOhneNeuenSuchauftragAbgerufen(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::Abo, apiKey: false);
        $schluessel = $this->schluesselAnlegen($anna);
        [, $anzeige] = $this->treffer($anna);
        $this->alteSuche($anzeige, self::abgerufen([new Webseite(self::START, Abrufergebnis::Gelesen, true)]));

        $this->lauf();

        $suche = $this->suche($anzeige);
        self::assertSame(Webseitenstand::AbrufOffen, $suche->stand);
        self::assertSame([self::START], $suche->links);
        $this->api('GET', '/api/abo/auftraege', $schluessel);
        self::assertSame(['auftraege' => []], $this->jsonAntwort(), 'kein Suchauftrag an das Abo');

        $this->workerArbeitet();
        self::assertSame([self::START.'robots.txt', self::START, self::KARRIERE], $this->seiten->urls);
        self::assertSame(Webseitenstand::Abgerufen, $this->suche($anzeige)->stand);
    }

    /**
     * Regel 2: „Webseite nicht gefunden“ und „Firma nicht genannt“ lösen einen neuen Suchauftrag aus.
     */
    public function testNichtGefundenUndFirmaNichtGenanntLoesenEinenNeuenSuchauftragAus(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::Abo, apiKey: false);
        $schluessel = $this->schluesselAnlegen($anna);
        [, $nichtGefunden] = $this->treffer($anna);
        [, $ohneFirma] = $this->treffer($anna, firma: 'Zweite GmbH');
        $this->alteSuche($nichtGefunden, Webseitensuche::keineSeite(true, new \DateTimeImmutable('2026-12-31 10:00:00')));
        $this->alteSuche($ohneFirma, self::abgerufen([new Webseite(self::START, Abrufergebnis::Gelesen, false)]));

        $this->lauf();

        self::assertSame(Webseitenstand::SucheOffen, $this->suche($nichtGefunden)->stand);
        self::assertSame(Webseitenstand::SucheOffen, $this->suche($ohneFirma)->stand);
        $this->api('GET', '/api/abo/auftraege', $schluessel);
        $auftraege = $this->jsonAntwort()['auftraege'] ?? null;
        self::assertIsArray($auftraege);
        self::assertSame(['webseite_suchen', 'webseite_suchen'], array_map(static fn (mixed $auftrag): mixed => \is_array($auftrag) ? $auftrag['art'] : null, $auftraege));
        self::assertSame([], $this->seiten->urls, 'nichts abgerufen, bis die Aufgabe Links liefert');
    }

    /**
     * K6: Nach einem Zeitlimit ruft der Jobfinder dieselben Seiten nach etwa einer Stunde noch einmal ab, ohne neue
     * Websuche; gelingt es dann, gilt das neue Ergebnis.
     */
    public function testNachEinemZeitlimitDieselbenSeitenNachEinerStunde(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::ApiKey);
        [$treffer, $anzeige] = $this->treffer($anna);
        $this->seiten->proUrl[self::MAILDOMAIN] = SeitenabrufFehlgeschlagen::zeitUeberschritten(10.0);
        $this->lauf();
        $this->workerArbeitet();
        $suche = $this->suche($anzeige);
        self::assertSame(Webseitenstand::Abgerufen, $suche->stand);
        self::assertTrue($suche->hatVoruebergehendenAusfall());
        self::assertEquals($suche->abgerufenAm?->modify('+1 hour'), $suche->wiederholung->erneutAb, 'nach etwa einer Stunde');

        $this->seiten->urls = [];
        $this->uhr('2027-01-02 10:59:00');
        $this->lauf();
        self::assertSame(Webseitenstand::Abgerufen, $this->suche($anzeige)->stand, 'noch nicht');

        $this->seiten->proUrl[self::MAILDOMAIN] = new AbgerufeneSeite('<h1>Willkommen bei der Muster GmbH</h1><a href="/karriere">Karriere</a>', 'text/html', 'utf-8');
        $this->uhr('2027-01-02 11:00:05');
        $this->lauf();
        $suche = $this->suche($anzeige);
        self::assertSame(Webseitenstand::AbrufOffen, $suche->stand);
        self::assertSame([self::MAILDOMAIN], $suche->links, 'dieselben Links');
        self::assertFalse($suche->mitWebsuche);
        $this->workerArbeitet();

        self::assertSame('bewerbung@muster-gmbh.example', $this->erkannt($treffer));
        self::assertSame([LlmZweck::BewerbungsadresseWebseite], array_map(static fn ($anfrage): LlmZweck => $anfrage->zweck, $this->anbieter->anfragen), 'nur die Auswahl, keine Websuche');
    }

    /**
     * K6: Bleibt die Seite nicht erreichbar, folgen höchstens zwei weitere Versuche, nach etwa einer Stunde und nach einem
     * Tag, danach keiner mehr.
     */
    public function testNachEinemZeitlimitHoechstensZweiWeitereVersuche(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::ApiKey);
        [, $anzeige] = $this->treffer($anna);
        $this->seiten->proUrl[self::MAILDOMAIN] = SeitenabrufFehlgeschlagen::zeitUeberschritten(10.0);
        $this->lauf();
        $this->workerArbeitet();

        $versuche = [];
        foreach (['2027-01-02 10:59:00', '2027-01-02 11:00:05', '2027-01-03 10:59:00', '2027-01-03 11:00:10', '2027-01-04 12:00:00', '2027-02-01 12:00:00'] as $spaeter) {
            $this->seiten->urls = [];
            $this->uhr($spaeter);
            $this->lauf();
            $this->workerArbeitet();
            $versuche[$spaeter] = \in_array(self::MAILDOMAIN, $this->seiten->urls, true);
        }

        self::assertSame([
            '2027-01-02 10:59:00' => false,
            '2027-01-02 11:00:05' => true,
            '2027-01-03 10:59:00' => false,
            '2027-01-03 11:00:10' => true,
            '2027-01-04 12:00:00' => false,
            '2027-02-01 12:00:00' => false,
        ], $versuche, 'nach einer Stunde und nach einem Tag, dann keiner mehr');
        $suche = $this->suche($anzeige);
        self::assertSame(2, $suche->wiederholung->versuche);
        self::assertNull($suche->wiederholung->erneutAb);
    }

    /**
     * @return iterable<string, array{SeitenabrufFehlgeschlagen|AbgerufeneSeite, ?AbgerufeneSeite}>
     */
    public static function keinWeitererVersuch(): iterable
    {
        yield 'HTTP 403' => [SeitenabrufFehlgeschlagen::httpStatus(403), null];
        yield 'HTTP 404' => [SeitenabrufFehlgeschlagen::httpStatus(404), null];
        yield 'robots.txt verbietet' => [new AbgerufeneSeite('<h1>Willkommen bei der Muster GmbH</h1>', 'text/html', 'utf-8'), new AbgerufeneSeite("User-agent: *\nDisallow: /", 'text/plain', null)];
    }

    /**
     * K6: Nach 403, 404 und einem Verbot durch die robots.txt folgt kein weiterer Versuch.
     */
    #[DataProvider('keinWeitererVersuch')]
    public function testKeinWeitererVersuchNach403Oder404OderRobotsVerbot(SeitenabrufFehlgeschlagen|AbgerufeneSeite $antwort, ?AbgerufeneSeite $robots): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::ApiKey);
        [, $anzeige] = $this->treffer($anna);
        $this->seiten->proUrl[self::MAILDOMAIN] = $antwort;
        if (null !== $robots) {
            $this->seiten->proUrl[self::MAILDOMAIN.'robots.txt'] = $robots;
        }
        $this->lauf();
        $this->workerArbeitet();
        $suche = $this->suche($anzeige);
        self::assertSame(null === $robots ? Abrufergebnis::Fehlgeschlagen : Abrufergebnis::RobotsVerboten, $suche->seiten[0]->ergebnis ?? null);
        self::assertNull($suche->wiederholung->erneutAb);

        foreach (['2027-01-02 11:00:00', '2027-01-03 12:00:00'] as $spaeter) {
            $this->seiten->urls = [];
            $this->uhr($spaeter);
            $this->lauf();
            $this->workerArbeitet();
            self::assertSame([], $this->seiten->urls, $spaeter);
        }
    }

    /**
     * Regel 6: Solange die Wiederholung läuft, bleibt das bisherige Ergebnis sichtbar; scheitert sie, bleibt es bestehen.
     */
    public function testDasBisherigeErgebnisBleibtSichtbarUndBestehtNachEinerGescheitertenWiederholung(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::ApiKey);
        [$treffer, $anzeige] = $this->treffer($anna);
        $info = new Adressfund('info@muster-gmbh.example', Adresseinordnung::AndererZweck, 'Kontakt: info@muster-gmbh.example', false, Fundort::Webseite);
        $this->alteSuche($anzeige, self::abgerufen([new Webseite(self::START, Abrufergebnis::Gelesen, true)], [$info], [$info->adresse => self::START]));
        $vorher = $this->client->request('GET', '/treffer/'.$treffer->getId())->filter('#webseitensuche')->text();

        $this->lauf();

        self::assertSame(Webseitenstand::AbrufOffen, $this->suche($anzeige)->stand);
        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertSame($vorher, $crawler->filter('#webseitensuche')->text(), 'das bisherige Ergebnis');
        self::assertSame('info@muster-gmbh.example', $crawler->filter('.bewerbungsadresse-allgemein-adresse span')->first()->text(), 'die allgemeine Adresse bleibt zum Übernehmen');
        self::assertCount(1, $crawler->filter('#erneut-gesucht'));
        self::assertCount(0, $crawler->filter('#erneut-suchen'), 'solange etwas aussteht, fehlt der Knopf');

        $this->seiten->proUrl[self::START] = SeitenabrufFehlgeschlagen::zeitUeberschritten(10.0);
        $this->workerArbeitet();

        $suche = $this->suche($anzeige);
        self::assertSame(Webseitenstand::Abgerufen, $suche->stand);
        self::assertTrue($suche->seiten[0]->istGelesen(), 'die bisherigen Seiten');
        self::assertSame(['info@muster-gmbh.example'], array_map(static fn (Adressfund $fund): string => $fund->adresse, $suche->adressen->funde));
        self::assertNull($suche->vorherige);
        self::assertNotNull($suche->wiederholung->erneutAb, 'der Ausfall wird später noch einmal versucht (K6)');
        self::assertGreaterThanOrEqual(new \DateTimeImmutable('2027-01-02 11:00:00', new \DateTimeZone('Europe/Berlin')), $suche->wiederholung->erneutAb);
        self::assertLessThan(new \DateTimeImmutable('2027-01-02 11:01:00', new \DateTimeZone('Europe/Berlin')), $suche->wiederholung->erneutAb);
        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertSame($vorher, $crawler->filter('#webseitensuche')->text());
        self::assertCount(0, $crawler->filter('#erneut-gesucht'));
        self::assertSame([], array_filter($this->anbieter->anfragen, static fn ($anfrage): bool => LlmZweck::BewerbungsadresseWebseite === $anfrage->zweck), 'ohne gelesene Seite keine Auswahl');
    }

    /**
     * Regel 4: „Erneut suchen“ erscheint nur bei abgeschlossener Suche ohne Adresse, startet Originalanzeige und Webseite
     * neu (mit neuer Websuche) und geht je Anzeige höchstens einmal am Tag.
     */
    public function testErneutSuchen(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::Abo, apiKey: false);
        $schluessel = $this->schluesselAnlegen($anna);
        [$treffer, $anzeige] = $this->treffer($anna, link: self::LINK);
        $this->seiten->proUrl[self::LINK] = new AbgerufeneSeite('<h1>PHP-Entwickler</h1><p>Wir freuen uns auf dich.</p>', 'text/html', 'utf-8');
        $pfad = '/treffer/'.$treffer->getId();

        self::assertCount(0, $this->client->request('GET', $pfad)->filter('#erneut-suchen'), 'vor der Suche');
        $this->lauf();
        self::assertSame(Webseitenstand::SucheOffen, $this->suche($anzeige)->stand);
        self::assertCount(0, $this->client->request('GET', $pfad)->filter('#erneut-suchen'), 'solange die Suche läuft');
        $auftrag = $this->einzigerAuftrag($schluessel);
        $this->api('POST', '/api/abo/auftraege/'.$auftrag['id'], $schluessel, ['antwort' => ['links' => [], 'begruendung' => 'Nichts gefunden.']]);
        self::assertSame(Webseitenstand::KeineSeite, $this->suche($anzeige)->stand);

        $crawler = $this->client->request('GET', $pfad);
        self::assertCount(1, $crawler->filter('#erneut-suchen'), 'abgeschlossen, keine Adresse');
        $token = $crawler->filter('#erneut-suchen input[name="_token"]')->attr('value');

        $this->client->request('POST', $pfad.'/bewerbungsadresse/erneut-suchen', ['_token' => 'falsch']);
        self::assertResponseStatusCodeSame(403);

        $this->seiten->urls = [];
        $this->client->request('POST', $pfad.'/bewerbungsadresse/erneut-suchen', ['_token' => $token]);
        self::assertResponseRedirects($pfad.'#bewerbungsadresse');
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('beginnt neu', $crawler->filter('.flash, .hinweis')->text(''));
        self::assertCount(0, $crawler->filter('#erneut-suchen'), 'heute nicht noch einmal');
        self::assertCount(1, $crawler->filter('#erneut-gesucht'));

        $this->client->request('POST', $pfad.'/bewerbungsadresse/erneut-suchen', ['_token' => $token]);
        self::assertResponseRedirects($pfad.'#bewerbungsadresse');
        self::assertSame(1, $this->nachrichten(AdresssucheErneut::class), 'ein zweiter Klick am selben Tag startet nichts');

        $this->workerArbeitet();
        self::assertContains(self::LINK, $this->seiten->urls, 'die Originalanzeige noch einmal');
        $suche = $this->suche($anzeige);
        self::assertSame(Webseitenstand::SucheOffen, $suche->stand, 'die Webseite mit neuer Websuche');
        self::assertSame(Webseitenstand::KeineSeite, $suche->vorherige?->stand);
        $auftrag = $this->einzigerAuftrag($schluessel);
        self::assertSame('webseite_suchen', $auftrag['art']);
        $this->api('POST', '/api/abo/auftraege/'.$auftrag['id'], $schluessel, ['antwort' => ['links' => [], 'begruendung' => 'Wieder nichts.']]);

        self::assertCount(0, $this->client->request('GET', $pfad)->filter('#erneut-suchen'), 'noch am selben Tag');
        $this->uhr('2027-01-03 08:00:00');
        self::assertCount(1, $this->client->request('GET', $pfad)->filter('#erneut-suchen'), 'am nächsten Tag wieder');
    }

    public function testErneutSuchenNichtBeiGefundenerAdresse(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::ApiKey);
        [$treffer, $anzeige] = $this->treffer($anna);
        $this->alteSuche($anzeige, Webseitenfund::gewaehlt('bewerbung@muster-gmbh.example'));
        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertCount(0, $crawler->filter('#erneut-suchen'));
        // Dasselbe Token wie für „Ändern“
        $token = $crawler->filter('.bewerbungsadresse-formular input[name="_token"]')->attr('value');
        $this->client->request('POST', '/treffer/'.$treffer->getId().'/bewerbungsadresse/erneut-suchen', ['_token' => $token]);
        self::assertSame(0, $this->nachrichten(AdresssucheErneut::class));
    }

    public function testErneutSuchenNurFuerFreigegebeneKonten(): void
    {
        $bert = $this->jobsuchendenAnlegen('bert@example.org');
        $this->client->loginUser($bert);
        [$treffer, $anzeige] = $this->treffer($bert);
        $this->alteSuche($anzeige, Webseitensuche::keineSeite(false, new \DateTimeImmutable('2026-12-31 10:00:00')));

        $this->client->request('POST', '/treffer/'.$treffer->getId().'/bewerbungsadresse/erneut-suchen', ['_token' => 'egal']);

        self::assertResponseStatusCodeSame(404);
    }

    /**
     * Regel 4 und 7: „Wartet auf dich“ zeigt „Erneut suchen“; eine dabei gefundene Adresse macht die wartende Bewerbung
     * wieder versandfertig, ohne neuen Text.
     */
    public function testEineGefundeneAdresseMachtDieWartendeBewerbungVersandfertigOhneNeuenText(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::ApiKey);
        $konto = $this->em()->find(Jobsuchender::class, $anna->getId()) ?? self::fail();
        $konto->versandSchalten(Versandmodus::Probelauf, new \DateTimeImmutable('2026-12-28 10:00:00'));
        $this->em()->persist(new Postfach($konto, 'anna@example.org', self::getContainer()->get(ApiKeyVerschluesselung::class)->verschluesseln('app-passwort'), 'smtp.example.org', 465, new \DateTimeImmutable('2026-12-28 10:00:00')));
        $this->em()->flush();
        [$treffer, $anzeige] = $this->treffer($anna);
        $this->seiten->proUrl[self::MAILDOMAIN.'karriere'] = SeitenabrufFehlgeschlagen::httpStatus(404);
        $this->lauf();
        $this->workerArbeitet();
        self::assertNull($this->erkannt($treffer));
        $bewerbung = $this->wartendeBewerbung($treffer);

        $crawler = $this->client->request('GET', '/bewerbungen');
        self::assertCount(1, $crawler->filter('#wartende-bewerbung-'.$treffer->getId().' .aktion-erneut-suchen'));
        $token = $crawler->filter('#wartende-bewerbung-'.$treffer->getId().' .aktion-erneut-suchen input[name="_token"]')->attr('value');

        $this->seiten->proUrl[self::MAILDOMAIN.'karriere'] = new AbgerufeneSeite(self::KARRIERESEITE, 'text/html', 'utf-8');
        $this->client->request('POST', '/treffer/'.$treffer->getId().'/bewerbungsadresse/erneut-suchen', ['_token' => $token, 'ziel' => 'bewerbungen']);
        self::assertResponseRedirects('/bewerbungen#wartende-bewerbung-'.$treffer->getId());
        $crawler = $this->client->followRedirect();
        self::assertCount(1, $crawler->filter('#wartende-bewerbung-'.$treffer->getId().' .wartende-bewerbung-erneut-gesucht'));
        self::assertCount(0, $crawler->filter('#wartende-bewerbung-'.$treffer->getId().' .aktion-erneut-suchen'));
        $this->workerArbeitet();
        $this->workerArbeitet();

        self::assertSame('bewerbung@muster-gmbh.example', $this->erkannt($treffer));
        self::assertSame(1, self::getContainer()->get(AutomatischeBewerbungVersand::class)->adresseNachgetragen());
        $this->em()->clear();
        $neu = $this->em()->find(AutomatischeBewerbung::class, $bewerbung->getId()) ?? self::fail();
        self::assertSame(AutomatischeBewerbungZustand::Bereit, $neu->getZustand());
        self::assertSame([], $neu->getGruende());
        self::assertSame(Bewerbungsvorbereitung::pruefsumme(self::MAILTEXT), $neu->getMailtextPruefsumme(), 'derselbe Text');
        self::assertSame([], array_filter($this->anbieter->anfragen, static fn ($anfrage): bool => LlmZweck::BewerbungsadresseWebseite !== $anfrage->zweck), 'kein Call zum Schreiben');
    }

    private function assertNichtWiederholt(Anzeige $anzeige): void
    {
        $this->workerArbeitet();
        $suche = $this->suche($anzeige);
        self::assertTrue($suche->einmalWiederholen, 'unverändert von vor dem Deployment');
        self::assertFalse($suche->istOffen());
        self::assertSame([], $this->seiten->urls);
        self::assertSame(0, $this->nachrichten(WebseiteAbrufen::class));
        $frisch = $this->em()->find(Anzeige::class, $anzeige->getId()) ?? self::fail();
        if (null !== $frisch->getOriginalanzeige()) {
            self::assertTrue($this->originalanzeige($anzeige)->einmalWiederholen, 'die Originalanzeige auch nicht');
        }
    }

    /**
     * @param list<Webseite>        $seiten
     * @param list<Adressfund>      $funde
     * @param array<string, string> $fundseiten
     */
    private static function abgerufen(array $seiten, array $funde = [], array $fundseiten = []): Webseitensuche
    {
        $am = new \DateTimeImmutable('2026-12-31 10:00:00');

        return Webseitensuche::abrufOffen(1, $am, [self::START], true)
            ->abgerufen($am, $seiten, new Adressergebnis($funde, false), $fundseiten)
            ->mitAuswahl(Adressauswahl::regeln());
    }

    /**
     * Speichert eine Suche, wie sie der Jobfinder vor #366 schrieb (Format 1, ohne Angaben zur Wiederholung).
     */
    private function alteSuche(Anzeige $anzeige, Webseitensuche $suche): void
    {
        $frisch = $this->em()->find(Anzeige::class, $anzeige->getId()) ?? self::fail();
        self::getContainer()->get(Webseitenablage::class)->speichern($frisch, $suche);
        $verschluesselung = self::getContainer()->get(ApiKeyVerschluesselung::class);
        $daten = json_decode($verschluesselung->entschluesseln((string) $frisch->getWebseitensuche()), true, 8, \JSON_THROW_ON_ERROR);
        self::assertIsArray($daten);
        $daten['format'] = 1;
        unset($daten['wiederholung'], $daten['vorherige'], $daten['erneut_gewuenscht'], $daten['erneut_am']);
        $frisch->webseitensucheSetzen($verschluesselung->verschluesseln(json_encode($daten, \JSON_THROW_ON_ERROR)));
        $this->em()->flush();
        $this->em()->clear();
    }

    /**
     * Eine gelesene Originalanzeige ohne Adresse, wie sie der Jobfinder vor #366 schrieb (Format 2).
     */
    private function alteOriginalanzeige(Anzeige $anzeige, bool $portalVerlangt = false): void
    {
        $frisch = $this->em()->find(Anzeige::class, $anzeige->getId()) ?? self::fail();
        self::getContainer()->get(Originalanzeigenablage::class)->speichern($frisch, new Originalanzeige(self::LINK, new \DateTimeImmutable('2026-12-30 10:00:00'), Abrufergebnis::Gelesen, new Adressergebnis([], $portalVerlangt)));
        $verschluesselung = self::getContainer()->get(ApiKeyVerschluesselung::class);
        $daten = json_decode($verschluesselung->entschluesseln((string) $frisch->getOriginalanzeige()), true, 8, \JSON_THROW_ON_ERROR);
        self::assertIsArray($daten);
        $daten['format'] = 2;
        unset($daten['voruebergehend'], $daten['wiederholung'], $daten['vorherige'], $daten['erneut_gewuenscht'], $daten['erneut_am']);
        $frisch->originalanzeigeAktualisieren($verschluesselung->verschluesseln(json_encode($daten, \JSON_THROW_ON_ERROR)));
        $this->em()->flush();
        $this->em()->clear();
    }

    private function originalanzeige(Anzeige $anzeige): Originalanzeige
    {
        $this->em()->clear();
        $frisch = $this->em()->find(Anzeige::class, $anzeige->getId()) ?? self::fail();

        return self::getContainer()->get(Originalanzeigenablage::class)->lesen($frisch) ?? self::fail('keine Originalanzeige');
    }

    /**
     * @return array{Sichtung, Anzeige}
     */
    private function treffer(Jobsuchender $jobsuchender, string $firma = 'Muster GmbH', Bewerbungsstand $stand = Bewerbungsstand::Interessant, ?Adressauswahl $lesung = null, ?string $link = null): array
    {
        $am = new \DateTimeImmutable('2026-12-01 10:00:00');
        $stelle = new Stelle($firma, 'PHP-Entwickler (m/w/d)', $am);
        $stelle->setBeschreibung(self::TEXT, $am);
        $anzeige = new Anzeige($stelle, 'ba', 'ref-'.bin2hex(random_bytes(4)), $am);
        $anzeige->setUrl($link);
        $anzeige->setRohdaten(['suche' => [], 'details' => ['stellenangebotsBeschreibung' => self::TEXT]]);
        $this->em()->persist($stelle);
        $this->em()->persist($anzeige);
        $this->em()->persist(new StellenOrt($stelle, 'Musterstadt', '00000', null, null));
        // Die KI hat den Text schon gelesen und keine Adresse gefunden (#326), sofern nicht anders angegeben
        self::getContainer()->get(Textlesungsablage::class)->speichern($anzeige, new Textlesung(Textlesungsablage::pruefsumme(self::TEXT), $lesung ?? Adressauswahl::gewaehlt(null, 'Keine Adresse zum Bewerben.')));
        $verwaltet = $this->em()->find(Jobsuchender::class, $jobsuchender->getId()) ?? self::fail();
        $sichtung = new Sichtung($verwaltet, $stelle, $am);
        $sichtung->ergebnisUebernehmen(new Sichtungsergebnis([1], []), $am);
        $sichtung->standWechseln($stand, $am);
        // Passend ohne Score macht der Wunsch „Bewerben“ (#344)
        if (Bewerbungsstand::Interessant === $stand) {
            $sichtung->bewerbenWuenschen($am);
        }
        $this->em()->persist($sichtung);
        $this->em()->flush();
        $this->em()->clear();

        return [$sichtung, $anzeige];
    }

    /**
     * Eine fertig vorbereitete Bewerbung, die nur auf die Bewerbungsadresse wartet (#325).
     */
    private function wartendeBewerbung(Sichtung $treffer): AutomatischeBewerbung
    {
        $sichtung = $this->em()->find(Sichtung::class, $treffer->getId()) ?? self::fail();
        $am = new \DateTimeImmutable('2027-01-02 09:00:00');
        $anschreiben = new Anschreiben($sichtung, $am);
        $anschreiben->textAendern(self::getContainer()->get(ApiKeyVerschluesselung::class)->verschluesseln(self::MAILTEXT), $am);
        $bewerbung = new AutomatischeBewerbung($sichtung, $am);
        $bewerbung->geschrieben(Bewerbungsvorbereitung::pruefsumme(self::MAILTEXT), 4, 'Bewerbung als PHP-Entwickler (m/w/d)', false, false, $am);
        $bewerbung->abschliessen([], null, $am);
        $bewerbung->vorDemVersandWarten(Wartegrund::KeineBewerbungsadresse, $am);
        $this->em()->persist($anschreiben);
        $this->em()->persist($bewerbung);
        $this->em()->flush();
        $this->em()->clear();

        return $bewerbung;
    }

    private function lauf(): void
    {
        $this->em()->clear();
        self::getContainer()->get(Originalanzeigenlauf::class)->laufen(100);
        $this->em()->clear();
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

    private function uhr(string $zeit): void
    {
        self::mockTime(new \DateTimeImmutable($zeit, new \DateTimeZone('Europe/Berlin')));
    }

    /**
     * @param class-string $klasse
     */
    private function nachrichten(string $klasse): int
    {
        $async = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(ListableReceiverInterface::class, $async);

        return \count(array_filter([...$async->all()], static fn ($umschlag): bool => $umschlag->getMessage() instanceof $klasse));
    }

    private function workerArbeitet(): void
    {
        $async = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(ListableReceiverInterface::class, $async);
        foreach ([...$async->all()] as $umschlag) {
            $nachricht = $umschlag->getMessage();
            if ($nachricht instanceof WebseiteAbrufen) {
                self::getContainer()->get(WebseiteAbrufenMessageHandler::class)($nachricht);
            } elseif ($nachricht instanceof AdresssucheErneut) {
                self::getContainer()->get(AdresssucheErneutMessageHandler::class)($nachricht);
            }
            $async->ack($umschlag);
        }
        $this->em()->clear();
    }

    /**
     * @return array{id: string, art: mixed}
     */
    private function einzigerAuftrag(string $schluessel): array
    {
        $this->api('GET', '/api/abo/auftraege', $schluessel);
        $auftraege = $this->jsonAntwort()['auftraege'] ?? null;
        self::assertIsArray($auftraege);
        self::assertCount(1, $auftraege);
        self::assertIsArray($auftraege[0]);
        $id = $auftraege[0]['id'] ?? null;
        self::assertIsString($id);

        return ['id' => $id, 'art' => $auftraege[0]['art'] ?? null];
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
