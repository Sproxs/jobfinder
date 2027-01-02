<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Anzeige;
use App\Entity\Arbeitsmodell;
use App\Entity\Bewerbungsstand;
use App\Entity\Bewertung;
use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Entity\Suchprofil;
use App\Service\Bewertung\Bewertungsantwort;
use App\Service\Design\NeuesDesign;
use App\Service\Sichtung\Sichtungsergebnis;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\LlmBauen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Seite „Stellen“ im neuen Design (#347): Reiter Neu, Gemerkt und Aussortiert mit Zählern, Gruppen nach Passung,
 * Suche, Filter und Sortierung in der Adresse, Chips, „Doch aufnehmen“, „Zeichen erklärt“ und „Weitere laden“.
 * Das alte Design prüfen TrefferlisteControllerTest und SichtungControllerTest unverändert.
 */
final class StellenseiteTest extends WebTestCase
{
    use TestzustandZuruecksetzen;
    use JobsuchendeAnlegen;
    use LlmBauen;

    private const string TAG1 = '2026-11-27 09:00:00';
    private const string TAG2 = '2026-11-28 09:00:00';
    private const string TAG3 = '2026-11-29 09:00:00';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    public function testGruppenReiterUndZaehlerAnDenGrenzwerten(): void
    {
        $anna = $this->anmelden();
        foreach ([74, 75, 84, 85] as $score) {
            $this->bewertungAnlegen($this->trefferAnlegen($anna, $this->stelleAnlegen('Score '.$score)), $score);
        }
        $this->trefferAnlegen($anna, $this->stelleAnlegen('Ohne Score'));
        $this->bewertungAnlegen($this->trefferAnlegen($anna, $this->stelleAnlegen('Gemerkt 90'), stand: Bewerbungsstand::Interessant), 90);
        $this->trefferAnlegen($anna, $this->stelleAnlegen('Verworfen'), stand: Bewerbungsstand::Verworfen);
        $this->trefferAnlegen($anna, $this->stelleAnlegen('Beworben'), stand: Bewerbungsstand::Beworben);
        $this->gescheitertAnlegen($anna, $this->stelleAnlegen('Gescheitert'));

        $crawler = $this->client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('body.neu');
        self::assertSame(
            [
                'fast-ganz' => ['Passt fast ganz 1', ['Score 85']],
                'gut' => ['Passt gut 2', ['Score 84', 'Score 75']],
                'teilweise' => ['Passt teilweise 1', ['Score 74']],
                'nicht-bewertet' => ['Noch nicht bewertet 1', ['Ohne Score']],
            ],
            self::gruppen($crawler),
        );
        // Die beste Gruppe als Kacheln, „Passt teilweise“ kleiner
        self::assertCount(1, $crawler->filter('#gruppe-fast-ganz .kacheln article.kachel'));
        self::assertCount(1, $crawler->filter('#gruppe-teilweise article.reihe.klein'));
        self::assertSame('Score 85 von 100', $crawler->filter('#gruppe-fast-ganz .zeichen')->attr('aria-label'));
        self::assertSame('Noch nicht bewertet', $crawler->filter('#gruppe-nicht-bewertet article .zeichen')->attr('aria-label'));
        self::assertSame([['Neu', '5', true], ['Gemerkt', '1', false], ['Aussortiert', '2', false]], self::reiter($crawler));
        self::assertSame('5 Stellen', trim($crawler->filter('#trefferzahl')->text()));

        $crawler = $this->client->request('GET', '/?stand=interessant');
        self::assertSame([['Neu', '5', false], ['Gemerkt', '1', true], ['Aussortiert', '2', false]], self::reiter($crawler));
        self::assertSame(['fast-ganz' => ['Passt fast ganz 1', ['Gemerkt 90']]], self::gruppen($crawler));

        $crawler = $this->client->request('GET', '/sichtungen');
        self::assertResponseIsSuccessful();
        self::assertSame([['Neu', '5', false], ['Gemerkt', '1', false], ['Aussortiert', '2', true]], self::reiter($crawler));
        self::assertSame(['Verworfen'], self::titelIn($crawler, '#gruppe-verworfen'));
        self::assertSame(['Gescheitert'], self::titelIn($crawler, '#gruppe-gescheitert'));
        self::assertStringContainsString('Von dir verworfen', $crawler->filter('#gruppe-verworfen article')->text());
        self::assertStringContainsString('Irgendein Suchprofil: Kein Keyword in Titel oder Beschreibung', $crawler->filter('#gruppe-gescheitert article')->text());
    }

    public function testZaehlerMitFilterNennenGefundeneUndAlle(): void
    {
        $anna = $this->anmelden();
        $this->trefferAnlegen($anna, $this->stelleAnlegen('PHP-Entwicklerin'));
        $this->trefferAnlegen($anna, $this->stelleAnlegen('Java-Entwickler'));

        $crawler = $this->client->request('GET', '/?suche=PHP');

        self::assertSame('1 von 2 Stellen', trim($crawler->filter('#trefferzahl')->text()));
        // Der Zähler am Reiter zählt ohne Filter
        self::assertSame([['Neu', '2', true], ['Gemerkt', null, false], ['Aussortiert', null, false]], self::reiter($crawler));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function suchen(): iterable
    {
        yield 'Titel, ohne Rücksicht auf Groß- und Kleinschreibung' => ['symfony', ['Symfony-Entwicklerin']];
        yield 'Firma' => ['Muster', ['Backend bei Muster']];
        yield 'Ort' => ['leipzig', ['Backend in Leipzig']];
        yield 'Tech-Stack der aktuellen Bewertung' => ['Rust', ['Systementwicklung']];
        yield 'Titel einer eigenen privaten Anzeige (er sieht ihn statt des Titels der Stelle)' => ['Lieblingsstelle', ['Lieblingsstelle']];
        yield 'jedes Wort muss vorkommen' => ['Backend Leipzig', ['Backend in Leipzig']];
        yield 'Wörter aus verschiedenen Feldern' => ['Backend Muster', ['Backend bei Muster']];
        yield 'Ort aus der privaten Anzeige eines anderen zählt nicht' => ['Dresden', []];
        yield 'Titel aus der privaten Anzeige eines anderen zählt nicht' => ['Geheimtitel', []];
        yield 'Prozent und Unterstrich sind keine Platzhalter' => ['%', []];
        yield 'nichts' => ['Cobol', []];
    }

    /**
     * @param list<string> $erwartet
     */
    #[DataProvider('suchen')]
    public function testSucheInTitelFirmaOrtUndTechStack(string $suche, array $erwartet): void
    {
        $anna = $this->anmelden();
        $bert = $this->jobsuchendenAnlegen('bert@example.org');
        $this->trefferAnlegen($anna, $this->stelleAnlegen('Symfony-Entwicklerin'));
        $this->trefferAnlegen($anna, $this->stelleAnlegen('Backend bei Muster', 'Muster AG'));
        $leipzig = $this->stelleAnlegen('Backend in Leipzig');
        $leipzig->ortHinzufuegen('Leipzig', '04109', null, null);
        $this->bewertungAnlegen($this->trefferAnlegen($anna, $this->stelleAnlegen('Systementwicklung')), 80, ['tech_stack' => ['Rust', 'Linux']]);
        $eigene = $this->stelleAnlegen('Eigene Stelle');
        $eigeneAnzeige = new Anzeige($eigene, 'manuell', 'eigen-1', new \DateTimeImmutable(self::TAG1), $anna);
        $eigeneAnzeige->eigeneAngabenSetzen('Beispiel GmbH', 'Lieblingsstelle', null);
        $this->em()->persist($eigeneAnzeige);
        $fremd = $this->stelleAnlegen('Fremde Angaben');
        $fremdeAnzeige = new Anzeige($fremd, 'manuell', 'fremd-1', new \DateTimeImmutable(self::TAG1), $bert);
        $fremdeAnzeige->eigeneAngabenSetzen('Beispiel GmbH', 'Geheimtitel', null);
        $this->em()->persist($fremdeAnzeige);
        $fremd->ortHinzufuegen('Dresden', '01067', null, null, $fremdeAnzeige);
        $this->em()->flush();
        foreach ([$leipzig, $eigene, $fremd] as $stelle) {
            $this->trefferAnlegen($anna, $stelle);
        }

        $crawler = $this->client->request('GET', '/?'.http_build_query(['suche' => $suche]));

        self::assertResponseIsSuccessful();
        self::assertSame($erwartet, self::titelIn($crawler, 'main'));
        self::assertSame($suche, $crawler->filter('#filter-suche')->attr('value'));
    }

    public function testSucheUnterAussortiertInTitelFirmaUndOrt(): void
    {
        $anna = $this->anmelden();
        $this->gescheitertAnlegen($anna, $this->stelleAnlegen('Symfony-Entwicklerin'));
        $this->gescheitertAnlegen($anna, $this->stelleAnlegen('Java-Entwickler', 'Muster AG'));
        $this->trefferAnlegen($anna, $this->stelleAnlegen('Symfony bei Beispiel'), stand: Bewerbungsstand::Verworfen);
        // Unter „Aussortiert“ zählt der Tech-Stack nicht (Konzept § 4.7, Platzhalter „Titel, Firma, Ort“)
        $this->bewertungAnlegen($this->trefferAnlegen($anna, $this->stelleAnlegen('Backend-Stelle'), stand: Bewerbungsstand::Verworfen), 80, ['tech_stack' => ['Symfony']]);

        $crawler = $this->client->request('GET', '/sichtungen?suche=symfony');

        self::assertSame(['Symfony bei Beispiel'], self::titelIn($crawler, '#gruppe-verworfen'));
        self::assertSame(['Symfony-Entwicklerin'], self::titelIn($crawler, '#gruppe-gescheitert'));
        self::assertSame('2 von 4 Stellen', trim($crawler->filter('#sichtungszahl')->text()));
        self::assertSame('Titel, Firma, Ort', $crawler->filter('#filter-suche')->attr('placeholder'));

        $crawler = $this->client->request('GET', '/sichtungen?suche=muster');
        self::assertSame(['Java-Entwickler'], self::titelIn($crawler, 'main'));
    }

    public function testJederFilterJedeSortierungUndIhreKombination(): void
    {
        $anna = $this->anmelden();
        $php = $this->suchprofilAnlegen($anna, 'PHP');
        $remote = $this->trefferAnlegen($anna, $this->stelleAnlegen('Remote 90', arbeitsmodell: Arbeitsmodell::Remote), [(int) $php->getId()], entfernungKm: 300, trefferSeit: self::TAG1);
        $this->bewertungAnlegen($remote, 90);
        $nah = $this->trefferAnlegen($anna, $this->stelleAnlegen('Vor Ort 60', arbeitsmodell: Arbeitsmodell::VorOrt), [(int) $php->getId() + 1], entfernungKm: 5, trefferSeit: self::TAG3);
        $this->bewertungAnlegen($nah, 60);
        $this->trefferAnlegen($anna, $this->stelleAnlegen('Remote ohne Score', arbeitsmodell: Arbeitsmodell::Remote), [(int) $php->getId()], entfernungKm: 40, trefferSeit: self::TAG2);
        $this->trefferAnlegen($anna, $this->stelleAnlegen('Abgelaufen', nichtMehrAusgeschrieben: true), [(int) $php->getId() + 1], trefferSeit: self::TAG1);

        // Sortierungen: Passung (mit Gruppen), Datum, Entfernung
        self::assertSame(['Remote 90', 'Vor Ort 60', 'Remote ohne Score'], $this->titel('/'));
        self::assertSame(['Vor Ort 60', 'Remote ohne Score', 'Remote 90'], $this->titel('/?sortierung=neueste'));
        self::assertSame('Neueste zuerst 3', self::gruppenkopf($this->client->getCrawler()));
        self::assertSame(['Vor Ort 60', 'Remote ohne Score', 'Remote 90'], $this->titel('/?sortierung=entfernung'));
        self::assertSame('Nächste zuerst 3', self::gruppenkopf($this->client->getCrawler()));
        self::assertSame(['score' => 'Passung', 'neueste' => 'Datum', 'entfernung' => 'Entfernung'], $this->optionen('sortierung'));

        // Jeder Filter einzeln; Treffer ohne Bewertung bleiben beim Mindest-Score sichtbar
        self::assertSame(['Remote 90', 'Remote ohne Score'], $this->titel('/?arbeitsmodell=remote'));
        self::assertSame(['Remote 90', 'Remote ohne Score'], $this->titel('/?mindest_score=75'));
        self::assertSame(['Remote 90', 'Remote ohne Score'], $this->titel('/?suchprofil='.$php->getId()));
        self::assertSame(['Remote 90', 'Vor Ort 60', 'Remote ohne Score', 'Abgelaufen'], $this->titel('/?nicht_mehr_ausgeschrieben=1'));
        self::assertSame(['Remote 90'], $this->titel('/?suche=90'));

        // Kombination aus allem, sortiert nach Entfernung
        $kombiniert = '/?'.http_build_query([
            'suche' => 'Remote',
            'arbeitsmodell' => 'remote',
            'mindest_score' => '75',
            'suchprofil' => (string) $php->getId(),
            'nicht_mehr_ausgeschrieben' => '1',
            'sortierung' => 'entfernung',
        ]);
        self::assertSame(['Remote ohne Score', 'Remote 90'], $this->titel($kombiniert));
        $crawler = $this->client->getCrawler();

        // Das Formular schreibt alles in die Adresse und zeigt den Stand
        $formular = $crawler->filter('form#trefferfilter');
        self::assertSame('get', strtolower((string) $formular->attr('method')));
        self::assertSame('remote', $crawler->filter('#filter-arbeitsmodell option[selected]')->attr('value'));
        self::assertSame('entfernung', $crawler->filter('#filter-sortierung option[selected]')->attr('value'));
        self::assertSame('75', $crawler->filter('#filter-mindest-score')->attr('value'));
        self::assertNotNull($crawler->filter('#filter-nicht-mehr-ausgeschrieben')->attr('checked'));

        // Jeder aktive Filter ist ein Chip, der genau ihn entfernt; Stand und Sortierung bleiben
        $chips = [];
        $crawler->filter('#aktive-filter a.chip')->each(static function (Crawler $chip) use (&$chips): void {
            parse_str((string) parse_url((string) $chip->attr('href'), \PHP_URL_QUERY), $parameter);
            $chips[(string) $chip->attr('data-parameter')] = [trim($chip->text()), array_keys($parameter)];
        });
        self::assertSame([
            'suche' => ['„Remote“', ['suchprofil', 'arbeitsmodell', 'nicht_mehr_ausgeschrieben', 'sortierung', 'mindest_score']],
            'arbeitsmodell' => ['Remote', ['suchprofil', 'nicht_mehr_ausgeschrieben', 'sortierung', 'mindest_score', 'suche']],
            'mindest_score' => ['Score ab 75', ['suchprofil', 'arbeitsmodell', 'nicht_mehr_ausgeschrieben', 'sortierung', 'suche']],
            'suchprofil' => ['Suchprofil PHP', ['arbeitsmodell', 'nicht_mehr_ausgeschrieben', 'sortierung', 'mindest_score', 'suche']],
            'nicht_mehr_ausgeschrieben' => ['Auch nicht mehr ausgeschriebene', ['suchprofil', 'arbeitsmodell', 'sortierung', 'mindest_score', 'suche']],
        ], $chips);
        self::assertSame('/?sortierung=entfernung', $crawler->filter('#alle-filter-entfernen')->attr('href'));

        // Filter und Suche gelten auch im Reiter „Gemerkt“
        $gemerkt = $this->trefferAnlegen($anna, $this->stelleAnlegen('Gemerkt Remote', arbeitsmodell: Arbeitsmodell::Remote), stand: Bewerbungsstand::Interessant);
        $this->bewertungAnlegen($gemerkt, 80);
        $this->trefferAnlegen($anna, $this->stelleAnlegen('Gemerkt vor Ort', arbeitsmodell: Arbeitsmodell::VorOrt), stand: Bewerbungsstand::Interessant);
        self::assertSame(['Gemerkt Remote'], $this->titel('/?stand=interessant&arbeitsmodell=remote&suche=gemerkt'));
        self::assertSame('interessant', $this->client->getCrawler()->filter('form#trefferfilter input[name="stand"]')->attr('value'));
    }

    public function testDochAufnehmenMachtEineSichtungZumTreffer(): void
    {
        $anna = $this->anmelden();
        $sichtung = $this->gescheitertAnlegen($anna, $this->stelleAnlegen('PHP-Entwickler'));

        $crawler = $this->client->request('GET', '/sichtungen');
        $knopf = $crawler->filter('#sichtung-'.$sichtung->getId().' form.aktion-aufnehmen button');
        self::assertSame('Doch aufnehmen', trim($knopf->text()));
        $this->client->submit($knopf->form());

        self::assertResponseRedirects('/sichtungen', 303);
        $geladen = $this->em()->find(Sichtung::class, $sichtung->getId());
        self::assertInstanceOf(Sichtung::class, $geladen);
        $this->em()->refresh($geladen);
        self::assertTrue($geladen->istTreffer());
        self::assertTrue($geladen->istManuellAufgenommen());

        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.meldungen', '„PHP-Entwickler“ bei Beispiel GmbH ist jetzt ein Treffer.');
        self::assertCount(0, $crawler->filter('#sichtung-'.$sichtung->getId()));

        $crawler = $this->client->request('GET', '/');
        self::assertSame(['PHP-Entwickler'], self::titelIn($crawler, 'main'));
        self::assertStringContainsString('Selbst aufgenommen', $crawler->filter('#treffer-'.$sichtung->getId())->text());
    }

    public function testVerwerfenMitOptionalemVerwerfgrund(): void
    {
        $anna = $this->anmelden();
        $mitGrund = $this->trefferAnlegen($anna, $this->stelleAnlegen('Mit Grund'));
        $ohneGrund = $this->trefferAnlegen($anna, $this->stelleAnlegen('Ohne Grund'));

        $crawler = $this->client->request('GET', '/');
        $feld = $crawler->filter('#treffer-'.$mitGrund->getId().' form.aktion-verwerfen input[name="verwerfgrund"]');
        self::assertCount(1, $feld);
        self::assertSame('Verwerfgrund (optional)', $feld->attr('placeholder'));
        self::assertSame('500', $feld->attr('maxlength'));
        self::assertCount(1, $crawler->filter('label[for="'.$feld->attr('id').'"]'));
        $this->client->submit($crawler->filter('#treffer-'.$mitGrund->getId().' form.aktion-verwerfen')->form(), ['verwerfgrund' => '  Zu weit weg ']);
        self::assertResponseRedirects('/', 303);

        $crawler = $this->client->followRedirect();
        $this->client->submit($crawler->filter('#treffer-'.$ohneGrund->getId().' form.aktion-verwerfen')->form());
        self::assertResponseRedirects('/', 303);

        $mitGrund = $this->em()->find(Sichtung::class, $mitGrund->getId());
        $ohneGrund = $this->em()->find(Sichtung::class, $ohneGrund->getId());
        self::assertInstanceOf(Sichtung::class, $mitGrund);
        self::assertInstanceOf(Sichtung::class, $ohneGrund);
        $this->em()->refresh($mitGrund);
        $this->em()->refresh($ohneGrund);
        self::assertSame(Bewerbungsstand::Verworfen, $mitGrund->getBewerbungsstand());
        self::assertSame('Zu weit weg', $mitGrund->getVerwerfgrund());
        self::assertSame(Bewerbungsstand::Verworfen, $ohneGrund->getBewerbungsstand());
        self::assertNull($ohneGrund->getVerwerfgrund());

        $crawler = $this->client->request('GET', '/sichtungen');
        self::assertStringContainsString('Von dir verworfen: Zu weit weg', $crawler->filter('#treffer-'.$mitGrund->getId())->text());
    }

    public function testSehrGrosseSeiteGibtKeinenFehler(): void
    {
        $anna = $this->anmelden();
        $this->trefferAnlegen($anna, $this->stelleAnlegen('PHP-Entwickler'));
        $this->gescheitertAnlegen($anna, $this->stelleAnlegen('Java-Entwickler'));

        self::assertSame(['PHP-Entwickler'], $this->titel('/?seite='.\PHP_INT_MAX));
        self::assertResponseIsSuccessful();
        $crawler = $this->client->request('GET', '/sichtungen?seite='.\PHP_INT_MAX);
        self::assertResponseIsSuccessful();
        self::assertSame(['Java-Entwickler'], self::titelIn($crawler, 'main'));
    }

    public function testReiterZaehlerZaehlenAufJederSeiteGleich(): void
    {
        $anna = $this->anmelden();
        $this->trefferAnlegen($anna, $this->stelleAnlegen('Offen'));
        $this->trefferAnlegen($anna, $this->stelleAnlegen('Abgelaufen', nichtMehrAusgeschrieben: true));
        $this->trefferAnlegen($anna, $this->stelleAnlegen('Gemerkt abgelaufen', nichtMehrAusgeschrieben: true), stand: Bewerbungsstand::Interessant);

        // Die Zähler zählen ohne Filter, auch ohne „nicht mehr ausgeschriebene einblenden“
        $erwartet = [['Neu', '1', false], ['Gemerkt', null, false], ['Aussortiert', null, false]];
        foreach (['/', '/?nicht_mehr_ausgeschrieben=1', '/?stand=interessant&nicht_mehr_ausgeschrieben=1', '/sichtungen'] as $url) {
            $reiter = array_map(static fn (array $r): array => [$r[0], $r[1], false], self::reiter($this->client->request('GET', $url)));
            self::assertSame($erwartet, $reiter, $url);
        }
        // Die Liste selbst blendet sie ein
        self::assertEqualsCanonicalizing(['Offen', 'Abgelaufen'], $this->titel('/?nicht_mehr_ausgeschrieben=1'));
    }

    public function testSortierungNachEntfernungStelltTrefferOhneEntfernungNachUnten(): void
    {
        $anna = $this->anmelden();
        $this->bewertungAnlegen($this->trefferAnlegen($anna, $this->stelleAnlegen('Ohne Entfernung 70')), 70);
        $this->bewertungAnlegen($this->trefferAnlegen($anna, $this->stelleAnlegen('Weit 60'), entfernungKm: 300), 60);
        $this->bewertungAnlegen($this->trefferAnlegen($anna, $this->stelleAnlegen('Ohne Entfernung 90')), 90);
        $this->bewertungAnlegen($this->trefferAnlegen($anna, $this->stelleAnlegen('Nah 50'), entfernungKm: 5), 50);

        // Nächste zuerst, ohne bekannte Entfernung unten und dort nach Score
        self::assertSame(['Nah 50', 'Weit 60', 'Ohne Entfernung 90', 'Ohne Entfernung 70'], $this->titel('/?sortierung=entfernung'));
    }

    public function testZeichenErklaertOeffnetDieErklaerung(): void
    {
        $anna = $this->anmelden();
        $this->trefferAnlegen($anna, $this->stelleAnlegen('PHP-Entwickler'));

        foreach (['/', '/sichtungen'] as $pfad) {
            $crawler = $this->client->request('GET', $pfad);
            $hilfe = $crawler->filter('details#zeichen-erklaert');
            self::assertCount(1, $hilfe, $pfad);
            // Ein <details>: geht ohne JavaScript und mit der Tastatur auf, die Erklärung steht darin
            self::assertSame('Zeichen erklärt', trim($hilfe->filter('summary')->text()));
            self::assertStringContainsString('Der Kreis bist du, die andere Form ist die Stelle. Die dunkle Fläche ist der Score.', $hilfe->text());
            self::assertStringContainsString('rund ist Remote, Bogen ist Hybrid, eckig ist Vor Ort.', $hilfe->text());
        }
    }

    public function testWeitereLadenIstEinNormalerLink(): void
    {
        $anna = $this->anmelden();
        for ($i = 1; $i <= 51; ++$i) {
            $this->trefferAnlegen($anna, $this->stelleAnlegen(\sprintf('Stelle %02d', $i)), trefferSeit: (new \DateTimeImmutable(self::TAG1))->modify('+'.$i.' minutes')->format('Y-m-d H:i:s'));
        }

        $crawler = $this->client->request('GET', '/');
        self::assertCount(50, $crawler->filter('main article.stelle'));
        self::assertSelectorNotExists('nav.seiten');
        self::assertSame('/?seite=2#weitere-2', $crawler->filter('a#weitere-laden')->attr('href'));
        self::assertSame('Weitere laden', trim($crawler->filter('a#weitere-laden')->text()));

        $crawler = $this->client->request('GET', '/?seite=2');
        self::assertCount(51, $crawler->filter('main article.stelle'));
        self::assertCount(1, $crawler->filter('#weitere-2'));
        self::assertSelectorNotExists('a#weitere-laden');
        // Die Aktionen kehren zu derselben Länge der Liste zurück
        self::assertSame('2', $crawler->filter('main article.stelle form.aktion-merken input[name="seite"]')->attr('value'));
    }

    public function testHinweiseUndLeerzustaendeDerAltenSeitenStehenAuchInDerNeuen(): void
    {
        $anna = $this->anmelden();

        // Leer, ohne Suchprofil: Hinweis darauf; mit Filter: „Filter entfernen“
        $this->trefferAnlegen($anna, $this->stelleAnlegen('Gemerkt'), stand: Bewerbungsstand::Interessant);
        $crawler = $this->client->request('GET', '/');
        self::assertStringContainsString('Keine Treffer mit diesen Filtern.', $crawler->filter('#keine-treffer')->text());
        self::assertStringContainsString('Lege ein Suchprofil an, damit Stellen eingesammelt und gesichtet werden.', $crawler->filter('#keine-treffer')->text());
        self::assertStringContainsString('Treffer ohne Bewertung bleiben sichtbar.', $crawler->filter('#trefferfilter')->text());
        self::assertStringContainsString('ab „Beworben“ bleiben sie sichtbar', $crawler->filter('#trefferfilter')->text());
        self::assertStringContainsString('Neue Treffer per Mail', $crawler->filter('#tagesmail-hinweis')->text());
        self::assertCount(1, $crawler->filter('#alle-neu-bewerten'));

        $crawler = $this->client->request('GET', '/?suche=nichts');
        self::assertSame('/', $crawler->filter('#keine-treffer a.kn')->attr('href'));
        self::assertSame('Filter entfernen', trim($crawler->filter('#keine-treffer a.kn')->text()));

        // Bewerben und Merken sagen, was passiert; ohne Bewertung und ohne Key der Grund
        $this->trefferAnlegen($anna, $this->stelleAnlegen('Neu'));
        $crawler = $this->client->request('GET', '/');
        self::assertStringContainsString('Führt zum Anschreiben, nichts geht von selbst raus.', $crawler->filter('.bewerben-hinweis')->text());
        self::assertSame('Merken', trim($crawler->filter('form.aktion-merken button')->text()));
        self::assertSame('Verwerfen', trim($crawler->filter('form.aktion-verwerfen button')->text()));

        // Aussortiert: leer mit und ohne Filter, Filtergründe ohne aktives Suchprofil
        $crawler = $this->client->request('GET', '/sichtungen');
        self::assertStringContainsString('Keine gescheiterten Sichtungen', $crawler->filter('#keine-sichtungen')->text());
        $crawler = $this->client->request('GET', '/sichtungen?suche=nichts');
        self::assertStringContainsString('Keine gescheiterten Sichtungen und keine verworfenen Treffer mit diesem Filter.', $crawler->filter('#keine-sichtungen')->text());
        $this->gescheitertAnlegen($anna, $this->stelleAnlegen('Ohne Suchprofil'), []);
        $crawler = $this->client->request('GET', '/sichtungen');
        self::assertStringContainsString('Kein aktives Suchprofil', $crawler->filter('.sichtung-filtergruende')->text());
        self::assertStringContainsString('„Doch aufnehmen“ macht eine Stelle dauerhaft zum Treffer.', $crawler->filter('#gruppe-gescheitert')->text());
    }

    public function testOhneBewertungUndOhneKeyStehtDerGrundStattDesScores(): void
    {
        $anna = $this->anmelden(apiKey: false);
        $this->trefferAnlegen($anna, $this->stelleAnlegen('Ohne Key'));

        $crawler = $this->client->request('GET', '/');

        self::assertSame('Bewertung aus: kein API-Key hinterlegt', trim($crawler->filter('.stelle-bewertung-aus')->text()));
        self::assertSame('/einstellungen', $crawler->filter('.stelle-bewertung-aus')->attr('href'));
    }

    public function testOhneBewertungStehtNochNichtBewertetSichtbarAuchOhneGruppen(): void
    {
        $anna = $this->anmelden();
        $ohneScore = $this->trefferAnlegen($anna, $this->stelleAnlegen('Ohne Score'));
        $mitScore = $this->trefferAnlegen($anna, $this->stelleAnlegen('Mit Score'));
        $this->bewertungAnlegen($mitScore, 80);
        $this->trefferAnlegen($anna, $this->stelleAnlegen('Verworfen ohne Score'), stand: Bewerbungsstand::Verworfen);

        // Sortierung nach Datum: keine Gruppen, das Wort steht am Treffer
        $crawler = $this->client->request('GET', '/?sortierung=neueste');
        self::assertSelectorNotExists('#gruppe-nicht-bewertet');
        self::assertSame('Noch nicht bewertet', trim($crawler->filter('#treffer-'.$ohneScore->getId().' .stelle-nicht-bewertet')->text()));
        self::assertCount(0, $crawler->filter('#treffer-'.$mitScore->getId().' .stelle-nicht-bewertet'));

        // Nach Entfernung ebenso
        $crawler = $this->client->request('GET', '/?sortierung=entfernung');
        self::assertCount(1, $crawler->filter('main .stelle-nicht-bewertet'));

        // Unter „Aussortiert“ beim verworfenen Treffer
        $crawler = $this->client->request('GET', '/sichtungen');
        self::assertSame('Noch nicht bewertet', trim($crawler->filter('#gruppe-verworfen .stelle-nicht-bewertet')->text()));
    }

    public function testOhneSchalterBleibtDieAlteSeite(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org', istAdmin: true);
        $this->client->loginUser($anna);
        $this->trefferAnlegen($anna, $this->stelleAnlegen('PHP-Entwickler'));

        $crawler = $this->client->request('GET', '/');

        self::assertSelectorNotExists('body.neu');
        self::assertSelectorTextContains('h1', 'Treffer');
        // Die alte Fassung bietet die neue Sortierung nicht an
        self::assertSame(['score', 'neueste'], $crawler->filter('#filter-sortierung option')->each(static fn (Crawler $o): string => (string) $o->attr('value')));
        $this->client->request('GET', '/sichtungen');
        self::assertSelectorTextContains('h1', 'Sichtungen');
    }

    public function testSuchprofilUndSucheFiltern(): void
    {
        $anna = $this->anmelden();
        $php = $this->suchprofilAnlegen($anna, 'PHP');
        $java = $this->suchprofilAnlegen($anna, 'Java');
        $phpId = (int) $php->getId();
        $javaId = (int) $java->getId();
        $gescheitertAn = static fn (int $id, string $name): array => [['suchprofil_id' => $id, 'suchprofil' => $name, 'gruende' => ['Kein Keyword in Titel oder Beschreibung']]];

        // Verworfene Treffer: das Suchprofil gilt als bestanden
        $this->trefferAnlegen($anna, $this->stelleAnlegen('Symfony verworfen PHP'), [$phpId], Bewerbungsstand::Verworfen);
        $this->trefferAnlegen($anna, $this->stelleAnlegen('Symfony verworfen Java'), [$javaId], Bewerbungsstand::Verworfen);
        $this->trefferAnlegen($anna, $this->stelleAnlegen('Laravel verworfen PHP'), [$phpId], Bewerbungsstand::Verworfen);
        // Gescheiterte Sichtungen: das Suchprofil ist das, an dem sie gescheitert sind
        $this->gescheitertAnlegen($anna, $this->stelleAnlegen('Symfony gescheitert PHP'), $gescheitertAn($phpId, 'PHP'));
        $this->gescheitertAnlegen($anna, $this->stelleAnlegen('Symfony gescheitert Java'), $gescheitertAn($javaId, 'Java'));
        $this->gescheitertAnlegen($anna, $this->stelleAnlegen('Laravel gescheitert PHP'), $gescheitertAn($phpId, 'PHP'));

        // Nur das Suchprofil
        $crawler = $this->client->request('GET', '/sichtungen?suchprofil='.$phpId);
        self::assertResponseIsSuccessful();
        self::assertEqualsCanonicalizing(['Symfony verworfen PHP', 'Laravel verworfen PHP'], self::titelIn($crawler, '#gruppe-verworfen'));
        self::assertEqualsCanonicalizing(['Symfony gescheitert PHP', 'Laravel gescheitert PHP'], self::titelIn($crawler, '#gruppe-gescheitert'));
        self::assertSame('4 von 6 Stellen', trim($crawler->filter('#sichtungszahl')->text()));
        self::assertSame((string) $phpId, $crawler->filter('#filter-suchprofil option[selected]')->attr('value'));
        self::assertSame(['suchprofil' => ['Suchprofil PHP', '/sichtungen']], self::chips($crawler));
        self::assertSelectorNotExists('#alle-filter-entfernen');

        // Suchprofil und Suche zusammen
        $crawler = $this->client->request('GET', '/sichtungen?'.http_build_query(['suchprofil' => (string) $phpId, 'suche' => 'Symfony']));
        self::assertResponseIsSuccessful();
        self::assertSame(['Symfony verworfen PHP'], self::titelIn($crawler, '#gruppe-verworfen'));
        self::assertSame(['Symfony gescheitert PHP'], self::titelIn($crawler, '#gruppe-gescheitert'));
        self::assertSame('2 von 6 Stellen', trim($crawler->filter('#sichtungszahl')->text()));
        self::assertSame('Symfony', $crawler->filter('#filter-suche')->attr('value'));

        // Jeder Chip entfernt genau seinen Filter, „Alle entfernen“ beide
        self::assertSame([
            'suche' => ['„Symfony“', '/sichtungen?suchprofil='.$phpId],
            'suchprofil' => ['Suchprofil PHP', '/sichtungen?suche=Symfony'],
        ], self::chips($crawler));
        self::assertSame('/sichtungen', $crawler->filter('#alle-filter-entfernen')->attr('href'));
        self::assertSame('Alle entfernen', trim($crawler->filter('#alle-filter-entfernen')->text()));

        // Die Links der Chips führen zu den erwarteten Listen
        $crawler = $this->client->request('GET', '/sichtungen?suche=Symfony');
        self::assertEqualsCanonicalizing(['Symfony verworfen PHP', 'Symfony verworfen Java'], self::titelIn($crawler, '#gruppe-verworfen'));
        self::assertEqualsCanonicalizing(['Symfony gescheitert PHP', 'Symfony gescheitert Java'], self::titelIn($crawler, '#gruppe-gescheitert'));
    }

    public function testWeitereLadenUnterAussortiert(): void
    {
        $anna = $this->anmelden();
        for ($i = 1; $i <= 51; ++$i) {
            $this->trefferAnlegen($anna, $this->stelleAnlegen(\sprintf('Verworfen %02d', $i)), stand: Bewerbungsstand::Verworfen, trefferSeit: (new \DateTimeImmutable(self::TAG1))->modify('+'.$i.' minutes')->format('Y-m-d H:i:s'));
            $this->gescheitertAnlegen($anna, $this->stelleAnlegen(\sprintf('Gescheitert %02d', $i)));
        }

        // Erste Seite: je 50, „Weitere laden“ springt zum ersten neuen verworfenen Treffer
        $crawler = $this->client->request('GET', '/sichtungen');
        self::assertCount(50, $crawler->filter('#gruppe-verworfen article.stelle'));
        self::assertCount(50, $crawler->filter('#gruppe-gescheitert article.stelle'));
        self::assertSelectorNotExists('nav.seiten');
        self::assertSame('/sichtungen?seite=2#weitere-verworfen-2', $crawler->filter('a#weitere-laden')->attr('href'));
        self::assertSame('Weitere laden', trim($crawler->filter('a#weitere-laden')->text()));

        // Zweite Seite: beide Listen ganz, mit Anker, ohne weiteren Link
        $crawler = $this->client->request('GET', '/sichtungen?seite=2');
        self::assertCount(51, $crawler->filter('#gruppe-verworfen article.stelle'));
        self::assertCount(51, $crawler->filter('#gruppe-gescheitert article.stelle'));
        self::assertCount(1, $crawler->filter('#gruppe-verworfen #weitere-verworfen-2'));
        self::assertCount(1, $crawler->filter('#gruppe-gescheitert #weitere-gescheitert-2'));
        self::assertSelectorNotExists('a#weitere-laden');
        // „Doch aufnehmen“ kehrt zu derselben Länge der Liste zurück
        self::assertSame('2', $crawler->filter('#gruppe-gescheitert form.aktion-aufnehmen input[name="seite"]')->attr('value'));

        // Nur gescheiterte Stellen übrig: der Link springt zu ihnen und behält die Suche
        $crawler = $this->client->request('GET', '/sichtungen?suche=Gescheitert');
        self::assertCount(0, $crawler->filter('#gruppe-verworfen article.stelle'));
        self::assertCount(50, $crawler->filter('#gruppe-gescheitert article.stelle'));
        self::assertSame('/sichtungen?suche=Gescheitert&seite=2#weitere-gescheitert-2', $crawler->filter('a#weitere-laden')->attr('href'));
        $crawler = $this->client->request('GET', '/sichtungen?suche=Gescheitert&seite=2');
        self::assertCount(51, $crawler->filter('#gruppe-gescheitert article.stelle'));
        self::assertCount(1, $crawler->filter('#weitere-gescheitert-2'));
        self::assertSelectorNotExists('a#weitere-laden');
    }

    public function testOhneSchalterWirkenSucheUndEntfernungNicht(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org', istAdmin: true);
        $this->client->loginUser($anna);
        $this->bewertungAnlegen($this->trefferAnlegen($anna, $this->stelleAnlegen('PHP-Entwickler'), entfernungKm: 300), 90);
        $this->bewertungAnlegen($this->trefferAnlegen($anna, $this->stelleAnlegen('Java-Entwickler'), entfernungKm: 5), 60);
        $this->gescheitertAnlegen($anna, $this->stelleAnlegen('PHP gescheitert'));
        $this->gescheitertAnlegen($anna, $this->stelleAnlegen('Java gescheitert'));
        $alteTitel = static fn (Crawler $crawler, string $klasse): array => $crawler->filter('h2.'.$klasse)->each(static fn (Crawler $titel): string => trim($titel->text()));

        // Die Suche gibt es im alten Design nicht: Sie filtert weder Treffer noch Sichtungen
        $crawler = $this->client->request('GET', '/?suche=PHP');
        self::assertResponseIsSuccessful();
        self::assertSame(['PHP-Entwickler', 'Java-Entwickler'], $alteTitel($crawler, 'treffer-titel'));
        $crawler = $this->client->request('GET', '/sichtungen?suche=PHP');
        self::assertResponseIsSuccessful();
        self::assertEqualsCanonicalizing(['PHP gescheitert', 'Java gescheitert'], $alteTitel($crawler, 'sichtung-titel'));

        // Die Entfernung bietet das alte Design nicht an: Es sortiert nach dem Standard und zeigt ihn
        $crawler = $this->client->request('GET', '/?sortierung=entfernung');
        self::assertResponseIsSuccessful();
        self::assertSame(['PHP-Entwickler', 'Java-Entwickler'], $alteTitel($crawler, 'treffer-titel'));
        self::assertSame('score', $crawler->filter('#filter-sortierung option[selected]')->attr('value'));
    }

    private function anmelden(bool $apiKey = true): Jobsuchender
    {
        $jobsuchender = $this->jobsuchendenAnlegen('anna@example.org', istAdmin: true);
        $this->client->disableReboot();
        $this->client->loginUser($jobsuchender);
        $antwort = new Response();
        self::getContainer()->get(NeuesDesign::class)->einschalten(new Request(), $antwort);
        $this->client->getCookieJar()->set(new Cookie(NeuesDesign::COOKIE, (string) $antwort->headers->getCookies()[0]->getValue()));
        if ($apiKey) {
            $this->apiKeyHinterlegen($jobsuchender);
        }

        return $jobsuchender;
    }

    private function stelleAnlegen(string $titel, string $firma = 'Beispiel GmbH', Arbeitsmodell $arbeitsmodell = Arbeitsmodell::Unbekannt, bool $nichtMehrAusgeschrieben = false): Stelle
    {
        $stelle = new Stelle($firma, $titel, new \DateTimeImmutable(self::TAG1));
        $stelle->setArbeitsmodell($arbeitsmodell);
        if ($nichtMehrAusgeschrieben) {
            $stelle->alsNichtMehrAusgeschriebenMarkieren(new \DateTimeImmutable(self::TAG2));
        }
        $this->em()->persist($stelle);
        $this->em()->flush();

        return $stelle;
    }

    /**
     * @param list<int>|null $bestandeneSuchprofile ohne Angabe ein Suchprofil mit ID 1 (gibt es nicht wirklich)
     */
    private function trefferAnlegen(
        Jobsuchender $jobsuchender,
        Stelle $stelle,
        ?array $bestandeneSuchprofile = null,
        Bewerbungsstand $stand = Bewerbungsstand::Neu,
        ?int $entfernungKm = null,
        string $trefferSeit = self::TAG1,
    ): Sichtung {
        $sichtung = new Sichtung($this->frisch($jobsuchender), $stelle, new \DateTimeImmutable($trefferSeit));
        $sichtung->ergebnisUebernehmen(new Sichtungsergebnis($bestandeneSuchprofile ?? [1], [], $entfernungKm), new \DateTimeImmutable($trefferSeit));
        if (Bewerbungsstand::Neu !== $stand) {
            $sichtung->standWechseln($stand, new \DateTimeImmutable($trefferSeit));
        }
        $this->em()->persist($sichtung);
        $this->em()->flush();

        return $sichtung;
    }

    /**
     * @param list<array{suchprofil_id: int, suchprofil: string, gruende: list<string>}>|null $filtergruende
     */
    private function gescheitertAnlegen(Jobsuchender $jobsuchender, Stelle $stelle, ?array $filtergruende = null): Sichtung
    {
        $sichtung = new Sichtung($this->frisch($jobsuchender), $stelle, new \DateTimeImmutable(self::TAG1));
        $sichtung->ergebnisUebernehmen(new Sichtungsergebnis([], $filtergruende ?? [[
            'suchprofil_id' => 1,
            'suchprofil' => 'Irgendein Suchprofil',
            'gruende' => ['Kein Keyword in Titel oder Beschreibung'],
        ]]), new \DateTimeImmutable(self::TAG1));
        $this->em()->persist($sichtung);
        $this->em()->flush();

        return $sichtung;
    }

    /**
     * @param array<string, mixed> $ausText Angaben aus dem Text wie in der Antwort des LLM
     */
    private function bewertungAnlegen(Sichtung $sichtung, int $score, array $ausText = []): Bewertung
    {
        $antwort = Bewertungsantwort::pruefen([
            'score' => $score,
            'begruendung' => 'Passt.',
            'pro' => [],
            'contra' => [],
            'datengrundlage' => 'gut',
            'aus_text' => $ausText,
        ]);
        $bewertung = new Bewertung($sichtung, $antwort, 'claude-haiku-5-5', 1, new \DateTimeImmutable(self::TAG2));
        $this->em()->persist($bewertung);
        $this->em()->flush();

        return $bewertung;
    }

    private function suchprofilAnlegen(Jobsuchender $jobsuchender, string $name): Suchprofil
    {
        return $this->suchprofilDirektAnlegen($jobsuchender, $name);
    }

    /**
     * Gruppen der Liste als [Überschrift, Titel der Stellen], nach Kennung.
     *
     * @return array<string, array{string, list<string>}>
     */
    private static function gruppen(Crawler $crawler): array
    {
        $gruppen = [];
        $crawler->filter('main section.gruppe')->each(static function (Crawler $gruppe) use (&$gruppen): void {
            $gruppen[substr((string) $gruppe->attr('id'), \strlen('gruppe-'))] = [
                trim((string) preg_replace('/\s+/', ' ', $gruppe->filter('h2')->text())),
                self::titelIn($gruppe, ''),
            ];
        });

        return $gruppen;
    }

    private static function gruppenkopf(Crawler $crawler): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $crawler->filter('main section.gruppe h2')->text()));
    }

    /**
     * Aktive Chips als [Text, Link], nach Parameter.
     *
     * @return array<string, array{string, string}>
     */
    private static function chips(Crawler $crawler): array
    {
        $chips = [];
        $crawler->filter('#aktive-filter a.chip')->each(static function (Crawler $chip) use (&$chips): void {
            $chips[(string) $chip->attr('data-parameter')] = [trim($chip->text()), (string) $chip->attr('href')];
        });

        return $chips;
    }

    /**
     * Reiter als [Text, Zahl, gewählt].
     *
     * @return list<array{string, ?string, bool}>
     */
    private static function reiter(Crawler $crawler): array
    {
        return $crawler->filter('.bereichskopf .reiter a')->each(static fn (Crawler $a): array => [
            trim($a->getNode(0)?->firstChild->textContent ?? ''),
            $a->filter('sup')->count() > 0 ? $a->filter('sup')->text() : null,
            'page' === $a->attr('aria-current'),
        ]);
    }

    /**
     * @return list<string>
     */
    private static function titelIn(Crawler $crawler, string $bereich): array
    {
        $stellen = '' === $bereich ? $crawler->filter('article.stelle h3') : $crawler->filter($bereich.' article.stelle h3');

        return $stellen->each(static fn (Crawler $titel): string => trim($titel->text()));
    }

    /**
     * @return list<string>
     */
    private function titel(string $url): array
    {
        $crawler = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();

        return self::titelIn($crawler, 'main');
    }

    /**
     * @return array<string, string>
     */
    private function optionen(string $name): array
    {
        $optionen = [];
        $this->client->getCrawler()->filter('select[name="'.$name.'"] option')->each(static function (Crawler $option) use (&$optionen): void {
            $optionen[(string) $option->attr('value')] = trim($option->text());
        });

        return $optionen;
    }

    /**
     * Nach einer Anfrage im Test kennt der EntityManager den Jobsuchenden nicht mehr.
     */
    private function frisch(Jobsuchender $jobsuchender): Jobsuchender
    {
        return $this->em()->contains($jobsuchender) ? $jobsuchender : $this->em()->find(Jobsuchender::class, $jobsuchender->getId()) ?? $jobsuchender;
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
