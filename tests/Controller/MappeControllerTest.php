<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\DokumentArt;
use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Service\Dokument\DokumentAbgelehnt;
use App\Service\Dokument\Dokumentenablage;
use App\Service\Llm\ApiKeyVerschluesselung;
use App\Service\Mappe\Qpdf;
use App\Service\Sichtung\Sichtungsergebnis;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\FileFormField;
use Symfony\Component\Process\Process;

/**
 * Bewerbungsmappe in der Detailansicht (#217, Konzept § 4.11): Anschreiben als PDF hochladen, ersetzen und löschen;
 * Dokumente für die Mappe anhaken; Download als PDF (mit qpdf, Bilder als A4-Seite) und als ZIP; jeder Download wird
 * festgehalten. Fixtures: kleine Dateien in tests/Fixtures/mappe/ (PDF 1.4 und 1.7, JPG, PNG, beschädigtes PDF).
 */
final class MappeControllerTest extends WebTestCase
{
    use TestzustandZuruecksetzen;
    use JobsuchendeAnlegen;
    use ClockSensitiveTrait;

    private const string JETZT = '2026-12-15 14:30:00';

    private const string FIXTURES = __DIR__.'/../Fixtures/mappe/';

    private KernelBrowser $client;

    /** @var list<string> */
    private array $tempDateien = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        self::mockTime(new \DateTimeImmutable(self::JETZT));
    }

    protected function tearDown(): void
    {
        foreach ($this->tempDateien as $pfad) {
            @unlink($pfad);
            @rmdir(\dirname($pfad));
        }
        parent::tearDown();
    }

    // --- Anschreiben als PDF -------------------------------------------------------------------------------------

    public function testOhneAnschreibenStehtDasFormularZumHochladen(): void
    {
        $treffer = $this->trefferAnlegen($this->anmelden('anna@example.org'));

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#mappe h2', 'Bewerbungsmappe');
        self::assertSelectorTextContains('#mappe-anschreiben-leer', 'Noch kein Anschreiben');
        $formular = $crawler->filter('#mappe form.mappe-anschreiben-hochladen');
        self::assertSame('/treffer/'.$treffer->getId().'/mappe/anschreiben', $formular->attr('action'));
        self::assertSame('application/pdf,.pdf', $formular->filter('input[type=file]')->attr('accept'));
        self::assertSame('dateigroesse', $formular->attr('data-controller'));
    }

    public function testAnschreibenHochladenHaengtAmTrefferUndZaehltZumPlatz(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $treffer = $this->trefferAnlegen($anna);

        $this->anschreibenHochladen($treffer, $this->fixture('anschreiben-1.4.pdf'), 'Anschreiben Beispiel GmbH.pdf');

        self::assertResponseRedirects('/treffer/'.$treffer->getId().'#mappe', 303);
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('#mappe .hinweis.erfolg', 'Das Anschreiben ist hochgeladen.');
        self::assertSame('Anschreiben Beispiel GmbH', trim($crawler->filter('#mappe-anschreiben .dokument-name')->text()));
        self::assertStringContainsString('Anschreiben ersetzen', $crawler->filter('#mappe-anschreiben details summary')->text());

        $zeilen = $this->db()->fetchAllAssociative('SELECT art, sichtung_id, jobsuchender_id, standard, groesse FROM dokument');
        self::assertCount(1, $zeilen);
        self::assertSame('anschreiben', $zeilen[0]['art']);
        self::assertSame($treffer->getId(), $zeilen[0]['sichtung_id']);
        self::assertSame($anna->getId(), $zeilen[0]['jobsuchender_id']);
        self::assertFalse($zeilen[0]['standard']);
        self::assertSame(\strlen($this->fixture('anschreiben-1.4.pdf')), $this->ablage()->belegt($anna));

        // Auf der Seite „Unterlagen“ steht es nicht, es zählt aber zum belegten Platz
        $crawler = $this->client->request('GET', '/unterlagen');
        self::assertSelectorTextContains('#unterlagen-leer', 'Noch keine Unterlagen');
        self::assertStringContainsString(\sprintf('%d B von 50,0 MB belegt', \strlen($this->fixture('anschreiben-1.4.pdf'))), $crawler->filter('#unterlagen-platz')->text());
    }

    public function testAnschreibenMussEinPdfSein(): void
    {
        $treffer = $this->trefferAnlegen($this->anmelden('anna@example.org'));

        $this->anschreibenHochladen($treffer, $this->fixture('zeugnis.png'), 'Anschreiben.pdf');

        self::assertResponseRedirects('/treffer/'.$treffer->getId().'#mappe', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('#mappe .hinweis.fehler', 'Das Anschreiben muss ein PDF sein');
        self::assertSame(0, $this->anzahl('dokument'));
    }

    public function testAnschreibenUeberDemPlatzDesKontosWirdAbgelehnt(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $treffer = $this->trefferAnlegen($anna);
        $this->db()->executeStatement(
            "INSERT INTO dokument (jobsuchender_id, art, name, dateiname, mime_typ, groesse, inhalt, standard, hochgeladen_am) VALUES (:id, 'sonstiges', 'x', 'x', 'application/pdf', :groesse, '\\x00', false, '2026-12-01 10:00:00')",
            ['id' => $anna->getId(), 'groesse' => Dokumentenablage::MAX_KONTO - 10],
        );

        $this->anschreibenHochladen($treffer, $this->fixture('anschreiben-1.4.pdf'), 'Anschreiben.pdf');

        $this->client->followRedirect();
        self::assertSelectorTextContains('#mappe .hinweis.fehler', 'höchstens 50,0 MB');
        self::assertSame(1, $this->anzahl('dokument'));
    }

    public function testAnschreibenUeber10MbWirdImFormularAbgelehntUndDasBisherigeBleibt(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $treffer = $this->trefferAnlegen($anna);
        $this->anschreibenHochladen($treffer, $this->fixture('anschreiben-1.4.pdf'), 'Anschreiben alt.pdf');
        $belegt = \strlen($this->fixture('anschreiben-1.4.pdf'));

        $this->anschreibenHochladen($treffer, str_pad("%PDF-1.4\n", Dokumentenablage::MAX_DATEI + 1, 'x'), 'Anschreiben neu.pdf');

        self::assertResponseRedirects('/treffer/'.$treffer->getId().'#mappe', 303);
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('#mappe .hinweis.fehler', 'höchstens 10,0 MB je Datei');
        self::assertSelectorTextContains('#mappe .hinweis.fehler', \sprintf('%d B von 50,0 MB belegt', $belegt));
        self::assertSame('Anschreiben alt', trim($crawler->filter('#mappe-anschreiben .dokument-name')->text()));
        self::assertSame(1, $this->anzahl('dokument'));
        self::assertSame($belegt, $this->ablage()->belegt($anna));
    }

    public function testAnschreibenUeber10MbLehntAuchDieAblageSelbstAbUndSpeichertNichts(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $treffer = $this->trefferAnlegen($anna);
        $this->ablage()->anschreibenHochladen($treffer, $this->fixture('anschreiben-1.4.pdf'), 'Anschreiben alt.pdf');
        $belegt = \strlen($this->fixture('anschreiben-1.4.pdf'));

        try {
            // Am Formular vorbei: Die Ablage prüft die Grenze je Datei selbst (gleiche Regeln wie #211)
            $this->ablage()->anschreibenHochladen($treffer, str_pad("%PDF-1.4\n", Dokumentenablage::MAX_DATEI + 1, 'x'), 'Anschreiben neu.pdf');
            self::fail('Ein Anschreiben über 10 MB darf nicht angenommen werden.');
        } catch (DokumentAbgelehnt $e) {
            self::assertStringContainsString('Die Datei ist zu groß', $e->getMessage());
            self::assertStringContainsString('höchstens 10,0 MB je Datei', $e->getMessage());
        }

        self::assertSame(1, $this->anzahl('dokument'));
        self::assertSame($belegt, $this->ablage()->belegt($anna));
        self::assertSame('Anschreiben alt', $this->ablage()->anschreiben($treffer)?->name);

        // Genau 10 MB gehen noch und ersetzen das bisherige
        $this->ablage()->anschreibenHochladen($treffer, str_pad("%PDF-1.4\n", Dokumentenablage::MAX_DATEI, 'x'), 'Anschreiben neu.pdf');
        self::assertSame(1, $this->anzahl('dokument'));
        self::assertSame(Dokumentenablage::MAX_DATEI, $this->ablage()->belegt($anna));
    }

    public function testErsetzenLaesstNurDasNeueAnschreibenUndGibtDenPlatzDesAltenFrei(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $treffer = $this->trefferAnlegen($anna);
        $this->anschreibenHochladen($treffer, $this->fixture('anschreiben-1.4.pdf'), 'Erste Fassung.pdf');
        // Das Konto ist bis auf den Platz des alten Anschreibens voll: Ersetzen geht trotzdem
        $this->db()->executeStatement(
            "INSERT INTO dokument (jobsuchender_id, art, name, dateiname, mime_typ, groesse, inhalt, standard, hochgeladen_am) VALUES (:id, 'sonstiges', 'x', 'x', 'application/pdf', :groesse, '\\x00', false, '2026-12-01 10:00:00')",
            ['id' => $anna->getId(), 'groesse' => Dokumentenablage::MAX_KONTO - \strlen($this->fixture('anschreiben-1.4.pdf'))],
        );

        $this->anschreibenHochladen($treffer, $this->fixture('anschreiben-1.4.pdf'), 'Zweite Fassung.pdf');

        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('#mappe .hinweis.erfolg', 'Das Anschreiben ist ersetzt.');
        self::assertSame('Zweite Fassung', trim($crawler->filter('#mappe-anschreiben .dokument-name')->text()));
        self::assertSame(1, $this->anzahl("dokument WHERE art = 'anschreiben'"));
    }

    public function testAnschreibenLoeschen(): void
    {
        $treffer = $this->trefferAnlegen($this->anmelden('anna@example.org'));
        $this->anschreibenHochladen($treffer, $this->fixture('anschreiben-1.4.pdf'), 'Anschreiben.pdf');
        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        $formular = $crawler->filter('form.mappe-anschreiben-loeschen');
        self::assertSame('Das Anschreiben löschen?', $formular->attr('data-turbo-confirm'));

        $this->client->submit($formular->form());

        self::assertResponseRedirects('/treffer/'.$treffer->getId().'#mappe', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('#mappe .hinweis.erfolg', 'Das Anschreiben ist gelöscht.');
        self::assertSelectorExists('#mappe-anschreiben-leer');
        self::assertSame(0, $this->anzahl('dokument'));
    }

    public function testLoeschenMitUngueltigemTokenErgibt403(): void
    {
        $treffer = $this->trefferAnlegen($this->anmelden('anna@example.org'));
        $this->anschreibenHochladen($treffer, $this->fixture('anschreiben-1.4.pdf'), 'Anschreiben.pdf');

        $this->client->request('POST', '/treffer/'.$treffer->getId().'/mappe/anschreiben/loeschen', ['_token' => 'falsch']);

        self::assertResponseStatusCodeSame(403);
        self::assertSame(1, $this->anzahl('dokument'));
    }

    public function testFremderTrefferErgibt404(): void
    {
        $bernd = $this->jobsuchendenAnlegen('bernd@example.org');
        $fremd = $this->trefferAnlegen($bernd);
        $this->anmelden('anna@example.org');

        $this->client->request('POST', '/treffer/'.$fremd->getId().'/mappe/anschreiben', []);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('POST', '/treffer/'.$fremd->getId().'/mappe/anschreiben/loeschen', ['_token' => 'x']);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('POST', '/treffer/'.$fremd->getId().'/mappe', ['_token' => 'x', 'format' => 'pdf']);
        self::assertResponseStatusCodeSame(404);
    }

    public function testOhneServerSchluesselHinweisStattFormular(): void
    {
        self::getContainer()->set(ApiKeyVerschluesselung::class, new ApiKeyVerschluesselung(''));
        $treffer = $this->trefferAnlegen($this->anmelden('anna@example.org'));

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());

        self::assertSelectorTextContains('#mappe-anschreiben-sperre', 'LLM_KEY_SCHLUESSEL fehlt');
        self::assertCount(0, $crawler->filter('form.mappe-anschreiben-hochladen'));
    }

    // --- Auswahl ------------------------------------------------------------------------------------------------

    public function testAuswahlInMappenReihenfolgeMitVorauswahl(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $treffer = $this->trefferAnlegen($anna);
        $anderer = $this->trefferAnlegen($anna, 'Backend-Entwickler');
        $this->dokument($anna, 'zeugnis.jpg', DokumentArt::Zeugnis, 'Zeugnis Zebra AG', true);
        $this->dokument($anna, 'zeugnis.png', DokumentArt::Sonstiges, 'Führerschein', false);
        $this->dokument($anna, 'lebenslauf-1.7.pdf', DokumentArt::Lebenslauf, 'Lebenslauf', true);
        $this->dokument($anna, 'zeugnis.jpg', DokumentArt::Zeugnis, 'Arbeitszeugnis Alpha GmbH', false);
        $this->ablage()->anschreibenHochladen($anderer, $this->fixture('anschreiben-1.4.pdf'), 'Anschreiben Backend.pdf');
        $this->ablage()->anschreibenHochladen($treffer, $this->fixture('anschreiben-1.4.pdf'), 'Anschreiben PHP.pdf');

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());

        $zeilen = $crawler->filter('#mappe .mappe-dokument')->each(static fn (Crawler $zeile): array => [
            trim($zeile->filter('.mappe-dokument-name')->text()),
            null !== $zeile->filter('input[type=checkbox]')->attr('checked'),
        ]);
        self::assertSame([
            ['Anschreiben PHP', true],
            ['Lebenslauf', true],
            ['Arbeitszeugnis Alpha GmbH', false],
            ['Zeugnis Zebra AG', true],
            ['Führerschein', false],
        ], $zeilen);
        self::assertSelectorTextContains('#mappe-noch-nie', 'Noch keine Mappe erstellt.');
    }

    // --- Download -----------------------------------------------------------------------------------------------

    public function testAlsPdfHerunterladenFuegtAllesZusammenBilderAlsA4Seite(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $treffer = $this->trefferAnlegen($anna);
        $this->ablage()->anschreibenHochladen($treffer, $this->fixture('anschreiben-1.4.pdf'), 'Anschreiben.pdf');
        $this->dokument($anna, 'lebenslauf-1.7.pdf', DokumentArt::Lebenslauf, 'Lebenslauf', true);
        $this->dokument($anna, 'zeugnis.jpg', DokumentArt::Zeugnis, 'Zeugnis A', true);
        $this->dokument($anna, 'zeugnis.png', DokumentArt::Zeugnis, 'Zeugnis B', true);
        $this->dokument($anna, 'transparent.png', DokumentArt::Sonstiges, 'Nicht gewählt', false);

        $this->mappeHerunterladen($treffer, 'pdf');

        self::assertResponseIsSuccessful();
        $antwort = $this->client->getResponse();
        self::assertSame('application/pdf', $antwort->headers->get('Content-Type'));
        self::assertStringContainsString('attachment', (string) $antwort->headers->get('Content-Disposition'));
        self::assertStringContainsString('Bewerbungsmappe Beispiel GmbH.pdf', rawurldecode((string) $antwort->headers->get('Content-Disposition')));
        $seiten = $this->seiten((string) $antwort->getContent());
        self::assertCount(4, $seiten);
        self::assertStringContainsString('Anschreiben PDF 1.4', $seiten[0]);
        self::assertStringContainsString('Lebenslauf PDF 1.7', $seiten[1]);
        // Bilder: je eine Seite in A4, das JPG (quer) im Querformat, das PNG (hoch) im Hochformat. FPDF legt die
        // MediaBox in den Seitenbaum, qpdf schreibt sie beim Zusammenfügen als eigenes Objekt an die Seite.
        self::assertMatchesRegularExpression('~\[\s*0\s+0\s+841\.89\s+595\.28\s*\]~', $seiten[2]);
        self::assertStringContainsString('/DCTDecode', $seiten[2]);
        self::assertMatchesRegularExpression('~\[\s*0\s+0\s+595\.28\s+841\.89\s*\]~', $seiten[3]);
    }

    public function testAlsZipHerunterladenMitSprechendenNamenUndUnveraendertenDateien(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $treffer = $this->trefferAnlegen($anna);
        $this->ablage()->anschreibenHochladen($treffer, $this->fixture('anschreiben-1.4.pdf'), 'Anschreiben.pdf');
        $this->dokument($anna, 'lebenslauf-1.7.pdf', DokumentArt::Lebenslauf, 'Lebenslauf: Anna/Muster', true);
        $this->dokument($anna, 'zeugnis.jpg', DokumentArt::Zeugnis, 'Zeugnis A', true);
        $this->dokument($anna, 'zeugnis.png', DokumentArt::Zeugnis, 'Zeugnis B', true);

        $this->mappeHerunterladen($treffer, 'zip');

        self::assertResponseIsSuccessful();
        $antwort = $this->client->getResponse();
        self::assertSame('application/zip', $antwort->headers->get('Content-Type'));
        self::assertStringContainsString('Bewerbungsmappe Beispiel GmbH.zip', rawurldecode((string) $antwort->headers->get('Content-Disposition')));
        $dateien = $this->zipInhalt((string) $antwort->getContent());
        self::assertSame([
            '01 Anschreiben.pdf',
            '02 Lebenslauf Anna Muster.pdf',
            '03 Zeugnis A.jpg',
            '04 Zeugnis B.png',
        ], array_keys($dateien));
        self::assertSame($this->fixture('anschreiben-1.4.pdf'), $dateien['01 Anschreiben.pdf']);
        self::assertSame($this->fixture('lebenslauf-1.7.pdf'), $dateien['02 Lebenslauf Anna Muster.pdf']);
        self::assertSame($this->fixture('zeugnis.jpg'), $dateien['03 Zeugnis A.jpg']);
        self::assertSame($this->fixture('zeugnis.png'), $dateien['04 Zeugnis B.png']);
    }

    public function testJederDownloadWirdFestgehaltenUndBleibtNachDemLoeschenLesbar(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $treffer = $this->trefferAnlegen($anna);
        $anschreiben = $this->ablage()->anschreibenHochladen($treffer, $this->fixture('anschreiben-1.4.pdf'), 'Anschreiben.pdf');
        $zeugnis = $this->dokument($anna, 'zeugnis.jpg', DokumentArt::Zeugnis, 'Zeugnis Muster GmbH', true);

        $this->mappeHerunterladen($treffer, 'zip');
        self::assertResponseIsSuccessful();

        $zeilen = $this->db()->fetchAllAssociative('SELECT sichtung_id, format, dokumente, heruntergeladen_am FROM mappe');
        self::assertCount(1, $zeilen);
        self::assertSame($treffer->getId(), $zeilen[0]['sichtung_id']);
        self::assertSame('zip', $zeilen[0]['format']);
        self::assertSame(self::JETZT, $zeilen[0]['heruntergeladen_am']);
        self::assertIsString($zeilen[0]['dokumente']);
        // Namen nur verschlüsselt, Prüfsumme des Inhalts (SHA-256)
        self::assertStringNotContainsString('Zeugnis Muster', $zeilen[0]['dokumente']);
        $dokumente = json_decode($zeilen[0]['dokumente'], true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($dokumente);
        self::assertCount(2, $dokumente);
        $eintrag = $dokumente[1];
        self::assertIsArray($eintrag);
        self::assertSame(['dokument_id', 'art', 'name', 'pruefsumme'], array_keys($eintrag));
        self::assertSame($zeugnis, $eintrag['dokument_id']);
        self::assertSame('zeugnis', $eintrag['art']);
        self::assertSame(hash('sha256', $this->fixture('zeugnis.jpg')), $eintrag['pruefsumme']);
        self::assertIsString($eintrag['name']);
        self::assertSame('Zeugnis Muster GmbH', self::getContainer()->get(ApiKeyVerschluesselung::class)->entschluesseln($eintrag['name']));

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertStringContainsString('Mappe zuletzt erstellt am 15.12.2026, 14:30 Uhr als ZIP mit:', $crawler->filter('#mappe-zuletzt')->text());
        $eintraege = $crawler->filter('#mappe-zuletzt li')->each(static fn (Crawler $li): string => trim((string) preg_replace('/\s+/', ' ', $li->text())));
        self::assertSame([
            'Anschreiben (Anschreiben) '.substr(hash('sha256', $this->fixture('anschreiben-1.4.pdf')), 0, 12),
            'Zeugnis Muster GmbH (Zeugnis) '.substr(hash('sha256', $this->fixture('zeugnis.jpg')), 0, 12),
        ], $eintraege);

        // Ein später gelöschtes Dokument bleibt im Eintrag lesbar; seine dokument_id wird null (Konzept § 5)
        $this->ablage()->loeschen($anna, $zeugnis);
        $dokumente = $this->mappenDokumente();
        self::assertCount(1, $dokumente);
        self::assertSame([$anschreiben, null], array_column($dokumente[0], 'dokument_id'));
        self::assertSame(['anschreiben', 'zeugnis'], array_column($dokumente[0], 'art'));
        self::assertSame(hash('sha256', $this->fixture('zeugnis.jpg')), $dokumente[0][1]['pruefsumme']);
        self::mockTime(new \DateTimeImmutable('2026-12-16 09:00:00'));
        $this->mappeHerunterladen($treffer, 'pdf');
        self::assertResponseIsSuccessful();

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertStringContainsString('Mappe zuletzt erstellt am 16.12.2026, 09:00 Uhr als PDF mit:', $crawler->filter('#mappe-zuletzt')->text());
        self::assertCount(1, $crawler->filter('#mappe-zuletzt li'));
        self::assertStringContainsString('Frühere Mappen (1)', $crawler->filter('.mappe-frueher summary')->text());
        $frueher = $crawler->filter('.mappe-frueher li')->eq(1)->text();
        self::assertStringContainsString('Zeugnis Muster GmbH', $frueher);
        self::assertStringContainsString('inzwischen gelöscht', $frueher);
    }

    public function testLoeschenUndErsetzenDesAnschreibensSetzenDokumentIdInAllenMappenAufNull(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $treffer = $this->trefferAnlegen($anna);
        $zeugnis = $this->dokument($anna, 'zeugnis.jpg', DokumentArt::Zeugnis, 'Zeugnis', true);
        $this->anschreibenHochladen($treffer, $this->fixture('anschreiben-1.4.pdf'), 'Erste Fassung.pdf');
        $this->mappeHerunterladen($treffer, 'zip');
        $this->mappeHerunterladen($treffer, 'zip');
        self::assertCount(2, $this->mappenDokumente());

        // Ein neues Anschreiben ersetzt das alte: in beiden Mappen wird dessen dokument_id null
        $this->anschreibenHochladen($treffer, $this->fixture('anschreiben-1.4.pdf'), 'Zweite Fassung.pdf');
        foreach ($this->mappenDokumente() as $dokumente) {
            self::assertSame([null, $zeugnis], array_column($dokumente, 'dokument_id'));
        }

        $this->mappeHerunterladen($treffer, 'zip');
        $neu = $this->db()->fetchOne("SELECT id FROM dokument WHERE art = 'anschreiben'");
        self::assertIsInt($neu);

        // Löschen über die Detailansicht
        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        $this->client->submit($crawler->filter('form.mappe-anschreiben-loeschen')->form());
        self::assertResponseRedirects('/treffer/'.$treffer->getId().'#mappe', 303);
        $mappen = $this->mappenDokumente();
        self::assertCount(3, $mappen);
        foreach ($mappen as $dokumente) {
            self::assertSame([null, $zeugnis], array_column($dokumente, 'dokument_id'));
        }

        // Die Anzeige leitet „inzwischen gelöscht“ aus dokument_id null ab
        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertStringContainsString('inzwischen gelöscht', $crawler->filter('#mappe-zuletzt li')->eq(0)->text());
        self::assertStringNotContainsString('inzwischen gelöscht', $crawler->filter('#mappe-zuletzt li')->eq(1)->text());
    }

    public function testBeschaedigtesPdfErgibtEinenHinweisStattEines500ersUndZipGehtTrotzdem(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $treffer = $this->trefferAnlegen($anna);
        $this->dokument($anna, 'lebenslauf-1.7.pdf', DokumentArt::Lebenslauf, 'Lebenslauf', true);
        $this->dokument($anna, 'kaputt.pdf', DokumentArt::Zeugnis, 'Kaputtes Zeugnis', true);
        $this->dokument($anna, 'passwort.pdf', DokumentArt::Sonstiges, 'Geschütztes PDF', true);
        $this->dokument($anna, 'kaputt.png', DokumentArt::Sonstiges, 'Kaputtes Bild', true);

        $this->mappeHerunterladen($treffer, 'pdf');

        self::assertResponseRedirects('/treffer/'.$treffer->getId().'#mappe', 303);
        $this->client->followRedirect();
        $hinweis = $this->client->getCrawler()->filter('#mappe .hinweis.fehler')->text();
        self::assertStringContainsString('„Kaputtes Zeugnis“ ist beschädigt oder mit einem Passwort geschützt.', $hinweis);
        self::assertStringContainsString('„Kaputtes Bild“: Das PNG ist beschädigt.', $hinweis);
        self::assertStringContainsString('als ZIP lässt sich die Mappe trotzdem herunterladen', $hinweis);
        self::assertStringNotContainsString('Lebenslauf', $hinweis);
        self::assertSame(0, $this->anzahl('mappe'));

        // Nur das passwortgeschützte PDF dabei
        $this->mappeHerunterladen($treffer, 'pdf', ['Lebenslauf', 'Geschütztes PDF']);
        $this->client->followRedirect();
        self::assertStringContainsString('„Geschütztes PDF“ ist beschädigt oder mit einem Passwort geschützt.', $this->client->getCrawler()->filter('#mappe .hinweis.fehler')->text());

        $this->mappeHerunterladen($treffer, 'zip');
        self::assertResponseIsSuccessful();
        self::assertCount(4, $this->zipInhalt((string) $this->client->getResponse()->getContent()));
        self::assertSame(1, $this->anzahl('mappe'));
    }

    public function testJedesZulaessigeBildWirdEineSeiteAuchMitZeilensprungUndTransparenterPalette(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $treffer = $this->trefferAnlegen($anna);
        $this->dokument($anna, 'interlaced.png', DokumentArt::Zeugnis, 'A Zeilensprung', true);
        $this->dokument($anna, 'png/adam7-palette4.png', DokumentArt::Zeugnis, 'B Palette', true);
        $this->dokument($anna, 'png/adam7-rgba16.png', DokumentArt::Zeugnis, 'C Alpha', true);

        $this->mappeHerunterladen($treffer, 'pdf');

        self::assertResponseIsSuccessful();
        self::assertSame('application/pdf', $this->client->getResponse()->headers->get('Content-Type'));
        self::assertCount(3, $this->seiten((string) $this->client->getResponse()->getContent()));
        self::assertSame(1, $this->anzahl('mappe'));
    }

    /**
     * @return iterable<string, array{string, float, string}>
     */
    public static function qpdfStoerungen(): iterable
    {
        yield 'qpdf fehlt' => ['', 45.0, 'qpdf ist nicht installiert'];
        yield 'Zeitüberschreitung' => ['sleep 5', 0.5, 'hat zu lange gebraucht'];
        yield 'nur das Zusammenfügen scheitert' => ['if [ "$#" -gt 5 ]; then exit 2; fi; exit 0', 45.0, 'qpdf ist gescheitert'];
    }

    #[DataProvider('qpdfStoerungen')]
    public function testStoerungVonQpdfErgibtEinenHinweisStattEines500ers(string $skript, float $timeout, string $grund): void
    {
        $anna = $this->anmelden('anna@example.org');
        $treffer = $this->trefferAnlegen($anna);
        $this->dokument($anna, 'lebenslauf-1.7.pdf', DokumentArt::Lebenslauf, 'Lebenslauf', true);
        $this->dokument($anna, 'zeugnis.jpg', DokumentArt::Zeugnis, 'Zeugnis', true);
        $this->client->disableReboot();
        self::getContainer()->set(Qpdf::class, new Qpdf('' === $skript ? '/nicht/vorhanden/qpdf' : $this->ersatzprogramm($skript), $timeout));

        $this->mappeHerunterladen($treffer, 'pdf');

        self::assertResponseRedirects('/treffer/'.$treffer->getId().'#mappe', 303);
        $this->client->followRedirect();
        $hinweis = $this->client->getCrawler()->filter('#mappe .hinweis.fehler')->text();
        self::assertStringContainsString('Die Mappe lässt sich gerade nicht als PDF zusammenfügen', $hinweis);
        self::assertStringContainsString($grund, $hinweis);
        self::assertStringContainsString('als ZIP lässt sich die Mappe trotzdem herunterladen', $hinweis);
        self::assertStringNotContainsString('beschädigt', $hinweis);
        self::assertSame(0, $this->anzahl('mappe'));

        $this->mappeHerunterladen($treffer, 'zip');
        self::assertResponseIsSuccessful();
        self::assertSame(1, $this->anzahl('mappe'));
    }

    public function testOhneAuswahlGibtEsEinenHinweis(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $treffer = $this->trefferAnlegen($anna);
        $this->dokument($anna, 'lebenslauf-1.7.pdf', DokumentArt::Lebenslauf, 'Lebenslauf', false);

        $this->mappeHerunterladen($treffer, 'pdf', []);

        self::assertResponseRedirects('/treffer/'.$treffer->getId().'#mappe', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('#mappe .hinweis.fehler', 'Wähle mindestens ein Dokument');
        self::assertSame(0, $this->anzahl('mappe'));
    }

    public function testDokumentEinesAnderenTreffersOderKontosErgibt404(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $treffer = $this->trefferAnlegen($anna);
        $anderer = $this->trefferAnlegen($anna, 'Backend-Entwickler');
        $fremdesAnschreiben = $this->ablage()->anschreibenHochladen($anderer, $this->fixture('anschreiben-1.4.pdf'), 'Anschreiben.pdf');
        $this->dokument($anna, 'zeugnis.jpg', DokumentArt::Zeugnis, 'Zeugnis', true);
        $bernd = $this->jobsuchendenAnlegen('bernd@example.org');
        $berndsDokument = $this->dokument($bernd, 'lebenslauf-1.7.pdf', DokumentArt::Lebenslauf, 'Lebenslauf Bernd', true);
        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        $token = $crawler->filter('form.mappe-formular input[name=_token]')->attr('value');

        foreach ([$fremdesAnschreiben, $berndsDokument] as $id) {
            $this->client->request('POST', '/treffer/'.$treffer->getId().'/mappe', ['_token' => $token, 'format' => 'pdf', 'dokumente' => [(string) $id]]);
            self::assertResponseStatusCodeSame(404);
        }
        self::assertSame(0, $this->anzahl('mappe'));
    }

    public function testDownloadMitUngueltigemTokenErgibt403(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $treffer = $this->trefferAnlegen($anna);
        $id = $this->dokument($anna, 'lebenslauf-1.7.pdf', DokumentArt::Lebenslauf, 'Lebenslauf', true);

        $this->client->request('POST', '/treffer/'.$treffer->getId().'/mappe', ['_token' => 'falsch', 'format' => 'pdf', 'dokumente' => [(string) $id]]);

        self::assertResponseStatusCodeSame(403);
    }

    public function testMitDerSichtungVerschwindenIhrAnschreibenUndIhreMappen(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $treffer = $this->trefferAnlegen($anna);
        $this->ablage()->anschreibenHochladen($treffer, $this->fixture('anschreiben-1.4.pdf'), 'Anschreiben.pdf');
        $this->dokument($anna, 'lebenslauf-1.7.pdf', DokumentArt::Lebenslauf, 'Lebenslauf', true);
        $this->mappeHerunterladen($treffer, 'zip');
        self::assertSame(1, $this->anzahl('mappe'));

        $this->db()->executeStatement('DELETE FROM sichtung WHERE id = :id', ['id' => $treffer->getId()]);

        self::assertSame(0, $this->anzahl('mappe'));
        // Nur das allgemeine Dokument bleibt
        self::assertSame(1, $this->anzahl('dokument'));
    }

    // --- Hilfen -------------------------------------------------------------------------------------------------

    private function anmelden(string $email): Jobsuchender
    {
        $jobsuchender = $this->jobsuchendenAnlegen($email);
        $this->client->disableReboot();
        $this->client->loginUser($jobsuchender);

        return $jobsuchender;
    }

    private function trefferAnlegen(Jobsuchender $jobsuchender, string $titel = 'PHP-Entwickler'): Sichtung
    {
        $stelle = new Stelle('Beispiel GmbH', $titel, new \DateTimeImmutable(self::JETZT));
        $sichtung = new Sichtung($jobsuchender, $stelle, new \DateTimeImmutable(self::JETZT));
        $sichtung->ergebnisUebernehmen(new Sichtungsergebnis([1], []), new \DateTimeImmutable(self::JETZT));
        $this->em()->persist($stelle);
        $this->em()->persist($sichtung);
        $this->em()->flush();

        return $sichtung;
    }

    private function dokument(Jobsuchender $jobsuchender, string $fixture, DokumentArt $art, string $titel, bool $standard): int
    {
        return $this->ablage()->hochladen($jobsuchender, $this->fixture($fixture), basename($fixture), $art, $titel, $standard);
    }

    private function anschreibenHochladen(Sichtung $sichtung, string $inhalt, string $dateiname): void
    {
        $crawler = $this->client->request('GET', '/treffer/'.$sichtung->getId());
        $formular = $crawler->filter('form.mappe-anschreiben-hochladen')->form();
        $feld = $formular['anschreiben_pdf[datei]'];
        self::assertInstanceOf(FileFormField::class, $feld);
        $feld->upload($this->tempDatei($inhalt, $dateiname));
        $this->client->submit($formular);
    }

    /**
     * Schickt das Formular der Mappe ab; ohne Namen mit der Vorauswahl, sonst genau die Dokumente mit diesen Namen.
     *
     * @param list<string>|null $namen
     */
    private function mappeHerunterladen(Sichtung $sichtung, string $format, ?array $namen = null): void
    {
        $crawler = $this->client->request('GET', '/treffer/'.$sichtung->getId());
        $formular = $crawler->filter('form.mappe-formular');
        self::assertSame('false', $formular->attr('data-turbo'));
        $ids = [];
        $formular->filter('.mappe-dokument')->each(static function (Crawler $zeile) use ($namen, &$ids): void {
            $box = $zeile->filter('input[type=checkbox]');
            $gewaehlt = null === $namen ? null !== $box->attr('checked') : \in_array(trim($zeile->filter('.mappe-dokument-name')->text()), $namen, true);
            if ($gewaehlt) {
                $ids[] = (string) $box->attr('value');
            }
        });

        $this->client->request('POST', (string) $formular->attr('action'), [
            '_token' => $formular->filter('input[name=_token]')->attr('value'),
            'format' => $format,
            'dokumente' => $ids,
        ]);
    }

    public function testWaehrendDesErstellensWartetDasLoeschenEinesGewaehltenDokuments(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $treffer = $this->trefferAnlegen($anna);
        $this->dokument($anna, 'lebenslauf-1.7.pdf', DokumentArt::Lebenslauf, 'Lebenslauf', true);
        $zeugnis = $this->dokument($anna, 'zeugnis.jpg', DokumentArt::Zeugnis, 'Zeugnis', true);

        // Während qpdf läuft (Dokumente geladen, Mappe noch nicht festgehalten), versucht eine zweite Verbindung, das
        // Zeugnis zu löschen; sie wartet höchstens 1 s auf die Sperre und schreibt auf, wie es ausging.
        $parameter = $this->db()->getParams();
        $text = static fn (mixed $wert): string => \is_scalar($wert) ? (string) $wert : '';
        $ergebnis = $this->tempDatei('', 'ergebnis.txt');
        $loeschen = $this->tempDatei(\sprintf(<<<'PHP'
            <?php
            $pdo = new PDO(%s, %s, %s, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $pdo->exec("SET lock_timeout = '1s'");
            try {
                $anzahl = $pdo->exec('DELETE FROM dokument WHERE id = %d');
                file_put_contents(%s, 'gelöscht '.$anzahl);
            } catch (PDOException $e) {
                file_put_contents(%s, 'gesperrt '.$e->getCode());
            }
            PHP,
            var_export(\sprintf('pgsql:host=%s;port=%s;dbname=%s', $text($parameter['host'] ?? 'localhost'), $text($parameter['port'] ?? 5432), $text($parameter['dbname'] ?? '')), true),
            var_export($parameter['user'] ?? '', true),
            var_export($parameter['password'] ?? '', true),
            $zeugnis,
            var_export($ergebnis, true),
            var_export($ergebnis, true),
        ), 'loeschen.php');
        $this->client->disableReboot();
        self::getContainer()->set(Qpdf::class, new Qpdf($this->ersatzprogramm(\sprintf('php %s; exec qpdf "$@"', escapeshellarg($loeschen)))));

        $this->mappeHerunterladen($treffer, 'pdf');

        self::assertResponseIsSuccessful();
        self::assertSame('gesperrt 55P03', file_get_contents($ergebnis), 'Das Löschen muss warten, bis die Mappe festgehalten ist.');
        self::assertSame([[$zeugnis]], array_map(static fn (array $dokumente): array => array_values(array_filter(array_column($dokumente, 'dokument_id'), static fn (mixed $id): bool => $id === $zeugnis)), $this->mappenDokumente()));

        // Danach geht das Löschen, und die festgehaltene Mappe verweist nicht mehr auf das Zeugnis (Konzept § 5)
        self::assertTrue($this->ablage()->loeschen($anna, $zeugnis));
        self::assertSame([null], array_slice(array_column($this->mappenDokumente()[0], 'dokument_id'), 1));
    }

    /**
     * Ein Shell-Skript statt qpdf; tearDown räumt es weg.
     */
    private function ersatzprogramm(string $befehl): string
    {
        $verzeichnis = sys_get_temp_dir().'/qpdf-ersatz-'.bin2hex(random_bytes(6));
        mkdir($verzeichnis);
        $pfad = $verzeichnis.'/qpdf';
        file_put_contents($pfad, "#!/bin/sh\n".$befehl."\n");
        chmod($pfad, 0o700);
        $this->tempDateien[] = $pfad;

        return $pfad;
    }

    /**
     * Der unkomprimierte Inhalt jeder Seite der PDF (qpdf --qdf).
     *
     * @return list<string>
     */
    private function seiten(string $pdf): array
    {
        $pfad = $this->tempDatei($pdf, 'mappe.pdf');
        $seiten = [];
        for ($seite = 1; $seite <= 20; ++$seite) {
            $ziel = \dirname($pfad).'/seite.pdf';
            $prozess = new Process(['qpdf', '--qdf', '--object-streams=disable', '--empty', '--pages', $pfad, (string) $seite, '--', $ziel]);
            $prozess->run();
            if (!$prozess->isSuccessful()) {
                break;
            }
            $seiten[] = (string) file_get_contents($ziel);
            $this->tempDateien[] = $ziel;
        }

        return $seiten;
    }

    /**
     * @return array<string, string> Name => Inhalt, in der Reihenfolge im ZIP
     */
    private function zipInhalt(string $zipDaten): array
    {
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($this->tempDatei($zipDaten, 'mappe.zip')));
        $dateien = [];
        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $name = (string) $zip->getNameIndex($i);
            $dateien[$name] = (string) $zip->getFromIndex($i);
        }
        $zip->close();

        return $dateien;
    }

    private function tempDatei(string $inhalt, string $dateiname): string
    {
        $verzeichnis = sys_get_temp_dir().'/mappe-test-'.bin2hex(random_bytes(4));
        mkdir($verzeichnis);
        $pfad = $verzeichnis.'/'.$dateiname;
        file_put_contents($pfad, $inhalt);
        $this->tempDateien[] = $pfad;

        return $pfad;
    }

    private function fixture(string $datei): string
    {
        $inhalt = file_get_contents(self::FIXTURES.$datei);
        self::assertIsString($inhalt);

        return $inhalt;
    }

    private function ablage(): Dokumentenablage
    {
        return self::getContainer()->get(Dokumentenablage::class);
    }

    private function anzahl(string $tabelle): int
    {
        $anzahl = $this->db()->fetchOne('SELECT COUNT(*) FROM '.$tabelle);
        \assert(is_numeric($anzahl));

        return (int) $anzahl;
    }

    /**
     * Die Dokumente jeder festgehaltenen Mappe, in der Reihenfolge des Festhaltens.
     *
     * @return list<list<array<string, mixed>>>
     */
    private function mappenDokumente(): array
    {
        $mappen = [];
        foreach ($this->db()->fetchFirstColumn('SELECT dokumente FROM mappe ORDER BY id') as $json) {
            self::assertIsString($json);
            /** @var list<array<string, mixed>> $dokumente */
            $dokumente = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
            $mappen[] = $dokumente;
        }

        return $mappen;
    }

    private function db(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
