<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Jobsuchender;
use App\Repository\KandidatenprofilRepository;
use App\Service\Geocoding\Geocoder;
use App\Service\Geocoding\Geocodierung;
use App\Service\KandidatenprofilBearbeitung;
use App\Tests\GeocoderAttrappe;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\KandidatenprofilRoh;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\FileFormField;

/**
 * Upload eines Lebenslaufs als PDF: Text auslesen, auf einer Bestätigungsseite zeigen, erst dann übernehmen.
 * Die PDFs in tests/Fixtures/lebenslauf/ sind synthetisch.
 */
final class LebenslaufPdfControllerTest extends WebTestCase
{
    use TestzustandZuruecksetzen;
    use JobsuchendeAnlegen;
    use KandidatenprofilRoh;

    private const string FIXTURES = __DIR__.'/../Fixtures/lebenslauf/';

    private KernelBrowser $client;
    private Jobsuchender $jobsuchender;

    /** @var list<string> */
    private array $temporaereDateien = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->client->loginUser($this->jobsuchender);
        self::getContainer()->set(Geocoder::class, new GeocoderAttrappe(Geocodierung::gefunden(47.7529, 11.3766)));
        self::getContainer()->get(KandidatenprofilBearbeitung::class)
            ->speichern($this->jobsuchender, 'alter Lebenslauf', 'Hybrid', 'Penzberg');
    }

    protected function tearDown(): void
    {
        foreach ($this->temporaereDateien as $datei) {
            @unlink($datei);
        }
        parent::tearDown();
    }

    public function testOhneAnmeldungGehtEsZurAnmeldung(): void
    {
        $client = $this->client;
        $client->getCookieJar()->clear();

        $client->request('POST', '/kandidatenprofil/lebenslauf-pdf');

        self::assertResponseRedirects('/anmelden');
    }

    public function testProfilseiteBietetDenUploadAn(): void
    {
        $crawler = $this->client->request('GET', '/kandidatenprofil');

        $formular = $crawler->filter('form#lebenslauf-pdf');
        self::assertCount(1, $formular);
        self::assertSame('multipart/form-data', $formular->attr('enctype'));
        self::assertSame('false', $formular->attr('data-turbo'));
        self::assertCount(1, $formular->filter('input[type="file"][name="lebenslauf_pdf[pdf]"][accept]'));
        self::assertStringContainsString('5 MB', $formular->text());
    }

    public function testHochgeladenesPdfWirdErstNachBestaetigungUebernommen(): void
    {
        $crawler = $this->hochladen(self::FIXTURES.'lebenslauf.pdf');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Lebenslauf aus PDF übernehmen');
        $vorschau = $crawler->filter('textarea[name="lebenslauf_uebernehmen[lebenslauf]"]')->text(normalizeWhitespace: false);
        self::assertStringStartsWith("Lebenslauf\nErika Musterfrau\n", $vorschau);
        self::assertStringContainsString('Fachinformatikerin für Anwendungsentwicklung', $vorschau);
        self::assertSame('alter Lebenslauf', $this->gespeicherterLebenslauf(), 'Vor der Bestätigung bleibt der alte Lebenslauf.');

        $this->client->submitForm('Übernehmen');

        self::assertResponseRedirects('/kandidatenprofil', 303);
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.erfolg', 'übernommen');
        self::assertStringStartsWith("Lebenslauf\nErika Musterfrau\n", (string) $this->gespeicherterLebenslauf());
        self::assertStringContainsString('Beispiel GmbH', $crawler->filter('textarea[name="kandidatenprofil[lebenslauf]"]')->text());
        self::assertSame('Hybrid', $crawler->filter('textarea[name="kandidatenprofil[prioritaeten]"]')->text());
        self::assertSame('Penzberg', $crawler->filter('input[name="kandidatenprofil[wohnort]"]')->attr('value'));
    }

    public function testTextLaesstSichVorDemUebernehmenBearbeiten(): void
    {
        $this->hochladen(self::FIXTURES.'lebenslauf.pdf');

        $this->client->submitForm('Übernehmen', ['lebenslauf_uebernehmen[lebenslauf]' => "Erika Musterfrau\nvon Hand korrigiert"]);

        self::assertResponseRedirects('/kandidatenprofil', 303);
        self::assertSame("Erika Musterfrau\nvon Hand korrigiert", $this->gespeicherterLebenslauf());
    }

    public function testAbbrechenLaesstDenLebenslaufStehen(): void
    {
        $crawler = $this->hochladen(self::FIXTURES.'lebenslauf.pdf');

        $this->client->click($crawler->selectLink('Abbrechen')->link());

        self::assertResponseIsSuccessful();
        self::assertSame('alter Lebenslauf', $this->gespeicherterLebenslauf());
    }

    public function testGescanntesPdfOhneTextUeberschreibtNichts(): void
    {
        $this->hochladen(self::FIXTURES.'gescannt.pdf');

        $this->assertFehlerUndNichtsUeberschrieben('kein auslesbarer Text');
        self::assertSelectorTextContains('.hinweis.fehler', 'eingescannt');
    }

    public function testKaputtesPdfUeberschreibtNichts(): void
    {
        $this->hochladen(self::FIXTURES.'kaputt.pdf');

        $this->assertFehlerUndNichtsUeberschrieben('konnte nicht gelesen werden');
    }

    public function testNurPdfIstErlaubt(): void
    {
        $datei = $this->temporaereDatei('lebenslauf.txt', "Lebenslauf\nErika Musterfrau\n");

        $this->hochladen($datei);

        $this->assertFehlerUndNichtsUeberschrieben('PDF-Datei');
    }

    public function testPdfUeberDemStandardlimitVonFuenfMegabyteWirdAbgelehnt(): void
    {
        $datei = $this->temporaereDatei('gross.pdf', (string) file_get_contents(self::FIXTURES.'lebenslauf.pdf'));
        file_put_contents($datei, "\n%".str_repeat('x', 5 * 1000 * 1000), \FILE_APPEND);

        $this->hochladen($datei);

        $this->assertFehlerUndNichtsUeberschrieben('zu groß');
    }

    public function testOhneDateiKommtEinHinweis(): void
    {
        $this->client->request('GET', '/kandidatenprofil');
        $this->client->submitForm('PDF lesen');

        $this->assertFehlerUndNichtsUeberschrieben('Wähle eine PDF-Datei');
    }

    public function testUploadOhneGueltigesCsrfTokenWirdAbgelehnt(): void
    {
        $this->client->request('POST', '/kandidatenprofil/lebenslauf-pdf', ['lebenslauf_pdf' => ['_token' => 'falsch']]);

        $this->assertFehlerUndNichtsUeberschrieben('');
    }

    public function testLaesstSichDasProfilNichtEntschluesselnWirdDerTextAusDemPdfNichtUebernommen(): void
    {
        $this->hochladen(self::FIXTURES.'lebenslauf.pdf');
        // Zwischen Lesen und Übernehmen passt der Server-Schlüssel nicht mehr zum Gespeicherten
        $this->kandidatenprofilRohSchreiben($this->jobsuchender, self::mitAnderemSchluesselVerschluesselt('alter Lebenslauf'), self::mitAnderemSchluesselVerschluesselt('Hybrid'));
        $vorher = $this->kandidatenprofilRoh($this->jobsuchender);
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        $this->client->submitForm('Übernehmen');

        self::assertResponseRedirects('/kandidatenprofil', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.fehler', 'nicht übernommen');
        self::assertSelectorExists('#kandidatenprofil-sperre');
        self::assertSame($vorher, $this->kandidatenprofilRoh($this->jobsuchender));
    }

    public function testUebernehmenOhneGueltigesCsrfTokenWirdAbgelehnt(): void
    {
        $this->client->request('POST', '/kandidatenprofil/lebenslauf-uebernehmen', ['lebenslauf_uebernehmen' => [
            'lebenslauf' => 'untergeschoben', '_token' => 'falsch',
        ]]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('alter Lebenslauf', $this->gespeicherterLebenslauf());
    }

    private function hochladen(string $pfad): Crawler
    {
        $crawler = $this->client->request('GET', '/kandidatenprofil');
        $formular = $crawler->selectButton('PDF lesen')->form();
        $feld = $formular['lebenslauf_pdf[pdf]'];
        self::assertInstanceOf(FileFormField::class, $feld);
        $feld->upload($pfad);

        return $this->client->submit($formular);
    }

    private function assertFehlerUndNichtsUeberschrieben(string $meldung): void
    {
        self::assertResponseRedirects('/kandidatenprofil', 303);
        $this->client->followRedirect();
        self::assertSelectorExists('.hinweis.fehler');
        if ('' !== $meldung) {
            self::assertSelectorTextContains('.hinweis.fehler', $meldung);
        }
        self::assertSame('alter Lebenslauf', $this->gespeicherterLebenslauf());
    }

    private function gespeicherterLebenslauf(): ?string
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        $jobsuchender = $em->find(Jobsuchender::class, $this->jobsuchender->getId());
        self::assertInstanceOf(Jobsuchender::class, $jobsuchender);

        return self::getContainer()->get(KandidatenprofilRepository::class)->vonJobsuchendem($jobsuchender)?->getLebenslauf();
    }

    private function temporaereDatei(string $name, string $inhalt): string
    {
        $verzeichnis = sys_get_temp_dir().'/jobfinder-test-'.bin2hex(random_bytes(4));
        mkdir($verzeichnis);
        $pfad = $verzeichnis.'/'.$name;
        file_put_contents($pfad, $inhalt);
        $this->temporaereDateien[] = $pfad;

        return $pfad;
    }
}
