<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Anzeige;
use App\Entity\Arbeitsmodell;
use App\Entity\Bewerbungsstand;
use App\Entity\Bewertung;
use App\Entity\Jobsuchender;
use App\Entity\Kandidatenprofil;
use App\Entity\QuellenLauf;
use App\Entity\QuellenLaufArt;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Entity\Suchprofil;
use App\Message\Heartbeat;
use App\Repository\EinstellungRepository;
use App\Service\Bewertung\Bewertungsantwort;
use App\Service\Sichtung\Sichtungsergebnis;
use App\Service\Suchprofil\SuchprofilAngaben;
use App\Service\Trefferliste\Trefferzeile;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\LlmBauen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;

/**
 * Trefferliste als Startseite (Konzept § 4.7 Punkt 1) mit Filtern und den Schnellaktionen „Interessant“ und
 * „Verwerfen“.
 */
final class TrefferlisteControllerTest extends WebTestCase
{
    use TestzustandZuruecksetzen;
    use JobsuchendeAnlegen;
    use LlmBauen;
    use ClockSensitiveTrait;

    private const string TAG1 = '2026-11-27 09:00:00';
    private const string TAG2 = '2026-11-28 09:00:00';
    private const string TAG3 = '2026-11-29 09:00:00';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    public function testOhneAnmeldungGehtEsZurAnmeldung(): void
    {
        $this->client->request('GET', '/');

        self::assertResponseRedirects('/anmelden');
    }

    public function testOhneJedenTrefferErsteSchritteStattDesFilterhinweises(): void
    {
        $this->anmelden('anna@example.org', apiKey: false);

        $crawler = $this->client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Treffer');
        self::assertSelectorTextContains('#erste-schritte h2', 'Erste Schritte');
        self::assertSelectorNotExists('#keine-treffer');
        self::assertSelectorNotExists('#trefferfilter');
        self::assertSame(
            [
                ['kandidatenprofil', false, '/kandidatenprofil'],
                ['suchprofil', false, '/suchprofile/neu'],
                ['api-key', false, '/einstellungen'],
                ['abruf', false, '/suchprofile'],
            ],
            self::schritte($crawler),
        );
        self::assertStringContainsString('Kandidatenprofil mit Wohnort und Lebenslauf', $crawler->filter('#schritt-kandidatenprofil')->text());
        self::assertStringContainsString('Suchprofil anlegen', $crawler->filter('#schritt-suchprofil')->text());
        self::assertStringContainsString('optional', $crawler->filter('#schritt-api-key')->text());
        self::assertStringContainsString('Bewertungen', $crawler->filter('#schritt-api-key')->text());
        self::assertStringContainsString('nächsten Abruf', $crawler->filter('#schritt-abruf')->text());
        self::assertStringContainsString('Keywords deiner aktiven Suchprofile', $crawler->filter('#schritt-abruf')->text());
        // Die Statusseite sehen laut ADR 0007 (E4) nur Admins: Kein Schritt verlinkt sie.
        self::assertSelectorNotExists('#erste-schritte a[href="/status"]');
    }

    public function testErledigteSchritteSindAbgehakt(): void
    {
        $anna = $this->anmelden('anna@example.org', apiKey: false);
        $this->wohnortSetzen($anna, 'Augsburg', 48.3705449, 10.8979522);
        $this->kandidatenprofilAnlegen($anna, self::TAG1);
        $this->suchprofilAnlegen($anna, 'PHP');
        $this->apiKeyHinterlegen($anna);

        $crawler = $this->client->request('GET', '/');

        self::assertSame(
            [
                ['kandidatenprofil', true, '/kandidatenprofil'],
                ['suchprofil', true, '/suchprofile/neu'],
                ['api-key', true, '/einstellungen'],
                ['abruf', false, '/suchprofile'],
            ],
            self::schritte($crawler),
        );
        self::assertStringContainsString('erledigt', $crawler->filter('#schritt-kandidatenprofil')->text());
        self::assertStringNotContainsString('erledigt', $crawler->filter('#schritt-abruf')->text());
    }

    public function testKandidatenprofilOhneWohnortIstNichtErledigt(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->kandidatenprofilAnlegen($anna, self::TAG1);

        $crawler = $this->client->request('GET', '/');

        self::assertSame(['kandidatenprofil', false, '/kandidatenprofil'], self::schritte($crawler)[0]);
        self::assertStringContainsString('Wohnort fehlt', $crawler->filter('#schritt-kandidatenprofil')->text());
        self::assertStringNotContainsString('Lebenslauf fehlt', $crawler->filter('#schritt-kandidatenprofil')->text());
    }

    public function testWohnortOhneGefundeneKoordinatenIstNichtErledigt(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->wohnortSetzen($anna, 'Nirgendwo');
        $this->kandidatenprofilAnlegen($anna, self::TAG1);

        $crawler = $this->client->request('GET', '/');

        self::assertSame(['kandidatenprofil', false, '/kandidatenprofil'], self::schritte($crawler)[0]);
        self::assertStringContainsString('Wohnort fehlt', $crawler->filter('#schritt-kandidatenprofil')->text());
    }

    public function testWohnortOhneLebenslaufIstNichtErledigt(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->wohnortSetzen($anna, 'Augsburg', 48.3705449, 10.8979522);
        $this->kandidatenprofilAnlegen($anna, self::TAG1, lebenslauf: "  \n ");

        $crawler = $this->client->request('GET', '/');

        self::assertSame(['kandidatenprofil', false, '/kandidatenprofil'], self::schritte($crawler)[0]);
        self::assertStringContainsString('Lebenslauf fehlt', $crawler->filter('#schritt-kandidatenprofil')->text());
        self::assertStringNotContainsString('Wohnort fehlt', $crawler->filter('#schritt-kandidatenprofil')->text());
    }

    public function testNurDeaktivierteSuchprofileSindNichtErledigt(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $suchprofil = $this->suchprofilAnlegen($anna, 'PHP');
        $suchprofil->aktivSetzen(false, new \DateTimeImmutable(self::TAG2));
        $this->em()->flush();

        $crawler = $this->client->request('GET', '/');

        self::assertSame(['suchprofil', false, '/suchprofile'], self::schritte($crawler)[1]);
        self::assertSame('Suchprofil aktivieren', trim($crawler->filter('#schritt-suchprofil .schritt-kopf a')->text()));
        self::assertStringContainsString('deaktiviert', $crawler->filter('#schritt-suchprofil')->text());
    }

    public function testUngueltigerApiKeyIstNichtErledigt(): void
    {
        $anna = $this->anmelden('anna@example.org', apiKey: false);
        $this->apiKeyHinterlegen($anna);
        $anna->apiKeyUngueltigMarkieren(new \DateTimeImmutable(self::TAG2));
        $this->em()->flush();

        $crawler = $this->client->request('GET', '/');

        self::assertSame(['api-key', false, '/einstellungen'], self::schritte($crawler)[2]);
        self::assertStringContainsString('ungültig', $crawler->filter('#schritt-api-key')->text());
    }

    public function testNichtEntschluesselbarerApiKeyIstNichtErledigt(): void
    {
        $anna = $this->anmelden('anna@example.org', apiKey: false);
        $this->apiKeyNichtEntschluesselbar($anna, self::TAG1);

        $crawler = $this->client->request('GET', '/');

        self::assertSame(['api-key', false, '/einstellungen'], self::schritte($crawler)[2]);
        self::assertSame(
            'API-Key ungültig: Der gespeicherte Key lässt sich nicht mehr entschlüsseln. Bitte in den Einstellungen neu eingeben.',
            trim($crawler->filter('#schritt-api-key .schritt-fehlt')->text()),
        );
    }

    public function testOhneApiKeyNurOffenOhneHinweis(): void
    {
        $this->anmelden('anna@example.org', apiKey: false);

        $crawler = $this->client->request('GET', '/');

        // Was zu tun ist, sagt der Schritt selbst; ein Hinweis „Kein API-Key hinterlegt“ wäre doppelt
        self::assertSame(['api-key', false, '/einstellungen'], self::schritte($crawler)[2]);
        self::assertCount(0, $crawler->filter('#schritt-api-key .schritt-fehlt'));
    }

    public function testNenntDenZeitpunktDesNaechstenRegulaerenLaufs(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-12-11 10:00:00'));
        $this->anmelden('anna@example.org');
        $this->heartbeat('2026-12-11 09:57:00');

        $crawler = $this->client->request('GET', '/');

        // Fester Takt ab 00:30 Uhr alle 4 Stunden, auch ganz ohne bisherigen Quellenlauf
        self::assertStringContainsString('am 11.12.2026 um 12:30 Uhr, danach alle 4 Stunden', $crawler->filter('#schritt-abruf')->text());
        self::assertStringNotContainsString('Scheduler', $crawler->filter('#schritt-abruf')->text());
    }

    public function testLaeufeVonHandVerschiebenDenZeitpunktNicht(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-12-11 10:00:00'));
        $this->anmelden('anna@example.org');
        $this->heartbeat('2026-12-11 09:57:00');
        // app:ba:lauf speichert ebenfalls reguläre Läufe; der Scheduler behält seinen Takt
        $this->quellenlaufAnlegen(QuellenLaufArt::Regulaer, '2026-12-11 09:47:00');
        $this->quellenlaufAnlegen(QuellenLaufArt::VollAbgleich, '2026-12-11 09:30:00');

        $crawler = $this->client->request('GET', '/');

        self::assertStringContainsString('am 11.12.2026 um 12:30 Uhr', $crawler->filter('#schritt-abruf')->text());
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function schedulerSteht(): iterable
    {
        yield 'noch nie ein Heartbeat' => [null];
        yield 'Heartbeat überfällig' => ['2026-12-11 09:44:00'];
    }

    #[DataProvider('schedulerSteht')]
    public function testOhneLaufendenSchedulerKeinZeitpunkt(?string $letzterHeartbeat): void
    {
        self::mockTime(new \DateTimeImmutable('2026-12-11 10:00:00'));
        $this->anmelden('anna@example.org');
        if (null !== $letzterHeartbeat) {
            $this->heartbeat($letzterHeartbeat);
        }

        $crawler = $this->client->request('GET', '/');

        $text = $crawler->filter('#schritt-abruf')->text();
        self::assertStringContainsString('Scheduler oder Worker laufen gerade nicht', $text);
        self::assertStringNotContainsString(' Uhr', $text);
        self::assertCount(1, $crawler->filter('#schritt-abruf .schritt-fehlt'));
    }

    public function testFremdeTrefferUndSichtungenOhneTrefferZaehlenNichtAlsTreffer(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $bert = $this->jobsuchendenAnlegen('bert@example.org');
        $this->trefferAnlegen($bert, $this->stelleAnlegen('Berts Treffer'), self::TAG1);
        $this->sichtungAnlegen($anna, $this->stelleAnlegen('Gescheitert'), self::TAG1, new Sichtungsergebnis([], []));

        $this->client->request('GET', '/');

        self::assertSelectorExists('#erste-schritte');
        self::assertSelectorNotExists('#keine-treffer');
    }

    public function testMitTrefferAberLeeremFilterergebnisBleibtDerBisherigeHinweis(): void
    {
        $anna = $this->anmelden('anna@example.org');
        // Standardfilter ist „Neu“: der verworfene Treffer erscheint nicht, ist aber ein Treffer
        $this->trefferAnlegen($anna, $this->stelleAnlegen('Verworfen'), self::TAG1, stand: Bewerbungsstand::Verworfen);

        $this->client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#keine-treffer', 'Keine Treffer mit diesen Filtern.');
        self::assertSelectorNotExists('#erste-schritte');
        self::assertSelectorExists('#trefferfilter');
    }

    public function testZeigtDieAngabenEinesTreffers(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->wohnortSetzen($anna, 'Augsburg', 48.3705449, 10.8979522);
        $stelle = $this->stelleAnlegen('PHP-Entwickler (m/w/d)', 'Beispiel GmbH', function (Stelle $stelle): void {
            $stelle->ortHinzufuegen('Mannheim', '68161', 49.4874592, 8.4660395);
            $stelle->ortHinzufuegen('München', '81673', 48.132639, 11.615427);
            $stelle->setArbeitsmodell(Arbeitsmodell::HomeofficeMoeglich);
            $stelle->setGehalt(31200, 41600, true);
        });
        $this->anzeigeAnlegen($stelle, 'ba', '10001-1', 'https://www.arbeitsagentur.de/jobsuche/jobdetail/10001-1');
        $sichtung = $this->trefferAnlegen($anna, $stelle, self::TAG3, entfernungKm: 59);

        $crawler = $this->client->request('GET', '/');

        self::assertResponseIsSuccessful();
        $treffer = $crawler->filter('#treffer-'.$sichtung->getId());
        self::assertCount(1, $treffer);
        self::assertSame('PHP-Entwickler (m/w/d)', trim($treffer->filter('.treffer-titel')->text()));
        self::assertSame('Beispiel GmbH', trim($treffer->filter('.treffer-firma')->text()));
        self::assertStringContainsString('München', $treffer->filter('.treffer-ort')->text());
        self::assertStringContainsString('59 km', $treffer->filter('.treffer-ort')->text());
        self::assertStringContainsString('+ 1 weiterer Ort', $treffer->filter('.treffer-ort')->text());
        self::assertStringContainsString('Homeoffice möglich', $treffer->filter('.treffer-arbeitsmodell')->text());
        self::assertSame('31.200–41.600 € (hochgerechnet)', trim($treffer->filter('.treffer-gehalt')->text()));
        self::assertStringContainsString('29.11.2026', $treffer->filter('.treffer-seit')->text());
        $link = $treffer->filter('.treffer-quellen a');
        self::assertSame('BA', trim($link->text()));
        self::assertSame('https://www.arbeitsagentur.de/jobsuche/jobdetail/10001-1', $link->attr('href'));
    }

    public function testOhneEntfernungUndGehaltStehenPlatzhalter(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $stelle = $this->stelleAnlegen('Backend-Entwickler', 'Beispiel GmbH', static function (Stelle $stelle): void {
            $stelle->ortHinzufuegen('Hamburg', null, null, null);
        });
        $sichtung = $this->trefferAnlegen($anna, $stelle, self::TAG3);

        $treffer = $this->client->request('GET', '/')->filter('#treffer-'.$sichtung->getId());

        self::assertSame('Hamburg', trim($treffer->filter('.treffer-ort')->text()));
        self::assertStringContainsString('unbekannt', $treffer->filter('.treffer-arbeitsmodell')->text());
        self::assertSame('–', trim($treffer->filter('.treffer-gehalt')->text()));
    }

    public function testJedeQuelleMitLinkZurAnzeige(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $stelle = $this->stelleAnlegen('PHP-Entwickler', 'Beispiel GmbH');
        $this->anzeigeAnlegen($stelle, 'ba', '10001-1', 'https://ba.example.org/1');
        $this->anzeigeAnlegen($stelle, 'arbeitnow', 'php-entwickler', 'https://arbeitnow.example.org/php');
        $this->anzeigeAnlegen($stelle, 'ba', '10001-2', 'https://ba.example.org/2', verschwunden: true);
        $sichtung = $this->trefferAnlegen($anna, $stelle, self::TAG3);

        $links = $this->client->request('GET', '/')->filter('#treffer-'.$sichtung->getId().' .treffer-quellen a');

        self::assertSame(
            [['BA', 'https://ba.example.org/1'], ['Arbeitnow', 'https://arbeitnow.example.org/php']],
            $links->each(static fn (Crawler $a): array => [trim($a->text()), (string) $a->attr('href')]),
        );
    }

    public function testNeuesteTrefferZuerst(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->trefferAnlegen($anna, $this->stelleAnlegen('Mittlerer'), self::TAG2);
        $this->trefferAnlegen($anna, $this->stelleAnlegen('Neuester'), self::TAG3);
        $this->trefferAnlegen($anna, $this->stelleAnlegen('Ältester'), self::TAG1);

        self::assertSame(['Neuester', 'Mittlerer', 'Ältester'], $this->titel('/'));
    }

    public function testFremdeTrefferUndSichtungenOhneTrefferSindNieZuSehen(): void
    {
        $bernd = $this->jobsuchendenAnlegen('bernd@example.org');
        $berndsSuchprofil = $this->suchprofilAnlegen($bernd, 'Bernds Suche');
        $stelle = $this->stelleAnlegen('Gemeinsame Stelle');
        $this->trefferAnlegen($bernd, $this->stelleAnlegen('Bernds Treffer'), self::TAG3, [(int) $berndsSuchprofil->getId()]);
        $this->trefferAnlegen($bernd, $stelle, self::TAG3, [(int) $berndsSuchprofil->getId()]);

        $anna = $this->anmelden('anna@example.org');
        $this->trefferAnlegen($anna, $stelle, self::TAG2);
        $this->sichtungAnlegen($anna, $this->stelleAnlegen('Gescheitert'), self::TAG3, new Sichtungsergebnis([], []));

        self::assertSame(['Gemeinsame Stelle'], $this->titel('/'));
        self::assertSame(['Gemeinsame Stelle'], $this->titel('/?stand=alle&nicht_mehr_ausgeschrieben=1'));
        self::assertSame(['Gemeinsame Stelle'], $this->titel('/?stand=alle&suchprofil='.$berndsSuchprofil->getId()));
    }

    public function testStandardfilterIstNeu(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->trefferAnlegen($anna, $this->stelleAnlegen('Neu'), self::TAG1);
        $this->trefferAnlegen($anna, $this->stelleAnlegen('Interessant'), self::TAG2, stand: Bewerbungsstand::Interessant);
        $this->trefferAnlegen($anna, $this->stelleAnlegen('Beworben'), self::TAG3, stand: Bewerbungsstand::Beworben);

        self::assertSame(['Neu'], $this->titel('/'));
        self::assertSame('neu', $this->client->getCrawler()->filter('select[name="stand"] option[selected]')->attr('value'));
        self::assertSame(['Interessant'], $this->titel('/?stand=interessant'));
        self::assertSame(['Beworben', 'Interessant', 'Neu'], $this->titel('/?stand=alle'));
        self::assertSame(['Neu'], $this->titel('/?stand=unsinn'));
    }

    public function testFilterSuchprofil(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $php = $this->suchprofilAnlegen($anna, 'PHP');
        $java = $this->suchprofilAnlegen($anna, 'Java');
        $this->trefferAnlegen($anna, $this->stelleAnlegen('PHP-Stelle'), self::TAG1, [(int) $php->getId()]);
        $this->trefferAnlegen($anna, $this->stelleAnlegen('Java-Stelle'), self::TAG2, [(int) $java->getId()]);
        $this->trefferAnlegen($anna, $this->stelleAnlegen('Beides'), self::TAG3, [(int) $php->getId(), (int) $java->getId()]);

        self::assertSame(['Beides', 'Java-Stelle', 'PHP-Stelle'], $this->titel('/'));
        self::assertSame(['Beides', 'PHP-Stelle'], $this->titel('/?suchprofil='.$php->getId()));
        self::assertSame(
            ['' => 'Alle Suchprofile', (string) $java->getId() => 'Java', (string) $php->getId() => 'PHP'],
            $this->optionen('suchprofil'),
        );
        self::assertSame(['Beides', 'Java-Stelle'], $this->titel('/?suchprofil='.$java->getId()));
        self::assertSame(['Beides', 'Java-Stelle', 'PHP-Stelle'], $this->titel('/?suchprofil=999999'));
    }

    public function testFilterArbeitsmodell(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->trefferAnlegen($anna, $this->stelleAnlegen('Remote', arbeitsmodell: Arbeitsmodell::Remote), self::TAG1);
        $this->trefferAnlegen($anna, $this->stelleAnlegen('Homeoffice', arbeitsmodell: Arbeitsmodell::HomeofficeMoeglich), self::TAG2);
        $this->trefferAnlegen($anna, $this->stelleAnlegen('Unbekannt'), self::TAG3);

        self::assertSame(['Unbekannt', 'Homeoffice', 'Remote'], $this->titel('/'));
        self::assertSame(['Homeoffice'], $this->titel('/?arbeitsmodell=homeoffice_moeglich'));
        self::assertSame(['Remote'], $this->titel('/?arbeitsmodell=remote'));
        self::assertSame(['Unbekannt'], $this->titel('/?arbeitsmodell=unbekannt'));
        self::assertSame([], $this->titel('/?arbeitsmodell=hybrid'));
    }

    public function testNichtMehrAusgeschriebeneTrefferBeiNeuUndInteressantStandardmaessigAusgeblendet(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->trefferAnlegen($anna, $this->stelleAnlegen('Neu, ausgeschrieben'), self::TAG1);
        $this->trefferAnlegen($anna, $this->stelleAnlegen('Neu, weg', nichtMehrAusgeschrieben: true), self::TAG2);
        $this->trefferAnlegen($anna, $this->stelleAnlegen('Interessant, weg', nichtMehrAusgeschrieben: true), self::TAG2, stand: Bewerbungsstand::Interessant);
        foreach ([Bewerbungsstand::Beworben, Bewerbungsstand::Gespraech, Bewerbungsstand::Angebot, Bewerbungsstand::Verworfen, Bewerbungsstand::Absage] as $stand) {
            $this->trefferAnlegen($anna, $this->stelleAnlegen($stand->bezeichnung().', weg', nichtMehrAusgeschrieben: true), self::TAG3, stand: $stand);
        }

        self::assertSame(['Neu, ausgeschrieben'], $this->titel('/'));
        self::assertSame([], $this->titel('/?stand=interessant'));
        self::assertSame(['Beworben, weg'], $this->titel('/?stand=beworben'));
        self::assertSame(['Absage, weg', 'Verworfen, weg', 'Angebot, weg', 'Gespräch, weg', 'Beworben, weg', 'Neu, ausgeschrieben'], $this->titel('/?stand=alle'));

        self::assertSame(['Neu, weg', 'Neu, ausgeschrieben'], $this->titel('/?nicht_mehr_ausgeschrieben=1'));
        self::assertSame(['Interessant, weg'], $this->titel('/?stand=interessant&nicht_mehr_ausgeschrieben=1'));
        self::assertCount(8, $this->titel('/?stand=alle&nicht_mehr_ausgeschrieben=1'));
        self::assertStringContainsString('nicht mehr ausgeschrieben', $this->client->getCrawler()->filter('article.treffer')->eq(6)->text());
    }

    public function testHinweisWennDerTrefferDieSuchprofileNichtMehrErfuellt(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $erfuellt = $this->trefferAnlegen($anna, $this->stelleAnlegen('Erfüllt'), self::TAG1, stand: Bewerbungsstand::Interessant);
        $nichtMehr = $this->trefferAnlegen($anna, $this->stelleAnlegen('Erfüllt nicht mehr'), self::TAG2, stand: Bewerbungsstand::Interessant);
        $nichtMehr->ergebnisUebernehmen(new Sichtungsergebnis([], []), new \DateTimeImmutable(self::TAG3));
        $this->em()->flush();

        $crawler = $this->client->request('GET', '/?stand=interessant');

        self::assertCount(2, $crawler->filter('article.treffer'));
        self::assertCount(1, $crawler->filter('#treffer-'.$nichtMehr->getId().' .treffer-erfuellt-nicht-mehr'));
        self::assertStringContainsString('erfüllt Suchprofile nicht mehr', $crawler->filter('#treffer-'.$nichtMehr->getId())->text());
        self::assertCount(0, $crawler->filter('#treffer-'.$erfuellt->getId().' .treffer-erfuellt-nicht-mehr'));
    }

    public function testBlaettertNachFuenfzigTreffern(): void
    {
        $anna = $this->anmelden('anna@example.org');
        for ($i = 1; $i <= 51; ++$i) {
            $this->trefferAnlegen($anna, $this->stelleAnlegen(\sprintf('Stelle %02d', $i)), \sprintf('2026-11-29 %02d:%02d:00', intdiv($i, 60), $i % 60));
        }

        $erste = $this->titel('/');
        self::assertCount(50, $erste);
        self::assertSame('Stelle 51', $erste[0]);
        self::assertStringContainsString('51 Treffer', $this->client->getCrawler()->filter('#trefferzahl')->text());
        self::assertSame(['Stelle 01'], $this->titel('/?seite=2'));
        self::assertSame(['Stelle 01'], $this->titel('/?seite=99'));
    }

    public function testSeitennavigationZeigtSeitenzahlenUndBehaeltDieFilter(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $php = $this->suchprofilAnlegen($anna, 'PHP');
        for ($i = 1; $i <= 101; ++$i) {
            $this->trefferAnlegen($anna, $this->stelleAnlegen(\sprintf('Stelle %03d', $i), arbeitsmodell: Arbeitsmodell::Remote), \sprintf('2026-11-29 %02d:%02d:00', intdiv($i, 60), $i % 60), [(int) $php->getId()], Bewerbungsstand::Interessant);
        }
        $filter = '/?suchprofil='.$php->getId().'&stand=interessant&arbeitsmodell=remote&nicht_mehr_ausgeschrieben=1';

        $crawler = $this->client->request('GET', $filter.'&seite=2');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('nav.seiten'));
        self::assertSame([
            ['← zurück', $filter],
            ['1', $filter],
            ['3', $filter.'&seite=3'],
            ['weiter →', $filter.'&seite=3'],
        ], self::seitenlinks($crawler));
        self::assertSame('Seite 2', $crawler->filter('nav.seiten .seiten-aktuell[aria-current="page"]')->text());
    }

    public function testOhneZweiteSeiteKeineSeitennavigation(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->trefferAnlegen($anna, $this->stelleAnlegen('PHP-Entwickler'), self::TAG3);

        $crawler = $this->client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('nav.seiten'));
    }

    public function testInteressant(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $sichtung = $this->trefferAnlegen($anna, $this->stelleAnlegen('PHP-Entwickler', 'Beispiel GmbH'), self::TAG3);
        $this->client->request('GET', '/');

        $this->client->submit($this->client->getCrawler()->filter('#treffer-'.$sichtung->getId().' form.aktion-interessant')->form());

        self::assertResponseRedirects('/', 303);
        $gespeichert = $this->neuGeladen($sichtung);
        self::assertSame(Bewerbungsstand::Interessant, $gespeichert->getBewerbungsstand());
        self::assertSame(
            [[null, Bewerbungsstand::Neu], [Bewerbungsstand::Neu, Bewerbungsstand::Interessant]],
            array_map(static fn ($e): array => [$e->getVon(), $e->getNach()], $gespeichert->getVerlauf()),
        );
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.erfolg', '„PHP-Entwickler“ bei Beispiel GmbH ist jetzt interessant.');
        self::assertSame([], $this->titel('/'));
    }

    public function testVerwerfenMitVerwerfgrund(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $sichtung = $this->trefferAnlegen($anna, $this->stelleAnlegen('PHP-Entwickler', 'Beispiel GmbH'), self::TAG3);
        $this->client->request('GET', '/');

        $formular = $this->client->getCrawler()->filter('#treffer-'.$sichtung->getId().' form.aktion-verwerfen')->form();
        $this->client->submit($formular, ['verwerfgrund' => '  Zu weit weg ']);

        self::assertResponseRedirects('/', 303);
        $gespeichert = $this->neuGeladen($sichtung);
        self::assertSame(Bewerbungsstand::Verworfen, $gespeichert->getBewerbungsstand());
        self::assertSame('Zu weit weg', $gespeichert->getVerwerfgrund());
        self::assertCount(2, $gespeichert->getVerlauf());
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.erfolg', '„PHP-Entwickler“ bei Beispiel GmbH ist verworfen.');
    }

    public function testVerwerfenOhneVerwerfgrund(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $sichtung = $this->trefferAnlegen($anna, $this->stelleAnlegen('PHP-Entwickler'), self::TAG3);
        $this->client->request('GET', '/');

        $this->client->submit($this->client->getCrawler()->filter('#treffer-'.$sichtung->getId().' form.aktion-verwerfen')->form());

        self::assertResponseRedirects('/', 303);
        $gespeichert = $this->neuGeladen($sichtung);
        self::assertSame(Bewerbungsstand::Verworfen, $gespeichert->getBewerbungsstand());
        self::assertNull($gespeichert->getVerwerfgrund());
    }

    public function testNachDerSchnellaktionBleibenDieFilter(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $php = $this->suchprofilAnlegen($anna, 'PHP');
        $sichtung = $this->trefferAnlegen($anna, $this->stelleAnlegen('PHP-Entwickler', arbeitsmodell: Arbeitsmodell::Remote), self::TAG3, [(int) $php->getId()]);
        $this->client->request('GET', '/?stand=neu&suchprofil='.$php->getId().'&arbeitsmodell=remote&nicht_mehr_ausgeschrieben=1&seite=1');

        $this->client->submit($this->client->getCrawler()->filter('#treffer-'.$sichtung->getId().' form.aktion-interessant')->form());

        self::assertResponseRedirects('/?suchprofil='.$php->getId().'&arbeitsmodell=remote&nicht_mehr_ausgeschrieben=1', 303);
    }

    public function testSchnellaktionenBrauchenEinGueltigesCsrfToken(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $sichtung = $this->trefferAnlegen($anna, $this->stelleAnlegen('PHP-Entwickler'), self::TAG3);

        $this->client->request('POST', '/treffer/'.$sichtung->getId().'/interessant', ['_token' => 'falsch']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/treffer/'.$sichtung->getId().'/verwerfen', ['_token' => 'falsch', 'verwerfgrund' => 'egal']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/treffer/'.$sichtung->getId().'/verwerfen');
        self::assertResponseStatusCodeSame(403);

        $gespeichert = $this->neuGeladen($sichtung);
        self::assertSame(Bewerbungsstand::Neu, $gespeichert->getBewerbungsstand());
        self::assertCount(1, $gespeichert->getVerlauf());
    }

    public function testFremderTrefferErgibt404(): void
    {
        $bernd = $this->jobsuchendenAnlegen('bernd@example.org');
        $berndsTreffer = $this->trefferAnlegen($bernd, $this->stelleAnlegen('Bernds Treffer'), self::TAG3);
        $anna = $this->anmelden('anna@example.org');
        $annasTreffer = $this->trefferAnlegen($anna, $this->stelleAnlegen('Annas Treffer'), self::TAG3);
        $crawler = $this->client->request('GET', '/');
        $interessantToken = (string) $crawler->filter('#treffer-'.$annasTreffer->getId().' form.aktion-interessant input[name="_token"]')->attr('value');
        $verwerfenToken = (string) $crawler->filter('#treffer-'.$annasTreffer->getId().' form.aktion-verwerfen input[name="_token"]')->attr('value');

        $this->client->request('POST', '/treffer/'.$berndsTreffer->getId().'/interessant', ['_token' => $interessantToken]);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('POST', '/treffer/'.$berndsTreffer->getId().'/verwerfen', ['_token' => $verwerfenToken]);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('POST', '/treffer/999999/interessant', ['_token' => $interessantToken]);
        self::assertResponseStatusCodeSame(404);

        self::assertSame(Bewerbungsstand::Neu, $this->neuGeladen($berndsTreffer)->getBewerbungsstand());
    }

    public function testSichtungOhneTrefferErgibt404(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $treffer = $this->trefferAnlegen($anna, $this->stelleAnlegen('Treffer'), self::TAG3);
        $gescheitert = $this->sichtungAnlegen($anna, $this->stelleAnlegen('Gescheitert'), self::TAG3, new Sichtungsergebnis([], []));
        $token = (string) $this->client->request('GET', '/')->filter('#treffer-'.$treffer->getId().' form.aktion-interessant input[name="_token"]')->attr('value');

        $this->client->request('POST', '/treffer/'.$gescheitert->getId().'/interessant', ['_token' => $token]);

        self::assertResponseStatusCodeSame(404);
        self::assertNull($this->neuGeladen($gescheitert)->getBewerbungsstand());
    }

    public function testZeigtScoreKurzbegruendungTechStackUndGehaltAusText(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $sichtung = $this->trefferAnlegen($anna, $this->stelleAnlegen('PHP-Entwickler'), self::TAG3);
        $begruendung = 'Symfony-Erfahrung ist direkt gefragt, hybrid mit zwei Tagen im Büro. '.str_repeat('Weitere Einzelheiten zur Einschätzung. ', 10).'ENDE';
        $this->bewertungAnlegen($sichtung, 78, self::TAG3, $begruendung, ['gehalt_min' => 55000, 'gehalt_max' => 65000, 'tech_stack' => ['Symfony', 'Vue.js', 'Docker']]);

        $treffer = $this->client->request('GET', '/')->filter('#treffer-'.$sichtung->getId());

        self::assertSame('Score 78', trim($treffer->filter('.treffer-score')->text()));
        $kurz = trim($treffer->filter('.treffer-begruendung')->text());
        self::assertStringStartsWith('Symfony-Erfahrung ist direkt gefragt, hybrid mit zwei Tagen im Büro.', $kurz);
        self::assertStringEndsWith('…', $kurz);
        self::assertStringNotContainsString('ENDE', $kurz);
        self::assertLessThanOrEqual(Trefferzeile::KURZBEGRUENDUNG_ZEICHEN + 1, mb_strlen($kurz));
        self::assertSame('Symfony, Vue.js, Docker', trim($treffer->filter('.treffer-tech-stack')->text()));
        self::assertSame('55.000–65.000 € (aus Text)', trim($treffer->filter('.treffer-gehalt')->text()));
    }

    public function testKurzeBegruendungBleibtGanz(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $sichtung = $this->trefferAnlegen($anna, $this->stelleAnlegen('PHP-Entwickler'), self::TAG3);
        $this->bewertungAnlegen($sichtung, 60, self::TAG3, 'Passt fachlich, aber weit weg.');

        $treffer = $this->client->request('GET', '/')->filter('#treffer-'.$sichtung->getId());

        self::assertSame('Passt fachlich, aber weit weg.', trim($treffer->filter('.treffer-begruendung')->text()));
        self::assertSame('–', trim($treffer->filter('.treffer-tech-stack')->text()));
        self::assertSame('–', trim($treffer->filter('.treffer-gehalt')->text()));
    }

    public function testGehaltDerQuelleGehtVorDemGehaltAusText(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $stelle = $this->stelleAnlegen('PHP-Entwickler', einrichten: static function (Stelle $stelle): void {
            $stelle->setGehalt(50000, 60000, false);
        });
        $sichtung = $this->trefferAnlegen($anna, $stelle, self::TAG3);
        $this->bewertungAnlegen($sichtung, 70, self::TAG3, ausText: ['gehalt_min' => 80000, 'gehalt_max' => 90000]);

        $treffer = $this->client->request('GET', '/')->filter('#treffer-'.$sichtung->getId());

        self::assertSame('50.000–60.000 €', trim($treffer->filter('.treffer-gehalt')->text()));
    }

    public function testOhneBewertungNochNichtBewertet(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $sichtung = $this->trefferAnlegen($anna, $this->stelleAnlegen('PHP-Entwickler'), self::TAG3);

        $treffer = $this->client->request('GET', '/')->filter('#treffer-'.$sichtung->getId());

        self::assertSame('noch nicht bewertet', trim($treffer->filter('.treffer-score')->text()));
        self::assertCount(0, $treffer->filter('.treffer-begruendung'));
        self::assertSame('–', trim($treffer->filter('.treffer-tech-stack')->text()));
    }

    public function testZeigtDieAktuelleBewertung(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $sichtung = $this->trefferAnlegen($anna, $this->stelleAnlegen('PHP-Entwickler'), self::TAG1);
        $this->bewertungAnlegen($sichtung, 40, self::TAG1, 'Alte Einschätzung.');
        $this->bewertungAnlegen($sichtung, 85, self::TAG2, 'Neue Einschätzung.');

        $treffer = $this->client->request('GET', '/')->filter('#treffer-'.$sichtung->getId());

        self::assertSame('Score 85', trim($treffer->filter('.treffer-score')->text()));
        self::assertSame('Neue Einschätzung.', trim($treffer->filter('.treffer-begruendung')->text()));
    }

    public function testStandardsortierungScoreAbsteigendOhneBewertungUnten(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->bewertungAnlegen($this->trefferAnlegen($anna, $this->stelleAnlegen('Score 50'), self::TAG3), 50, self::TAG3);
        $this->trefferAnlegen($anna, $this->stelleAnlegen('Unbewertet alt'), self::TAG1);
        $this->bewertungAnlegen($this->trefferAnlegen($anna, $this->stelleAnlegen('Score 90'), self::TAG1), 90, self::TAG1);
        $this->trefferAnlegen($anna, $this->stelleAnlegen('Unbewertet neu'), self::TAG3);
        $alt = $this->trefferAnlegen($anna, $this->stelleAnlegen('Score 70, vorher 95'), self::TAG2);
        $this->bewertungAnlegen($alt, 95, self::TAG1);
        $this->bewertungAnlegen($alt, 70, self::TAG2);

        self::assertSame(['Score 90', 'Score 70, vorher 95', 'Score 50', 'Unbewertet neu', 'Unbewertet alt'], $this->titel('/'));
        self::assertSame('score', $this->client->getCrawler()->filter('select[name="sortierung"] option[selected]')->attr('value'));
        self::assertSame(['Score 90', 'Score 70, vorher 95', 'Score 50', 'Unbewertet neu', 'Unbewertet alt'], $this->titel('/?sortierung=unsinn'));
    }

    public function testUmschaltbarAufNeuesteZuerst(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->bewertungAnlegen($this->trefferAnlegen($anna, $this->stelleAnlegen('Score 90, alt'), self::TAG1), 90, self::TAG1);
        $this->trefferAnlegen($anna, $this->stelleAnlegen('Unbewertet, neu'), self::TAG3);
        $this->bewertungAnlegen($this->trefferAnlegen($anna, $this->stelleAnlegen('Score 50, mittel'), self::TAG2), 50, self::TAG2);

        self::assertSame(['Unbewertet, neu', 'Score 50, mittel', 'Score 90, alt'], $this->titel('/?sortierung=neueste'));
        self::assertSame('neueste', $this->client->getCrawler()->filter('select[name="sortierung"] option[selected]')->attr('value'));
        self::assertSame(
            ['score' => 'Score (beste zuerst)', 'neueste' => 'neueste zuerst'],
            $this->optionen('sortierung'),
        );
    }

    public function testSortierungBleibtBeimBlaetternUndFiltern(): void
    {
        $anna = $this->anmelden('anna@example.org');
        for ($i = 1; $i <= 51; ++$i) {
            $sichtung = $this->trefferAnlegen($anna, $this->stelleAnlegen(\sprintf('Stelle %02d', $i)), \sprintf('2026-11-29 %02d:%02d:00', intdiv($i, 60), $i % 60));
            // Je neuer, desto schlechter: Nach Score stünde Stelle 01 vorn, nach „neueste zuerst“ Stelle 51.
            $this->bewertungAnlegen($sichtung, 100 - $i, self::TAG3);
        }

        $crawler = $this->client->request('GET', '/?sortierung=neueste&mindest_score=10');

        self::assertSame('Stelle 51', trim($crawler->filter('article.treffer .treffer-titel')->first()->text()));
        // Blättern: Die Links der Seitennavigation behalten Sortierung und Mindest-Score.
        self::assertSame([['2', '/?sortierung=neueste&mindest_score=10&seite=2'], ['weiter →', '/?sortierung=neueste&mindest_score=10&seite=2']], self::seitenlinks($crawler));
        self::assertSame(['Stelle 01'], $this->titel('/?sortierung=neueste&mindest_score=10&seite=2'));

        // Filtern: Das Filterformular schickt die gewählte Sortierung mit.
        $formular = $this->client->request('GET', '/?sortierung=neueste')->filter('#trefferfilter')->form();
        $sortierung = $formular->get('sortierung');
        self::assertInstanceOf(ChoiceFormField::class, $sortierung);
        self::assertSame('neueste', $sortierung->getValue());
        $this->client->submit($formular, ['stand' => 'alle']);
        self::assertSame('Stelle 51', trim($this->client->getCrawler()->filter('article.treffer .treffer-titel')->first()->text()));

        // Schnellaktion: Danach geht es mit derselben Sortierung zurück zur Liste.
        $erste = $this->client->request('GET', '/?sortierung=neueste&mindest_score=10')->filter('article.treffer')->first();
        $this->client->submit($erste->filter('form.aktion-interessant')->form());
        self::assertResponseRedirects('/?sortierung=neueste&mindest_score=10', 303);
    }

    public function testFilterMindestScoreLaesstTrefferOhneBewertungSichtbar(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->bewertungAnlegen($this->trefferAnlegen($anna, $this->stelleAnlegen('Score 80'), self::TAG1), 80, self::TAG1);
        $this->bewertungAnlegen($this->trefferAnlegen($anna, $this->stelleAnlegen('Score 70'), self::TAG1), 70, self::TAG1);
        $this->bewertungAnlegen($this->trefferAnlegen($anna, $this->stelleAnlegen('Score 69'), self::TAG1), 69, self::TAG1);
        $this->trefferAnlegen($anna, $this->stelleAnlegen('Unbewertet'), self::TAG2);
        $frueherGut = $this->trefferAnlegen($anna, $this->stelleAnlegen('Jetzt 30, vorher 90'), self::TAG1);
        $this->bewertungAnlegen($frueherGut, 90, self::TAG1);
        $this->bewertungAnlegen($frueherGut, 30, self::TAG2);

        self::assertSame(['Score 80', 'Score 70', 'Unbewertet'], $this->titel('/?mindest_score=70'));
        self::assertSame('70', $this->client->getCrawler()->filter('#filter-mindest-score')->attr('value'));
        self::assertCount(5, $this->titel('/?mindest_score='));
        self::assertCount(5, $this->titel('/?mindest_score=unsinn'));
        self::assertSame(['Unbewertet'], $this->titel('/?mindest_score=100'));
        self::assertCount(5, $this->titel('/?mindest_score=101'));
    }

    public function testAngabenAusTextAendernKeinenFilter(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $sichtung = $this->trefferAnlegen($anna, $this->stelleAnlegen('PHP-Entwickler'), self::TAG3);
        $this->bewertungAnlegen($sichtung, 70, self::TAG3, ausText: ['arbeitsmodell' => 'remote', 'gehalt_min' => 90000, 'gehalt_max' => 95000]);

        self::assertSame([], $this->titel('/?arbeitsmodell=remote'));
        self::assertSame(['PHP-Entwickler'], $this->titel('/?arbeitsmodell=unbekannt'));
        self::assertStringContainsString('unbekannt', $this->client->getCrawler()->filter('#treffer-'.$sichtung->getId().' .treffer-arbeitsmodell')->text());
    }

    public function testHinweisWennDasKandidatenprofilNachBewertungenGeaendertWurde(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->kandidatenprofilAnlegen($anna, self::TAG2);
        $this->bewertungAnlegen($this->trefferAnlegen($anna, $this->stelleAnlegen('Neu, alt bewertet'), self::TAG1), 60, self::TAG1);
        $interessant = $this->trefferAnlegen($anna, $this->stelleAnlegen('Interessant, alt bewertet'), self::TAG1, stand: Bewerbungsstand::Interessant);
        $this->bewertungAnlegen($interessant, 60, self::TAG1);
        $this->bewertungAnlegen($this->trefferAnlegen($anna, $this->stelleAnlegen('Neu, neu bewertet'), self::TAG1), 60, self::TAG3);
        $nachbewertet = $this->trefferAnlegen($anna, $this->stelleAnlegen('Neu, alt und neu bewertet'), self::TAG1);
        $this->bewertungAnlegen($nachbewertet, 60, self::TAG1);
        $this->bewertungAnlegen($nachbewertet, 65, self::TAG3);
        $this->bewertungAnlegen($this->trefferAnlegen($anna, $this->stelleAnlegen('Beworben, alt bewertet'), self::TAG1, stand: Bewerbungsstand::Beworben), 60, self::TAG1);
        $this->trefferAnlegen($anna, $this->stelleAnlegen('Neu, unbewertet'), self::TAG1);
        $bernd = $this->jobsuchendenAnlegen('bernd@example.org');
        $this->bewertungAnlegen($this->trefferAnlegen($bernd, $this->stelleAnlegen('Bernds Treffer'), self::TAG1), 60, self::TAG1);

        $crawler = $this->client->request('GET', '/');

        $hinweis = $crawler->filter('#kandidatenprofil-geaendert');
        self::assertCount(1, $hinweis);
        self::assertStringContainsString('Kandidatenprofil seit 2 Bewertungen geändert', $hinweis->text());
        self::assertSame('alle offenen neu bewerten', trim($hinweis->filter('#alle-neu-bewerten')->text()));
    }

    public function testHinweisMitEinerBewertungImSingular(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->kandidatenprofilAnlegen($anna, self::TAG2);
        $this->bewertungAnlegen($this->trefferAnlegen($anna, $this->stelleAnlegen('Neu, alt bewertet'), self::TAG1), 60, self::TAG1);

        $crawler = $this->client->request('GET', '/');

        self::assertStringContainsString('Kandidatenprofil seit 1 Bewertung geändert', $crawler->filter('#kandidatenprofil-geaendert')->text());
    }

    public function testKeinHinweisOhneVeralteteBewertung(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->bewertungAnlegen($this->trefferAnlegen($anna, $this->stelleAnlegen('Ohne Kandidatenprofil'), self::TAG1), 60, self::TAG1);
        self::assertCount(0, $this->client->request('GET', '/')->filter('#kandidatenprofil-geaendert'));

        $this->kandidatenprofilAnlegen($anna, self::TAG1);
        $this->bewertungAnlegen($this->trefferAnlegen($anna, $this->stelleAnlegen('Danach bewertet'), self::TAG1), 60, self::TAG2);
        self::assertCount(0, $this->client->request('GET', '/')->filter('#kandidatenprofil-geaendert'));
    }

    public function testOhneApiKeyStattNochNichtBewertetDerHinweisMitLinkZuDenEinstellungen(): void
    {
        $anna = $this->anmelden('anna@example.org', apiKey: false);
        $sichtung = $this->trefferAnlegen($anna, $this->stelleAnlegen('PHP-Entwickler'), self::TAG3);

        $treffer = $this->client->request('GET', '/')->filter('#treffer-'.$sichtung->getId());

        $hinweis = $treffer->filter('.treffer-score');
        self::assertSame('Bewertung aus: kein API-Key hinterlegt', trim($hinweis->text()));
        self::assertSame('a', $hinweis->nodeName());
        self::assertSame('/einstellungen', $hinweis->attr('href'));
        self::assertStringNotContainsString('noch nicht bewertet', $treffer->text());
    }

    public function testMitUngueltigemApiKeyDerHinweisApiKeyUngueltig(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->apiKeyAlsUngueltigMarkieren($anna, new \DateTimeImmutable(self::TAG2));
        $sichtung = $this->trefferAnlegen($anna, $this->stelleAnlegen('PHP-Entwickler'), self::TAG3);

        $hinweis = $this->client->request('GET', '/')->filter('#treffer-'.$sichtung->getId().' .treffer-score');

        self::assertSame('Bewertung aus: API-Key ungültig', trim($hinweis->text()));
        self::assertSame('/einstellungen', $hinweis->attr('href'));
    }

    public function testEinNichtEntschluesselbarerKeyGiltWieEinUngueltiger(): void
    {
        $anna = $this->anmelden('anna@example.org', apiKey: false);
        $this->apiKeyNichtEntschluesselbar($anna, self::TAG1);
        $sichtung = $this->trefferAnlegen($anna, $this->stelleAnlegen('PHP-Entwickler'), self::TAG3);

        $hinweis = $this->client->request('GET', '/')->filter('#treffer-'.$sichtung->getId().' .treffer-score');

        self::assertSame('Bewertung aus: API-Key ungültig', trim($hinweis->text()));
    }

    public function testVorhandeneBewertungenBleibenOhneUndMitUngueltigemKeySichtbar(): void
    {
        $anna = $this->anmelden('anna@example.org', apiKey: false);
        $bewertet = $this->trefferAnlegen($anna, $this->stelleAnlegen('Bewertet'), self::TAG2);
        $this->bewertungAnlegen($bewertet, 81, self::TAG2, 'Passt gut.', ['tech_stack' => ['Symfony']]);
        $unbewertet = $this->trefferAnlegen($anna, $this->stelleAnlegen('Unbewertet'), self::TAG3);

        foreach (['ohne Key', 'mit ungültigem Key', 'mit nicht entschlüsselbarem Key'] as $fall) {
            if ('mit ungültigem Key' === $fall) {
                $this->apiKeyHinterlegen($anna);
                $this->apiKeyAlsUngueltigMarkieren($anna, new \DateTimeImmutable(self::TAG3));
            } elseif ('mit nicht entschlüsselbarem Key' === $fall) {
                $this->apiKeyNichtEntschluesselbar($anna);
            }
            $crawler = $this->client->request('GET', '/');

            $treffer = $crawler->filter('#treffer-'.$bewertet->getId());
            self::assertSame('Score 81', trim($treffer->filter('.treffer-score')->text()), $fall);
            self::assertSame('Passt gut.', trim($treffer->filter('.treffer-begruendung')->text()), $fall);
            self::assertSame('Symfony', trim($treffer->filter('.treffer-tech-stack')->text()), $fall);
            self::assertStringStartsWith('Bewertung aus:', trim($crawler->filter('#treffer-'.$unbewertet->getId().' .treffer-score')->text()), $fall);
        }
    }

    public function testOhneGueltigenKeyKeinHinweisAufEinGeaendertesKandidatenprofil(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->kandidatenprofilAnlegen($anna, self::TAG2);
        $this->bewertungAnlegen($this->trefferAnlegen($anna, $this->stelleAnlegen('Neu, alt bewertet'), self::TAG1), 60, self::TAG1);
        self::assertCount(1, $this->client->request('GET', '/')->filter('#kandidatenprofil-geaendert'), 'mit gültigem Key');

        $this->apiKeyAlsUngueltigMarkieren($anna, new \DateTimeImmutable(self::TAG3));
        $crawler = $this->client->request('GET', '/');
        self::assertCount(0, $crawler->filter('#kandidatenprofil-geaendert'), 'mit ungültigem Key');
        self::assertNotNull($crawler->filter('#alle-neu-bewerten')->attr('disabled'));

        $this->apiKeyNichtEntschluesselbar($anna);
        $crawler = $this->client->request('GET', '/');
        self::assertCount(0, $crawler->filter('#kandidatenprofil-geaendert'), 'mit nicht entschlüsselbarem Key');
        self::assertNotNull($crawler->filter('#alle-neu-bewerten')->attr('disabled'));

        $this->apiKeyEntfernen($anna);
        self::assertCount(0, $this->client->request('GET', '/')->filter('#kandidatenprofil-geaendert'), 'ohne Key');
    }

    public function testOhneGueltigenKeyVerlinktDerHinweisAmButtonDieEinstellungen(): void
    {
        $anna = $this->anmelden('anna@example.org', apiKey: false);
        $this->kandidatenprofilAnlegen($anna, self::TAG1);
        // Ohne jeden Treffer stünden statt des Buttons die „Ersten Schritte“ da.
        $this->trefferAnlegen($anna, $this->stelleAnlegen('Backend'), self::TAG2);

        $hinweis = $this->client->request('GET', '/')->filter('#alle-neu-bewerten-gesperrt');

        self::assertStringContainsString('Kein API-Key hinterlegt', $hinweis->text());
        self::assertSame('/einstellungen', $hinweis->filter('a')->attr('href'));
    }

    public function testAeltereTrefferBewertenNurMitGueltigemKeyUndAelterenTreffern(): void
    {
        $anna = $this->anmelden('anna@example.org', apiKey: false);
        $this->kandidatenprofilAnlegen($anna, self::TAG1);
        $this->trefferAnlegen($anna, $this->stelleAnlegen('Älter 1'), self::TAG1);
        $this->trefferAnlegen($anna, $this->stelleAnlegen('Älter 2'), self::TAG1, stand: Bewerbungsstand::Interessant);
        $this->trefferAnlegen($anna, $this->stelleAnlegen('Danach'), self::TAG3);
        self::assertCount(0, $this->client->request('GET', '/')->filter('#aeltere-treffer-bewerten'), 'ohne Key');

        $this->apiKeyHinterlegen($anna, am: self::TAG2);
        $crawler = $this->client->request('GET', '/');
        $hinweis = $crawler->filter('#aeltere-treffer');
        self::assertStringContainsString('2 ältere Treffer sind noch nicht bewertet', $hinweis->text());
        $knopf = $hinweis->filter('a#aeltere-treffer-bewerten');
        self::assertSame('ältere Treffer bewerten', trim($knopf->text()));
        self::assertSame('/treffer/aeltere-bewerten', $knopf->attr('href'));
        self::assertCount(1, $crawler->filter('#alle-neu-bewerten'), 'getrennt von „alle offenen neu bewerten“');

        $this->apiKeyAlsUngueltigMarkieren($anna, new \DateTimeImmutable(self::TAG3));
        self::assertCount(0, $this->client->request('GET', '/')->filter('#aeltere-treffer-bewerten'), 'mit ungültigem Key');

        $this->apiKeyNichtEntschluesselbar($anna, self::TAG2);
        self::assertCount(0, $this->client->request('GET', '/')->filter('#aeltere-treffer-bewerten'), 'mit nicht entschlüsselbarem Key');
    }

    public function testOhneAeltereTrefferKeinKnopf(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->trefferAnlegen($anna, $this->stelleAnlegen('Nach dem Key'), self::TAG1);

        self::assertCount(0, $this->client->request('GET', '/')->filter('#aeltere-treffer'));
    }

    /**
     * Mit eigenem API-Key, hinterlegt vor allen Treffern der Tests (sonst wäre jeder Treffer ein älterer, K7).
     */
    private function anmelden(string $email, bool $apiKey = true): Jobsuchender
    {
        $jobsuchender = $this->jobsuchendenAnlegen($email);
        $this->client->disableReboot();
        $this->client->loginUser($jobsuchender);
        if ($apiKey) {
            $this->apiKeyHinterlegen($jobsuchender);
        }

        return $jobsuchender;
    }

    /**
     * @param (callable(Stelle): void)|null $einrichten
     */
    private function stelleAnlegen(
        string $titel,
        string $firma = 'Beispiel GmbH',
        ?callable $einrichten = null,
        Arbeitsmodell $arbeitsmodell = Arbeitsmodell::Unbekannt,
        bool $nichtMehrAusgeschrieben = false,
    ): Stelle {
        $stelle = new Stelle($firma, $titel, new \DateTimeImmutable(self::TAG1));
        $stelle->setArbeitsmodell($arbeitsmodell);
        if (null !== $einrichten) {
            $einrichten($stelle);
        }
        if ($nichtMehrAusgeschrieben) {
            $stelle->alsNichtMehrAusgeschriebenMarkieren(new \DateTimeImmutable(self::TAG2));
        }

        $this->em()->persist($stelle);
        $this->em()->flush();

        return $stelle;
    }

    private function anzeigeAnlegen(Stelle $stelle, string $quelle, string $externeId, string $url, bool $verschwunden = false): Anzeige
    {
        $anzeige = new Anzeige($stelle, $quelle, $externeId, new \DateTimeImmutable(self::TAG1));
        $anzeige->setUrl($url);
        if ($verschwunden) {
            $anzeige->alsVerschwundenMarkieren(new \DateTimeImmutable(self::TAG2));
        }

        $this->em()->persist($anzeige);
        $this->em()->flush();

        return $anzeige;
    }

    /**
     * @param list<int>|null $bestandeneSuchprofile ohne Angabe ein Suchprofil mit ID 1 (gibt es nicht wirklich)
     */
    private function trefferAnlegen(
        Jobsuchender $jobsuchender,
        Stelle $stelle,
        string $trefferSeit,
        ?array $bestandeneSuchprofile = null,
        Bewerbungsstand $stand = Bewerbungsstand::Neu,
        ?int $entfernungKm = null,
    ): Sichtung {
        $sichtung = $this->sichtungAnlegen($jobsuchender, $stelle, $trefferSeit, new Sichtungsergebnis($bestandeneSuchprofile ?? [1], [], $entfernungKm));
        if (Bewerbungsstand::Neu !== $stand) {
            $sichtung->standWechseln($stand, new \DateTimeImmutable($trefferSeit));
            $this->em()->flush();
        }

        return $sichtung;
    }

    private function sichtungAnlegen(Jobsuchender $jobsuchender, Stelle $stelle, string $am, Sichtungsergebnis $ergebnis): Sichtung
    {
        $sichtung = new Sichtung($jobsuchender, $stelle, new \DateTimeImmutable($am));
        $sichtung->ergebnisUebernehmen($ergebnis, new \DateTimeImmutable($am));
        $this->em()->persist($sichtung);
        $this->em()->flush();

        return $sichtung;
    }

    /**
     * @param array<string, mixed> $ausText Angaben aus dem Text wie in der Antwort des LLM
     */
    private function bewertungAnlegen(Sichtung $sichtung, int $score, string $am, string $begruendung = 'Passt.', array $ausText = []): Bewertung
    {
        $antwort = Bewertungsantwort::pruefen([
            'score' => $score,
            'begruendung' => $begruendung,
            'pro' => [],
            'contra' => [],
            'datengrundlage' => 'gut',
            'aus_text' => $ausText,
        ]);
        $bewertung = new Bewertung($sichtung, $antwort, 'claude-haiku-5-5', 1, new \DateTimeImmutable($am));
        $this->em()->persist($bewertung);
        $this->em()->flush();

        return $bewertung;
    }

    private function kandidatenprofilAnlegen(Jobsuchender $jobsuchender, string $geaendertAm, string $lebenslauf = 'Lebenslauf'): Kandidatenprofil
    {
        $profil = new Kandidatenprofil($jobsuchender, $lebenslauf, 'Prioritäten', new \DateTimeImmutable($geaendertAm));
        $this->em()->persist($profil);
        $this->em()->flush();

        return $profil;
    }

    private function suchprofilAnlegen(Jobsuchender $jobsuchender, string $name): Suchprofil
    {
        $angaben = new SuchprofilAngaben();
        $angaben->name = $name;
        $angaben->keywords = [$name];
        $angaben->umkreisKm = 30;
        $suchprofil = new Suchprofil($jobsuchender, new \DateTimeImmutable(self::TAG1));
        $suchprofil->aendern($angaben, new \DateTimeImmutable(self::TAG1));
        $this->em()->persist($suchprofil);
        $this->em()->flush();

        return $suchprofil;
    }

    private function heartbeat(string $zeitpunkt): void
    {
        self::getContainer()->get(EinstellungRepository::class)->setzen(Heartbeat::EINSTELLUNG, (new \DateTimeImmutable($zeitpunkt))->format(\DATE_ATOM));
        $this->em()->flush();
    }

    private function quellenlaufAnlegen(QuellenLaufArt $art, string $gestartet): QuellenLauf
    {
        $lauf = new QuellenLauf('ba', $art, 'PHP in Augsburg', new \DateTimeImmutable($gestartet), 'schluessel');
        $this->em()->persist($lauf);
        $this->em()->flush();

        return $lauf;
    }

    /**
     * Schritte unter „Erste Schritte“ als [Kennung, erledigt, Ziel des Links], in Reihenfolge.
     *
     * @return list<array{string, bool, string}>
     */
    private static function schritte(Crawler $crawler): array
    {
        return $crawler->filter('#erste-schritte li.schritt')->each(static fn (Crawler $schritt): array => [
            substr((string) $schritt->attr('id'), \strlen('schritt-')),
            str_contains((string) $schritt->attr('class'), 'erledigt'),
            (string) $schritt->filter('a')->first()->attr('href'),
        ]);
    }

    /**
     * Links der Seitennavigation als [Text, Ziel], in Reihenfolge.
     *
     * @return list<array{string, string}>
     */
    private static function seitenlinks(Crawler $crawler): array
    {
        return $crawler->filter('nav.seiten a')->each(static fn (Crawler $link): array => [trim($link->text()), (string) $link->attr('href')]);
    }

    /**
     * Titel der Treffer auf der Seite, in Reihenfolge.
     *
     * @return list<string>
     */
    private function titel(string $url): array
    {
        $crawler = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();

        return $crawler->filter('article.treffer .treffer-titel')->each(static fn (Crawler $titel): string => trim($titel->text()));
    }

    /**
     * @return array<string, string> Wert => Beschriftung der Auswahl im Filter
     */
    private function optionen(string $name): array
    {
        $optionen = [];
        $this->client->getCrawler()->filter('select[name="'.$name.'"] option')->each(static function (Crawler $option) use (&$optionen): void {
            $optionen[(string) $option->attr('value')] = trim($option->text());
        });

        return $optionen;
    }

    private function neuGeladen(Sichtung $sichtung): Sichtung
    {
        $this->em()->clear();
        $geladen = $this->em()->find(Sichtung::class, $sichtung->getId());
        self::assertInstanceOf(Sichtung::class, $geladen);

        return $geladen;
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
