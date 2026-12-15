<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\DokumentArt;
use App\Entity\Jobsuchender;
use App\Service\Dokument\Dokumentenablage;
use App\Service\Llm\ApiKeyVerschluesselung;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\FileFormField;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Seite „Unterlagen“ (#211, Konzept § 4.11): Dokumente hochladen, ansehen/herunterladen und löschen, nur durch den
 * Besitzer.
 */
final class DokumentControllerTest extends WebTestCase
{
    use TestzustandZuruecksetzen;
    use JobsuchendeAnlegen;

    private const string PDF = "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\n%%EOF\n";

    private KernelBrowser $client;

    /** @var list<string> */
    private array $tempDateien = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    protected function tearDown(): void
    {
        foreach ($this->tempDateien as $pfad) {
            @unlink($pfad);
        }
        parent::tearDown();
    }

    public function testOhneAnmeldungGehtEsZurAnmeldung(): void
    {
        $this->client->request('GET', '/unterlagen');

        self::assertResponseRedirects('/anmelden');
    }

    public function testSeiteZeigtFormularMitArtTitelUndStandard(): void
    {
        $this->anmelden('anna@example.org');

        $crawler = $this->client->request('GET', '/unterlagen');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Unterlagen');
        self::assertCount(1, $crawler->filter('input[type=file][name="dokument[datei]"]'));
        $arten = $crawler->filter('#dokument_art label')->each(static fn (Crawler $label): string => $label->text());
        self::assertSame(['Lebenslauf', 'Zeugnis', 'Sonstiges'], $arten);
        self::assertCount(3, $crawler->filter('input[type=radio][name="dokument[art]"]'));
        self::assertCount(1, $crawler->filter('input[name="dokument[titel]"]'));
        self::assertCount(1, $crawler->filter('input[type=checkbox][name="dokument[standard]"]'));
        self::assertStringContainsString('Standard für die Mappe', $crawler->filter('form.dokument-hochladen')->text());
        self::assertStringContainsString('PDF, JPG oder PNG', $crawler->filter('form.dokument-hochladen')->text());
        self::assertSelectorTextContains('#unterlagen-platz', '0 B von 50,0 MB belegt');
        self::assertSelectorTextContains('#unterlagen-leer', 'Noch keine Unterlagen');
    }

    public function testHochladenUndInDerListeSehen(): void
    {
        $this->anmelden('anna@example.org');

        $this->hochladen(self::PDF, 'Zeugnis.pdf', 'zeugnis', 'Zeugnis Muster GmbH', true);

        self::assertResponseRedirects('/unterlagen', 303);
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.erfolg', 'Zeugnis Muster GmbH');
        $zeile = $crawler->filter('#unterlagen-liste .dokument');
        self::assertCount(1, $zeile);
        self::assertStringContainsString('Zeugnis Muster GmbH', $zeile->text());
        self::assertStringContainsString('Zeugnis', $zeile->filter('.dokument-art')->text());
        self::assertStringContainsString('Zeugnis.pdf', $zeile->text());
        self::assertStringContainsString('Standard für die Mappe', $zeile->text());
        self::assertSelectorTextContains('#unterlagen-platz', \sprintf('%d B von 50,0 MB belegt', \strlen(self::PDF)));
    }

    public function testBildAlsPngWirdAngenommen(): void
    {
        $this->anmelden('anna@example.org');

        $this->hochladen("\x89PNG\r\n\x1A\n\x00\x00\x00\x0DIHDR", 'scan.png', 'sonstiges', '', false);

        self::assertResponseRedirects('/unterlagen', 303);
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('scan', $crawler->filter('#unterlagen-liste .dokument')->text());
        self::assertStringNotContainsString('Standard für die Mappe', $crawler->filter('#unterlagen-liste .dokument')->text());
    }

    public function testAndererTypWirdMitHinweisAbgelehntAuchMitEndungPdf(): void
    {
        $this->anmelden('anna@example.org');

        $this->hochladen("PK\x03\x04Ein Word-Dokument", 'Zeugnis.pdf', 'zeugnis', '', false);

        self::assertResponseRedirects('/unterlagen', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.fehler', 'PDF, JPG oder PNG');
        self::assertSame(0, $this->anzahlDokumente());
    }

    public function testZuGrossFuerDasKontoNenntDenBelegtenPlatz(): void
    {
        $anna = $this->anmelden('anna@example.org');
        self::getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO dokument (jobsuchender_id, art, name, dateiname, mime_typ, groesse, inhalt, standard, hochgeladen_am) VALUES (:id, 'sonstiges', 'x', 'x', 'application/pdf', :groesse, '\\x00', false, '2026-12-01 10:00:00')",
            ['id' => $anna->getId(), 'groesse' => Dokumentenablage::MAX_KONTO - 10],
        );

        $this->hochladen(self::PDF, 'cv.pdf', 'lebenslauf', '', false);

        self::assertResponseRedirects('/unterlagen', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.fehler', 'höchstens 50,0 MB');
        self::assertSelectorTextContains('.hinweis.fehler', 'noch frei: 10 B');
        self::assertSame(1, $this->anzahlDokumente());
    }

    public function testUeber10MbNenntGrenzeUndBelegtenPlatz(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->belegen($anna, 3 * 1024 * 1024);

        $this->hochladen(self::PDF.str_repeat('x', Dokumentenablage::MAX_DATEI), 'gross.pdf', 'sonstiges', '', false);

        self::assertResponseRedirects('/unterlagen', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.fehler', 'höchstens 10,0 MB je Datei');
        self::assertSelectorTextContains('.hinweis.fehler', '3,0 MB von 50,0 MB belegt, noch frei: 47,0 MB');
        self::assertSame(1, $this->anzahlDokumente());
    }

    public function testUeberDerGrenzeVonPhpNenntDieRichtigeGrenzeUndDenBelegtenPlatz(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->belegen($anna, 3 * 1024 * 1024);
        $werte = $this->client->request('GET', '/unterlagen')->filter('form.dokument-hochladen')->form(['dokument[art]' => 'zeugnis'])->getPhpValues();
        // So kommt eine Datei über upload_max_filesize (php.ini) an: ohne Inhalt, mit UPLOAD_ERR_INI_SIZE.
        $datei = new UploadedFile($this->tempDatei('', 'gross.pdf'), 'gross.pdf', null, \UPLOAD_ERR_INI_SIZE, true);

        $this->client->request('POST', '/unterlagen', $werte, ['dokument' => ['datei' => $datei]]);

        self::assertResponseRedirects('/unterlagen', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.fehler', 'höchstens 10,0 MB je Datei');
        self::assertSelectorTextContains('.hinweis.fehler', '3,0 MB von 50,0 MB belegt');
        self::assertSelectorTextNotContains('.hinweis.fehler', 'MiB');
        self::assertSame(1, $this->anzahlDokumente());
    }

    public function testUeberPostMaxSizeNenntDieRichtigeGrenzeUndDenBelegtenPlatz(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->belegen($anna, 3 * 1024 * 1024);
        $this->client->request('GET', '/unterlagen');

        // Über post_max_size verwirft PHP den ganzen Body; übrig bleibt nur die angekündigte Länge.
        $this->client->request('POST', '/unterlagen', server: ['CONTENT_LENGTH' => (string) (1024 * 1024 * 1024)]);

        self::assertResponseRedirects('/unterlagen', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.fehler', 'höchstens 10,0 MB je Datei');
        self::assertSelectorTextContains('.hinweis.fehler', '3,0 MB von 50,0 MB belegt');
        self::assertSame(1, $this->anzahlDokumente());
    }

    public function testDieSeitePrueftDieGroesseSchonVorDemAbschicken(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->belegen($anna, 3 * 1024 * 1024);

        $crawler = $this->client->request('GET', '/unterlagen');

        // Dateien über dem Body-Limit von nginx (21 MB) kämen gar nicht bei PHP an: Die Seite lehnt alles über 10 MB
        // schon im Browser ab (Stimulus-Controller dateigroesse), mit derselben Meldung.
        $formular = $crawler->filter('form.dokument-hochladen');
        self::assertSame('dateigroesse', $formular->attr('data-controller'));
        self::assertSame((string) Dokumentenablage::MAX_DATEI, $formular->attr('data-dateigroesse-max-value'));
        self::assertSame(Dokumentenablage::meldungZuGross(3 * 1024 * 1024), $formular->attr('data-dateigroesse-meldung-value'));
        self::assertSame('feld', $crawler->filter('input[type=file][name="dokument[datei]"]')->attr('data-dateigroesse-target'));
        self::assertCount(1, $crawler->filter('form.dokument-hochladen [data-dateigroesse-target="hinweis"]'));
    }

    public function testOhneDateiGibtEsEinenHinweis(): void
    {
        $this->anmelden('anna@example.org');
        $crawler = $this->client->request('GET', '/unterlagen');

        $this->client->submit($crawler->filter('form.dokument-hochladen')->form(['dokument[art]' => 'zeugnis']));

        self::assertResponseRedirects('/unterlagen', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.fehler', 'Wähle eine Datei aus.');
    }

    public function testDerBesitzerLaedtDieDateiHerunter(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $id = $this->ablage()->hochladen($anna, self::PDF, 'Lebenslauf Anna.pdf', DokumentArt::Lebenslauf, '', false);

        $this->client->request('GET', '/unterlagen/'.$id);

        self::assertResponseIsSuccessful();
        $antwort = $this->client->getResponse();
        self::assertSame(self::PDF, $antwort->getContent());
        self::assertSame('application/pdf', $antwort->headers->get('Content-Type'));
        self::assertSame('nosniff', $antwort->headers->get('X-Content-Type-Options'));
        $disposition = (string) $antwort->headers->get('Content-Disposition');
        self::assertStringStartsWith('attachment;', $disposition);
        self::assertStringContainsString('Lebenslauf Anna.pdf', rawurldecode($disposition));
    }

    public function testFremdeIdsErgeben404(): void
    {
        $bert = $this->jobsuchendenAnlegen('bert@example.org');
        $id = $this->ablage()->hochladen($bert, self::PDF, 'bert.pdf', DokumentArt::Zeugnis, '', false);
        $this->anmelden('anna@example.org');

        $this->client->request('GET', '/unterlagen/'.$id);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/unterlagen/'.$id.'/loeschen');
        self::assertResponseStatusCodeSame(404);
        $this->client->request('POST', '/unterlagen/'.$id.'/loeschen', ['_token' => 'egal']);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/unterlagen/999999');
        self::assertResponseStatusCodeSame(404);

        self::assertSame(1, $this->anzahlDokumente());
    }

    public function testLoeschenMitRueckfrage(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->ablage()->hochladen($anna, self::PDF, 'cv.pdf', DokumentArt::Lebenslauf, 'Mein Lebenslauf', true);
        $crawler = $this->client->request('GET', '/unterlagen');

        $crawler = $this->client->click($crawler->filter('#unterlagen-liste .dokument a.loeschen')->link());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'Mein Lebenslauf');
        self::assertSame(1, $this->anzahlDokumente(), 'die Rückfrage allein löscht nichts');

        $this->client->submit($crawler->filter('form.dokument-loeschen')->form());

        self::assertResponseRedirects('/unterlagen', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.erfolg', 'gelöscht');
        self::assertSame(0, $this->anzahlDokumente());
    }

    public function testLoeschenMitUngueltigemTokenErgibt403(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $id = $this->ablage()->hochladen($anna, self::PDF, 'cv.pdf', DokumentArt::Lebenslauf, '', false);

        $this->client->request('POST', '/unterlagen/'.$id.'/loeschen', ['_token' => 'falsch']);

        self::assertResponseStatusCodeSame(403);
        self::assertSame(1, $this->anzahlDokumente());
    }

    public function testOhneServerSchluesselHinweisStattFormularUndKeinHochladen(): void
    {
        self::getContainer()->set(ApiKeyVerschluesselung::class, new ApiKeyVerschluesselung(''));
        $this->anmelden('anna@example.org');

        $crawler = $this->client->request('GET', '/unterlagen');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#unterlagen-sperre', 'LLM_KEY_SCHLUESSEL fehlt');
        self::assertCount(0, $crawler->filter('form.dokument-hochladen'));

        $this->client->request('POST', '/unterlagen', ['dokument' => ['art' => 'zeugnis']], ['dokument' => ['datei' => $this->upload(self::PDF, 'cv.pdf')]]);

        self::assertResponseRedirects('/unterlagen', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.fehler', 'nicht hochladen');
        self::assertSame(0, $this->anzahlDokumente());
    }

    public function testNichtEntschluesselbarHinweisStattFehlerUndNurLoeschen(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $id = $this->ablage()->hochladen($anna, self::PDF, 'cv.pdf', DokumentArt::Lebenslauf, 'Lebenslauf', false);
        self::getContainer()->get(Connection::class)->executeStatement("UPDATE dokument SET name = 'kaputt', dateiname = 'kaputt'");

        $crawler = $this->client->request('GET', '/unterlagen');

        self::assertResponseIsSuccessful();
        $zeile = $crawler->filter('#unterlagen-liste .dokument');
        self::assertStringContainsString('lässt sich nicht entschlüsseln', $zeile->text());
        self::assertCount(0, $zeile->filter('a.herunterladen'));
        self::assertCount(1, $zeile->filter('a.loeschen'));

        $this->client->request('GET', '/unterlagen/'.$id);
        self::assertResponseRedirects('/unterlagen', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.fehler', 'lässt sich nicht entschlüsseln');
    }

    public function testEinWartendesKontoLegtUnterlagenAbWieAndereDaten(): void
    {
        $this->anmelden('anna@example.org', zugelassen: false);

        $this->hochladen(self::PDF, 'cv.pdf', 'lebenslauf', '', false);

        self::assertResponseRedirects('/unterlagen', 303);
        self::assertSame(1, $this->anzahlDokumente());
    }

    private function anmelden(string $email, bool $zugelassen = true): Jobsuchender
    {
        $jobsuchender = $this->jobsuchendenAnlegen($email, zugelassen: $zugelassen);
        $this->client->disableReboot();
        $this->client->loginUser($jobsuchender);

        return $jobsuchender;
    }

    private function hochladen(string $inhalt, string $dateiname, string $art, string $titel, bool $standard): void
    {
        $crawler = $this->client->request('GET', '/unterlagen');
        $formular = $crawler->filter('form.dokument-hochladen')->form();
        $feld = $formular['dokument[datei]'];
        self::assertInstanceOf(FileFormField::class, $feld);
        $feld->upload($this->tempDatei($inhalt, $dateiname));
        $werte = ['dokument[art]' => $art, 'dokument[titel]' => $titel];
        if ($standard) {
            $werte['dokument[standard]'] = '1';
        }
        $this->client->submit($formular, $werte);
    }

    private function upload(string $inhalt, string $dateiname): UploadedFile
    {
        return new UploadedFile($this->tempDatei($inhalt, $dateiname), $dateiname, null, null, true);
    }

    private function tempDatei(string $inhalt, string $dateiname): string
    {
        $verzeichnis = sys_get_temp_dir().'/dokument-test-'.bin2hex(random_bytes(4));
        mkdir($verzeichnis);
        $pfad = $verzeichnis.'/'.$dateiname;
        file_put_contents($pfad, $inhalt);
        $this->tempDateien[] = $pfad;

        return $pfad;
    }

    private function ablage(): Dokumentenablage
    {
        return self::getContainer()->get(Dokumentenablage::class);
    }

    /**
     * Legt ein Dokument der angegebenen Größe an, ohne so viel zu verschlüsseln: Für den belegten Platz zählt nur die
     * Größe.
     */
    private function belegen(Jobsuchender $jobsuchender, int $groesse): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO dokument (jobsuchender_id, art, name, dateiname, mime_typ, groesse, inhalt, standard, hochgeladen_am) VALUES (:id, 'sonstiges', 'x', 'x', 'application/pdf', :groesse, '\\x00', false, '2026-12-01 10:00:00')",
            ['id' => $jobsuchender->getId(), 'groesse' => $groesse],
        );
    }

    private function anzahlDokumente(): int
    {
        $anzahl = self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM dokument');
        \assert(is_numeric($anzahl));

        return (int) $anzahl;
    }
}
