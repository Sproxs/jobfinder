<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Entity\Suchprofil;
use App\Service\Geocoding\Geocoder;
use App\Service\Geocoding\Geocodierung;
use App\Service\Llm\Llm;
use App\Service\Sichtung\Sichtungsergebnis;
use App\Service\Suchprofil\SuchprofilAngaben;
use App\Tests\GeocoderAttrappe;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\LlmAnbieterAttrappe;
use App\Tests\LlmBauen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\FileFormField;

/**
 * Kopfnavigation (Konzept § 4.7, #204): „Treffer“ als erster Punkt, hervorgehobener Punkt der geöffneten Seite.
 */
final class KopfnavigationTest extends WebTestCase
{
    use TestzustandZuruecksetzen;
    use JobsuchendeAnlegen;
    use LlmBauen;

    private const string AM = '2026-11-27 09:00:00';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    public function testTrefferStehtAlsErsterPunktVorSichtungenUndFuehrtZurTrefferliste(): void
    {
        $this->anmelden();

        $crawler = $this->client->request('GET', '/einstellungen');

        self::assertResponseIsSuccessful();
        $punkte = $this->punkte($crawler);
        self::assertSame(['Treffer', '/'], $punkte[0]);
        self::assertSame(['Sichtungen', '/sichtungen'], $punkte[1]);
        self::assertSame(['Bewerbungen', '/bewerbungen'], $punkte[2]);
    }

    public function testDasLogoFuehrtWeiterhinZurTrefferliste(): void
    {
        $this->anmelden();

        $crawler = $this->client->request('GET', '/einstellungen');

        self::assertSame('/', $crawler->filter('.kopf a.marke')->attr('href'));
    }

    public function testOhneAnmeldungKeineNavigation(): void
    {
        $this->client->request('GET', '/anmelden');

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('nav.navigation');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function seitenMitPunkt(): iterable
    {
        yield 'Trefferliste' => ['/', 'Treffer'];
        yield 'Detailansicht' => ['/treffer/{treffer}', 'Treffer'];
        yield 'alle offenen neu bewerten' => ['/treffer/neu-bewerten', 'Treffer'];
        yield 'ältere Treffer bewerten' => ['/treffer/aeltere-bewerten', 'Treffer'];
        yield 'Sichtungen' => ['/sichtungen', 'Sichtungen'];
        yield 'Bewerbungen' => ['/bewerbungen', 'Bewerbungen'];
        yield 'Stelle hinzufügen' => ['/stelle-hinzufuegen', 'Stelle hinzufügen'];
        yield 'Suchprofile' => ['/suchprofile', 'Suchprofile'];
        yield 'Suchprofil anlegen' => ['/suchprofile/neu', 'Suchprofile'];
        yield 'Suchprofil bearbeiten' => ['/suchprofile/{suchprofil}/bearbeiten', 'Suchprofile'];
        yield 'Kandidatenprofil' => ['/kandidatenprofil', 'Kandidatenprofil'];
        yield 'Unterlagen' => ['/unterlagen', 'Unterlagen'];
        yield 'Einstellungen' => ['/einstellungen', 'Einstellungen'];
        yield 'Konto löschen' => ['/einstellungen/konto-loeschen', 'Einstellungen'];
        yield 'Status' => ['/status', 'Status'];
        yield 'Konten' => ['/konten', 'Konten'];
    }

    #[DataProvider('seitenMitPunkt')]
    public function testDerPunktDerGeoeffnetenSeiteIstHervorgehoben(string $pfad, string $punkt): void
    {
        $crawler = $this->aufrufen($pfad);

        self::assertResponseIsSuccessful();
        $this->assertHervorgehoben($crawler, $punkt);
    }

    /**
     * Unterseiten, die über eine POST-Route ausgeliefert werden, zählen ebenso zu ihrem Punkt.
     */
    public function testVorausgefuelltesFormularGehoertZuStelleHinzufuegen(): void
    {
        $jobsuchender = $this->anmelden();
        $this->apiKeyHinterlegen($jobsuchender);
        self::getContainer()->set(Llm::class, $this->llmBauen(new LlmAnbieterAttrappe(daten: [
            'firma' => 'Muster GmbH',
            'titel' => 'PHP-Entwickler (m/w/d)',
            'orte' => ['82377 Penzberg'],
            'beschreibung' => 'Symfony.',
        ])));
        $crawler = $this->client->request('GET', '/stelle-hinzufuegen');

        $crawler = $this->client->submit($crawler->filter('form.vorausfuellen')->form(['text' => 'Muster GmbH sucht PHP-Entwickler.']));

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#angaben .hinweis.erfolg', 'Vorausgefüllt');
        self::assertSame('/stelle-hinzufuegen/vorausfuellen', $this->client->getRequest()->getPathInfo());
        $this->assertHervorgehoben($crawler, 'Stelle hinzufügen');
    }

    public function testFormularNachLinkGehoertZuStelleHinzufuegen(): void
    {
        $this->anmelden();
        $crawler = $this->client->request('GET', '/stelle-hinzufuegen');

        $crawler = $this->client->submit($crawler->filter('form.per-link')->form(['link' => 'kein Link']));

        self::assertResponseStatusCodeSame(422);
        self::assertSame('/stelle-hinzufuegen/url', $this->client->getRequest()->getPathInfo());
        $this->assertHervorgehoben($crawler, 'Stelle hinzufügen');
    }

    public function testLebenslaufAusPdfGehoertZumKandidatenprofil(): void
    {
        $this->anmelden();
        self::getContainer()->set(Geocoder::class, new GeocoderAttrappe(Geocodierung::gefunden(47.7529, 11.3766)));
        $crawler = $this->client->request('GET', '/kandidatenprofil');
        $formular = $crawler->selectButton('PDF lesen')->form();
        $feld = $formular['lebenslauf_pdf[pdf]'];
        self::assertInstanceOf(FileFormField::class, $feld);
        $feld->upload(__DIR__.'/../Fixtures/lebenslauf/lebenslauf.pdf');

        $crawler = $this->client->submit($formular);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Lebenslauf aus PDF übernehmen');
        $this->assertHervorgehoben($crawler, 'Kandidatenprofil');

        $crawler = $this->client->request('POST', '/kandidatenprofil/lebenslauf-uebernehmen', ['lebenslauf_uebernehmen' => [
            'lebenslauf' => 'Text', '_token' => 'falsch',
        ]]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('h1', 'Lebenslauf aus PDF übernehmen');
        $this->assertHervorgehoben($crawler, 'Kandidatenprofil');
    }

    public function testKontoLoeschenMitFalschemPasswortGehoertZuEinstellungen(): void
    {
        $this->anmelden();
        $this->client->request('GET', '/einstellungen/konto-loeschen');

        $crawler = $this->client->submitForm('Ja, Konto löschen', ['passwort' => 'falsch']);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.hinweis.fehler', 'Das Passwort stimmt nicht');
        $this->assertHervorgehoben($crawler, 'Einstellungen');
    }

    public function testSeiteOhneEigenenPunktMarkiertKeinen(): void
    {
        $crawler = $this->aufrufen('/datenschutz');

        self::assertResponseIsSuccessful();
        self::assertCount(10, $crawler->filter('nav.navigation a'), 'Die Navigation ist da.');
        self::assertCount(0, $crawler->filter('nav.navigation [aria-current]'));
    }

    /**
     * Meldet einen Admin an (damit auch Status und Konten in der Navigation stehen), legt einen Treffer und ein
     * Suchprofil an und ruft die Seite auf; Platzhalter im Pfad werden durch deren IDs ersetzt.
     */
    private function aufrufen(string $pfad): Crawler
    {
        $jobsuchender = $this->anmelden(istAdmin: true);
        $treffer = $this->trefferAnlegen($jobsuchender);
        $suchprofil = $this->suchprofilAnlegen($jobsuchender);

        return $this->client->request('GET', strtr($pfad, [
            '{treffer}' => (string) $treffer->getId(),
            '{suchprofil}' => (string) $suchprofil->getId(),
        ]));
    }

    private function anmelden(bool $istAdmin = false): Jobsuchender
    {
        $jobsuchender = $this->jobsuchendenAnlegen('anna@example.org', $istAdmin);
        $this->client->disableReboot();
        $this->client->loginUser($jobsuchender);

        return $jobsuchender;
    }

    private function trefferAnlegen(Jobsuchender $jobsuchender): Sichtung
    {
        $am = new \DateTimeImmutable(self::AM);
        $stelle = new Stelle('Beispiel GmbH', 'PHP-Entwickler', $am);
        $sichtung = new Sichtung($jobsuchender, $stelle, $am);
        $sichtung->ergebnisUebernehmen(new Sichtungsergebnis([1], [], null), $am);
        $this->em()->persist($stelle);
        $this->em()->persist($sichtung);
        $this->em()->flush();

        return $sichtung;
    }

    private function suchprofilAnlegen(Jobsuchender $jobsuchender): Suchprofil
    {
        $am = new \DateTimeImmutable(self::AM);
        $angaben = new SuchprofilAngaben();
        $angaben->name = 'PHP';
        $angaben->keywords = ['PHP'];
        $angaben->umkreisKm = 30;
        $suchprofil = new Suchprofil($jobsuchender, $am);
        $suchprofil->aendern($angaben, $am);
        $this->em()->persist($suchprofil);
        $this->em()->flush();

        return $suchprofil;
    }

    /**
     * Links der Kopfnavigation als [Text, Ziel], in Reihenfolge.
     *
     * @return list<array{string, string}>
     */
    private function punkte(Crawler $crawler): array
    {
        return $crawler->filter('nav.navigation a')->each(
            static fn (Crawler $link): array => [trim($link->text()), (string) $link->attr('href')],
        );
    }

    private function assertHervorgehoben(Crawler $crawler, string $punkt): void
    {
        $aktuell = $crawler->filter('nav.navigation [aria-current="page"]');
        self::assertCount(1, $aktuell, 'Genau ein Punkt ist hervorgehoben.');
        self::assertSame($punkt, trim($aktuell->text()));
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
