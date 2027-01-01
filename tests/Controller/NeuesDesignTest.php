<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Jobsuchender;
use App\Service\Design\Darstellung;
use App\Service\Design\NeuesDesign;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Grundgerüst des neuen Designs hinter einem Schalter (#346): Schalter nur für Admins und je Gerät, Rahmen mit
 * Navigation und Kontomenü, alle heutigen Menüpunkte erreichbar, nichts von fremden Servern.
 */
final class NeuesDesignTest extends WebTestCase
{
    use TestzustandZuruecksetzen;
    use JobsuchendeAnlegen;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
    }

    public function testOhneSchalterSiehtEinAdminDasAlteDesign(): void
    {
        $this->anmelden(istAdmin: true);

        $crawler = $this->client->request('GET', '/einstellungen');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('header.kopf nav.navigation');
        self::assertSelectorNotExists('body.neu');
        self::assertSame('aus', $crawler->filter('#neues-design strong')->text());
        self::assertSame('false', $crawler->filter('#neues-design button[role="switch"]')->attr('aria-checked'));
    }

    public function testEinAdminSchaltetDasNeueDesignEinUndWiederAus(): void
    {
        $this->anmelden(istAdmin: true);
        $this->client->request('GET', '/einstellungen');

        $this->client->submitForm('Neues Design ansehen');

        self::assertResponseRedirects('/einstellungen#neues-design', Response::HTTP_SEE_OTHER);
        $cookie = $this->client->getCookieJar()->get(NeuesDesign::COOKIE);
        self::assertNotNull($cookie);
        self::assertTrue($cookie->isHttpOnly());
        self::assertGreaterThan(time() + 300 * 86400, (int) $cookie->getExpiresTime(), 'Der Schalter gilt dauerhaft auf dem Gerät');

        $crawler = $this->client->followRedirect();
        self::assertSelectorExists('body.neu');
        self::assertSelectorNotExists('header.kopf');
        self::assertSame('an', $crawler->filter('#neues-design strong')->text());
        self::assertSame('true', $crawler->filter('#neues-design button[role="switch"]')->attr('aria-checked'));
        self::assertStringContainsString('Das neue Design ist auf diesem Gerät an.', $crawler->filter('.meldungen')->text());

        $this->client->submitForm('Neues Design ansehen');
        $this->client->followRedirect();

        self::assertNull($this->client->getCookieJar()->get(NeuesDesign::COOKIE));
        self::assertSelectorNotExists('body.neu');
        self::assertSelectorExists('header.kopf');
        self::assertSelectorTextContains('.hinweis.erfolg', 'Das neue Design ist auf diesem Gerät aus.');
    }

    public function testEinNormalesKontoSiehtDenSchalterNichtUndDarfIhnNichtSetzen(): void
    {
        $this->anmelden();

        $this->client->request('GET', '/einstellungen');
        self::assertSelectorNotExists('#neues-design');

        $this->client->request('POST', '/einstellungen/neues-design', ['an' => '1', '_token' => 'egal']);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertNull($this->client->getCookieJar()->get(NeuesDesign::COOKIE));
    }

    public function testDerSchalterVerlangtEinGueltigesCsrfToken(): void
    {
        $this->anmelden(istAdmin: true);

        $this->client->request('POST', '/einstellungen/neues-design', ['an' => '1', '_token' => 'falsch']);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertNull($this->client->getCookieJar()->get(NeuesDesign::COOKIE));
    }

    public function testEinCookieVonHandBringtEinemNormalenKontoNichts(): void
    {
        $this->anmelden();

        foreach (['an', 'an.'.str_repeat('0', 64), '1', $this->gueltigesCookie()] as $wert) {
            $this->client->getCookieJar()->set(new Cookie(NeuesDesign::COOKIE, $wert));
            $this->client->request('GET', '/suchprofile');

            self::assertResponseIsSuccessful();
            self::assertSelectorNotExists('body.neu', 'Cookie „'.$wert.'“');
            self::assertSelectorExists('header.kopf');
        }
    }

    public function testEinGefaelschtesCookieWirktAuchOhneAnmeldungNicht(): void
    {
        $this->client->getCookieJar()->set(new Cookie(NeuesDesign::COOKIE, 'an.'.str_repeat('a', 64)));

        $this->client->request('GET', '/anmelden');

        self::assertSelectorNotExists('body.neu');
    }

    /**
     * Der Schalter gilt je Gerät, damit der Admin auch Anmeldung und öffentliche Seiten prüfen kann.
     *
     * @return iterable<string, array{string}>
     */
    public static function oeffentlicheSeiten(): iterable
    {
        yield 'Anmeldung' => ['/anmelden'];
        yield 'Registrierung' => ['/registrieren'];
        yield 'Passwort vergessen' => ['/passwort-vergessen'];
        yield 'Datenschutz' => ['/datenschutz'];
    }

    #[DataProvider('oeffentlicheSeiten')]
    public function testMitSchalterErscheinenOeffentlicheSeitenImNeuenRahmen(string $pfad): void
    {
        $this->client->getCookieJar()->set(new Cookie(NeuesDesign::COOKIE, $this->gueltigesCookie()));

        $crawler = $this->client->request('GET', $pfad);

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('body.neu.tuer');
        self::assertSelectorNotExists('.navigation-neu');
        self::assertSelectorNotExists('.kontomenue');
        self::assertSame('/datenschutz', $crawler->filter('.fuss-neu a')->attr('href'));
    }

    public function testDieAlteSeiteErscheintImNeuenRahmen(): void
    {
        $this->mitNeuemDesignAnmelden();

        $crawler = $this->client->request('GET', '/suchprofile');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('body.neu.angemeldet');
        self::assertSelectorTextContains('main#inhalt .inhalt h1', 'Suchprofile');
        self::assertSelectorExists('link[rel="stylesheet"][href*="/styles/neu/farben"]');
        self::assertSame('Mein Profil', trim($crawler->filter('.navigation-neu [aria-current="page"]')->text()));
        self::assertSame('Suchprofile', $crawler->filter('.reiter [aria-current="page"]')->text());
    }

    public function testNavigationHeuteStellenBewerbungenMeinProfil(): void
    {
        $this->mitNeuemDesignAnmelden();

        $crawler = $this->client->request('GET', '/bewerbungen');

        self::assertSame(
            [['Heute', '/'], ['Stellen', '/'], ['Bewerbungen', '/bewerbungen'], ['Mein Profil', '/kandidatenprofil']],
            $crawler->filter('nav.navigation-neu a')->each(static fn (Crawler $a): array => [trim($a->text()), (string) $a->attr('href')]),
        );
        self::assertSame('Bewerbungen', trim($crawler->filter('.navigation-neu [aria-current="page"]')->text()));
    }

    /**
     * @return iterable<string, array{string, ?string, ?string}>
     */
    public static function seitenImBereich(): iterable
    {
        yield 'Trefferliste' => ['/', 'Stellen', 'Treffer'];
        yield 'Sichtungen' => ['/sichtungen', 'Stellen', 'Aussortiert'];
        yield 'Stelle hinzufügen' => ['/stelle-hinzufuegen', 'Stellen', null];
        yield 'Bewerbungen' => ['/bewerbungen', 'Bewerbungen', null];
        yield 'Kandidatenprofil' => ['/kandidatenprofil', 'Mein Profil', 'Lebenslauf'];
        yield 'Suchprofil anlegen' => ['/suchprofile/neu', 'Mein Profil', 'Suchprofile'];
        yield 'Unterlagen' => ['/unterlagen', 'Mein Profil', 'Unterlagen'];
        yield 'Einstellungen (Kontomenü)' => ['/einstellungen', null, null];
        yield 'Status (Kontomenü)' => ['/status', null, null];
        yield 'Datenschutz (Kontomenü)' => ['/datenschutz', null, null];
    }

    #[DataProvider('seitenImBereich')]
    public function testDerBereichDerSeiteIstHervorgehoben(string $pfad, ?string $punkt, ?string $reiter): void
    {
        $this->mitNeuemDesignAnmelden(istAdmin: true);

        $crawler = $this->client->request('GET', $pfad);

        self::assertResponseIsSuccessful();
        $aktuell = $crawler->filter('.navigation-neu [aria-current="page"]');
        self::assertSame(null === $punkt ? 0 : 1, $aktuell->count());
        if (null !== $punkt) {
            self::assertSame($punkt, trim($aktuell->text()));
        }
        $aktuellerReiter = $crawler->filter('.reiter [aria-current="page"]');
        self::assertSame(null === $reiter ? 0 : 1, $aktuellerReiter->count());
        if (null !== $reiter) {
            self::assertSame($reiter, $aktuellerReiter->text());
        }
    }

    /**
     * Jeder Punkt der heutigen Navigation samt „Abmelden“ und dem Link „Anbieter und Datenschutz“ ist im neuen Rahmen
     * erreichbar: direkt in Navigation, Kopfleiste und Kontomenü, oder als Reiter im Bereich, zu dem er gehört.
     */
    public function testAlleHeutigenMenuepunkteSindErreichbar(): void
    {
        $this->mitNeuemDesignAnmelden(istAdmin: true);

        $crawler = $this->client->request('GET', '/einstellungen');
        $ueberall = $this->linkZiele($crawler->filter('.kopfleiste'));
        $imBereichStellen = $this->linkZiele($this->client->request('GET', '/')->filter('.bereichskopf'));
        $imBereichProfil = $this->linkZiele($this->client->request('GET', '/kandidatenprofil')->filter('.bereichskopf'));

        foreach (['/', '/bewerbungen', '/stelle-hinzufuegen', '/kandidatenprofil', '/einstellungen', '/status', '/konten', '/datenschutz'] as $ziel) {
            self::assertContains($ziel, $ueberall, $ziel.' fehlt in Kopfleiste, Navigation oder Kontomenü');
        }
        self::assertContains('/sichtungen', $imBereichStellen);
        self::assertContains('/suchprofile', $imBereichProfil);
        self::assertContains('/unterlagen', $imBereichProfil);
        self::assertCount(1, $crawler->filter('.kontomenue form[action="/abmelden"] button:contains("Abmelden")'));
    }

    public function testNurAdminsSehenStatusUndKontenMitDerZahlOffenerAnfragen(): void
    {
        $this->jobsuchendenAnlegen('wartet@example.org', zugelassen: false);
        $this->mitNeuemDesignAnmelden(istAdmin: true);

        $crawler = $this->client->request('GET', '/bewerbungen');

        self::assertSame(['Einstellungen', 'Status', 'Konten 1 offen', 'Datenschutz', 'Abmelden'], $crawler->filter('.kontomenue .menue li')->each(
            static fn (Crawler $punkt): string => trim((string) preg_replace('/\s+/', ' ', $punkt->text())),
        ));
        self::assertSame('1', $crawler->filter('.kontomenue summary .zahl')->text());
        self::assertSame('Kontomenü, 1 offene Anfrage', $crawler->filter('.kontomenue summary')->attr('aria-label'));
    }

    public function testDasLabelDesKontomenuesNenntMehrereOffeneAnfragenInDerMehrzahl(): void
    {
        $this->jobsuchendenAnlegen('wartet@example.org', zugelassen: false);
        $this->jobsuchendenAnlegen('wartet-auch@example.org', zugelassen: false);
        $this->mitNeuemDesignAnmelden(istAdmin: true);

        $crawler = $this->client->request('GET', '/bewerbungen');

        self::assertSame('2', $crawler->filter('.kontomenue summary .zahl')->text());
        self::assertSame('Kontomenü, 2 offene Anfragen', $crawler->filter('.kontomenue summary')->attr('aria-label'));
    }

    public function testEinAdminSiehtOhneOffeneAnfragenKeineZahl(): void
    {
        $this->mitNeuemDesignAnmelden(istAdmin: true);

        $crawler = $this->client->request('GET', '/bewerbungen');

        self::assertCount(0, $crawler->filter('.kontomenue .zahl, .kontomenue .offene-anfragen'));
        self::assertSame('Kontomenü', $crawler->filter('.kontomenue summary')->attr('aria-label'));
    }

    /**
     * Kontomenü ohne JavaScript: ein <details>, das der Browser selbst öffnet; Abmelden und Darstellung sind Formulare.
     */
    public function testKontomenueGehtOhneJavaScript(): void
    {
        $this->mitNeuemDesignAnmelden(istAdmin: true, email: 'erika.beispiel@example.org');

        $crawler = $this->client->request('GET', '/bewerbungen');

        $menue = $crawler->filter('details.kontomenue');
        self::assertCount(1, $menue);
        self::assertSame('EB', trim($menue->filter('summary .initialen')->text()));
        self::assertSame('erika.beispiel@example.org', $menue->filter('.konto-adresse')->text());
        self::assertSame('post', $menue->filter('form.darstellung')->attr('method'));
        self::assertSame(
            [['Wie das Gerät', 'true'], ['Hell', 'false'], ['Dunkel', 'false']],
            $menue->filter('form.darstellung button')->each(static fn (Crawler $knopf): array => [$knopf->text(), (string) $knopf->attr('aria-pressed')]),
        );
        self::assertSame('geraet', $crawler->filter('body')->attr('data-darstellung'));
    }

    public function testDarstellungDunkelUndWiederWieDasGeraet(): void
    {
        $this->mitNeuemDesignAnmelden(istAdmin: true);
        $this->client->request('GET', '/bewerbungen?ansicht=karten');

        $this->client->submitForm('Dunkel');

        self::assertResponseRedirects('/bewerbungen?ansicht=karten', Response::HTTP_SEE_OTHER);
        self::assertSame('dunkel', $this->client->getCookieJar()->get(Darstellung::COOKIE)?->getValue());
        $crawler = $this->client->followRedirect();
        self::assertSame('dunkel', $crawler->filter('body')->attr('data-darstellung'));
        self::assertSame('true', $crawler->filter('form.darstellung button[value="dunkel"]')->attr('aria-pressed'));

        $this->client->submitForm('Wie das Gerät');
        $crawler = $this->client->followRedirect();

        self::assertNull($this->client->getCookieJar()->get(Darstellung::COOKIE));
        self::assertSame('geraet', $crawler->filter('body')->attr('data-darstellung'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function fremdeZiele(): iterable
    {
        yield 'fremder Server' => ['https://fremd.example/'];
        yield 'ohne Schema' => ['//fremd.example/'];
        yield 'Backslash' => ['/\\fremd.example/'];
        yield 'Tabulator' => ["/\t/fremd.example/"];
        yield 'Zeilenumbruch' => ["/\n/fremd.example/"];
        yield 'leer' => [''];
        // Eine Seite, die es nur per POST gibt (z. B. ein Formular mit Fehlern), ergäbe per GET einen 405.
        yield 'reine POST-Route' => ['/einstellungen/neues-design'];
        yield 'unbekannte Seite' => ['/gibt-es-nicht'];
    }

    #[DataProvider('fremdeZiele')]
    public function testDarstellungLeitetNurAufEigeneSeitenZurueck(string $ziel): void
    {
        $this->mitNeuemDesignAnmelden();
        $crawler = $this->client->request('GET', '/bewerbungen');
        $formular = $crawler->selectButton('Hell')->form();
        $formular['ziel'] = $ziel;

        $this->client->submit($formular);

        self::assertResponseRedirects('/', Response::HTTP_SEE_OTHER);
    }

    public function testDarstellungVerlangtEinGueltigesCsrfTokenUndEinenBekanntenWert(): void
    {
        $this->mitNeuemDesignAnmelden();
        $this->client->request('POST', '/darstellung', ['darstellung' => 'dunkel', '_token' => 'falsch']);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $crawler = $this->client->request('GET', '/bewerbungen');
        $token = (string) $crawler->filter('form.darstellung input[name="_token"]')->attr('value');
        $this->client->request('POST', '/darstellung', ['darstellung' => 'lila', '_token' => $token]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertNull($this->client->getCookieJar()->get(Darstellung::COOKIE));
    }

    public function testDieDarstellungWirktNurImNeuenDesign(): void
    {
        $this->anmelden();
        $this->client->getCookieJar()->set(new Cookie(Darstellung::COOKIE, 'dunkel'));

        $this->client->request('GET', '/bewerbungen');

        self::assertSelectorNotExists('body[data-darstellung]');
    }

    /**
     * Kein Abruf an fremde Server: Stylesheets, Skripte, Bilder und Schriften kommen von der eigenen Seite.
     *
     * @return iterable<string, array{string, bool}>
     */
    public static function seitenOhneFremdeServer(): iterable
    {
        yield 'Anmeldung' => ['/anmelden', false];
        yield 'Trefferliste' => ['/', true];
        yield 'Einstellungen' => ['/einstellungen', true];
    }

    #[DataProvider('seitenOhneFremdeServer')]
    public function testKeinAbrufGehtAnFremdeServer(string $pfad, bool $angemeldet): void
    {
        if ($angemeldet) {
            $this->mitNeuemDesignAnmelden(istAdmin: true);
        } else {
            $this->client->getCookieJar()->set(new Cookie(NeuesDesign::COOKIE, $this->gueltigesCookie()));
        }

        $crawler = $this->client->request('GET', $pfad);

        self::assertSelectorExists('body.neu');
        $adressen = $crawler->filter('link[href], script[src], img[src], source[src], source[srcset], iframe[src], video[src], audio[src], object[data], embed[src]')->each(
            static fn (Crawler $element): string => (string) ($element->attr('href') ?? $element->attr('src') ?? $element->attr('srcset') ?? $element->attr('data')),
        );
        self::assertNotSame([], $adressen);
        foreach ($adressen as $adresse) {
            self::assertMatchesRegularExpression('#^(/(?!/)|data:)#', $adresse, 'Abruf von außerhalb: '.$adresse);
        }
        // Auch Inline-Skripte und -Stile dürfen nichts von fremden Hosts nachladen (z. B. ein Polyfill für Import-Maps).
        // Links, denen man selbst folgt, sind kein Abruf; ebenso der SVG-Namensraum.
        $inhalt = (string) $this->client->getResponse()->getContent();
        $inhalt = (string) preg_replace('#<a\s[^>]*>#i', '<a>', $inhalt);
        $inhalt = (string) preg_replace('#\s(xmlns(:\w+)?)="http://www\.w3\.org/[^"]*"#', '', $inhalt);
        $inhalt = str_replace(['%22http://www.w3.org/2000/svg%22', "'http://www.w3.org/2000/svg'"], '', $inhalt);
        preg_match_all('#(?:https?:)?//[a-z0-9.-]+\.[a-z]{2,}#i', $inhalt, $fremd);
        self::assertSame([], $fremd[0], 'Seiteninhalt nennt einen fremden Host');
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function beideDesigns(): iterable
    {
        yield 'altes Design' => [false];
        yield 'neues Design' => [true];
    }

    /**
     * Browser ohne Import-Maps (vor 2023) bekommen in beiden Designs wie bisher das Polyfill es-module-shims, aber
     * aus assets/vendor statt von ga.jspm.io.
     */
    #[DataProvider('beideDesigns')]
    public function testDasPolyfillFuerImportMapsKommtInBeidenDesignsVonDerEigenenSeite(bool $neu): void
    {
        if ($neu) {
            $this->mitNeuemDesignAnmelden();
        } else {
            $this->anmelden();
        }

        $this->client->request('GET', '/bewerbungen');

        self::assertResponseIsSuccessful();
        self::assertCount($neu ? 1 : 0, $this->client->getCrawler()->filter('body.neu'));
        $inhalt = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString("HTMLScriptElement.supports('importmap')", $inhalt);
        self::assertMatchesRegularExpression("#script\\.src = '/assets/vendor/es-module-shims/es-module-shims\\.index-[^']+\\.js';#", $inhalt);
        self::assertStringNotContainsString('jspm', $inhalt);
        self::assertFileExists(\dirname(__DIR__, 2).'/assets/vendor/es-module-shims/es-module-shims.index.js');
    }

    public function testDieStylesheetsLadenNichtsVonFremdenServernUndDieSchriftenLiegenImRepo(): void
    {
        $ordner = \dirname(__DIR__, 2).'/assets/styles/neu';
        $dateien = glob($ordner.'/*.css') ?: [];
        self::assertNotEmpty($dateien);

        $schriften = 0;
        foreach ($dateien as $datei) {
            $css = (string) file_get_contents($datei);
            self::assertDoesNotMatchRegularExpression('/@import/i', $css, basename($datei));
            preg_match_all('/url\(\s*["\']?([^"\')]+)/i', $css, $treffer);
            foreach ($treffer[1] as $adresse) {
                self::assertDoesNotMatchRegularExpression('#^(https?:)?//#i', $adresse, basename($datei).': '.$adresse);
                self::assertFileExists($ordner.'/'.$adresse, basename($datei).': '.$adresse);
                ++$schriften;
            }
        }
        self::assertSame(4, $schriften, 'Funnel Display und Funnel Sans, je Latein und erweitertes Latein');
        self::assertFileExists(\dirname(__DIR__, 2).'/assets/fonts/OFL.txt');
    }

    public function testDieDatenschutzerklaerungNenntDieCookiesFuerDieDarstellung(): void
    {
        $crawler = $this->client->request('GET', '/datenschutz');

        self::assertStringContainsString('Darstellung hell oder dunkel', $crawler->filter('#darstellung-cookies')->text());
        self::assertStringContainsString('das neue Design einschalten', $crawler->filter('#darstellung-cookies')->text());
        self::assertStringContainsString('Die Cookies für die Darstellung setzt die App nur, wenn du', $crawler->filter('#cookies')->text());
    }

    private function anmelden(bool $istAdmin = false, string $email = 'anna@example.org'): Jobsuchender
    {
        $jobsuchender = $this->jobsuchendenAnlegen($email, $istAdmin);
        $this->client->loginUser($jobsuchender);

        return $jobsuchender;
    }

    private function mitNeuemDesignAnmelden(bool $istAdmin = true, string $email = 'anna@example.org'): void
    {
        $vorhanden = self::getContainer()->get('doctrine')->getRepository(Jobsuchender::class)->findOneBy(['email' => $email]);
        $jobsuchender = $vorhanden instanceof Jobsuchender ? $vorhanden : $this->jobsuchendenAnlegen($email, $istAdmin);
        $this->client->loginUser($jobsuchender);
        $this->client->getCookieJar()->set(new Cookie(NeuesDesign::COOKIE, $this->gueltigesCookie()));
    }

    private function gueltigesCookie(): string
    {
        $antwort = new Response();
        self::getContainer()->get(NeuesDesign::class)->einschalten(new Request(), $antwort);

        return (string) $antwort->headers->getCookies()[0]->getValue();
    }

    /**
     * @return list<string>
     */
    private function linkZiele(Crawler $bereich): array
    {
        return array_values(array_unique($bereich->filter('a[href]')->each(static fn (Crawler $a): string => (string) $a->attr('href'))));
    }
}
