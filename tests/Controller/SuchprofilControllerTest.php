<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Jobsuchender;
use App\Entity\RemoteModus;
use App\Entity\Suchprofil;
use App\Repository\SuchprofilRepository;
use App\Service\Geocoding\Geocoder;
use App\Service\Geocoding\Geocodierung;
use App\Tests\GeocoderAttrappe;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class SuchprofilControllerTest extends WebTestCase
{
    use TestzustandZuruecksetzen;
    use JobsuchendeAnlegen;

    private KernelBrowser $client;
    private GeocoderAttrappe $geocoder;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->geocoder = new GeocoderAttrappe(Geocodierung::gefunden(47.7529, 11.3766));
    }

    public function testOhneAnmeldungGehtEsZurAnmeldung(): void
    {
        $this->client->request('GET', '/suchprofile');

        self::assertResponseRedirects('/anmelden');
    }

    public function testLeereListeVerweistAufsAnlegen(): void
    {
        $this->anmelden('nutzer@example.org');

        $this->client->request('GET', '/suchprofile');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Suchprofile');
        self::assertSelectorExists('#keine-suchprofile');
        self::assertSelectorExists('a[href="/suchprofile/neu"]');
        self::assertSelectorExists('nav a[href="/suchprofile"]');
    }

    public function testAnlegenMitAllenFeldernZeigtDasSuchprofilInDerListe(): void
    {
        $this->anmelden('nutzer@example.org');

        $this->absenden('/suchprofile/neu', [
            'name' => 'Symfony im Oberland',
            'keywords' => "Symfony\n  PHP   Entwickler \n\nsymfony",
            'ausschlussKeywords' => "Senior\nLead",
            'remoteModus' => 'remote_oder_hybrid',
            'ort' => 'Penzberg',
            'umkreisKm' => '30',
            'mindestgehalt' => '52000',
            'vermittlerAusschliessen' => true,
            'ausgeschlosseneFirmen' => "Muster GmbH\nBeispiel AG",
            'ausgeschlosseneBranchen' => 'Zeitarbeit',
        ]);

        self::assertResponseRedirects('/suchprofile', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.erfolg', '„Symfony im Oberland“ ist angelegt');
        $karte = '#suchprofil-1';
        self::assertSelectorTextContains($karte.' h2', 'Symfony im Oberland');
        self::assertSelectorTextContains($karte.' .etikett', 'aktiv');
        self::assertSelectorTextContains($karte, 'Symfony, PHP Entwickler');
        self::assertSelectorTextContains($karte, 'Senior, Lead');
        self::assertSelectorTextContains($karte, 'Penzberg, Umkreis 30 km');
        self::assertSelectorTextContains($karte, 'remote oder hybrid');
        self::assertSelectorTextContains($karte, '52.000 €');
        self::assertSelectorTextContains($karte, 'ausgeschlossen');
        self::assertSelectorTextContains($karte, 'Muster GmbH, Beispiel AG');
        self::assertSelectorTextContains($karte, 'Zeitarbeit');
        self::assertSelectorTextContains($karte.' .ort-status', 'Gefunden: Penzberg');
        self::assertSelectorTextContains($karte.' .ort-status', '47.7529');
        self::assertSame(['Penzberg'], $this->geocoder->anfragen);

        $profil = $this->einziges();
        self::assertSame(['Symfony', 'PHP Entwickler'], $profil->getKeywords());
        self::assertSame(['Muster GmbH', 'Beispiel AG'], $profil->getAusgeschlosseneFirmen());
        self::assertSame(RemoteModus::RemoteOderHybrid, $profil->getRemoteModus());
    }

    public function testNeuesFormularIstAktivUndOhneVermittlerausschluss(): void
    {
        $this->anmelden('nutzer@example.org');

        $crawler = $this->client->request('GET', '/suchprofile/neu');

        self::assertResponseIsSuccessful();
        self::assertSame('checked', $crawler->filter('input[name="suchprofil[aktiv]"]')->attr('checked'));
        self::assertNull($crawler->filter('input[name="suchprofil[vermittlerAusschliessen]"]')->attr('checked'));
        self::assertSame('egal', $crawler->filter('input[name="suchprofil[remoteModus]"][checked]')->attr('value'));
        self::assertCount(4, $crawler->filter('input[name="suchprofil[remoteModus]"]'));
    }

    public function testNurRemoteOhneOrt(): void
    {
        $this->anmelden('nutzer@example.org');

        $this->absenden('/suchprofile/neu', [
            'name' => 'Remote', 'keywords' => 'Symfony', 'remoteModus' => 'nur_remote',
        ]);
        $this->client->followRedirect();

        self::assertSame([], $this->geocoder->anfragen);
        self::assertSelectorTextContains('#suchprofil-1', 'nur remote');
        self::assertSelectorNotExists('#suchprofil-1 .ort-status');
        self::assertNull($this->einziges()->getOrtLabel());
    }

    public function testNichtGefundenerOrtWirdGespeichertUndAngezeigt(): void
    {
        $this->anmelden('nutzer@example.org');
        $this->geocoder->ergebnis = Geocodierung::keinTreffer();

        $this->absenden('/suchprofile/neu', self::gueltig(['ort' => 'Xyzzy']));
        $this->client->followRedirect();

        self::assertSelectorTextContains('#suchprofil-1 .ort-status.warnung', 'Ort nicht gefunden: „Xyzzy“');
        self::assertSelectorNotExists('.hinweis.fehler');
    }

    public function testTechnischerFehlerBittetUmErneutesSpeichern(): void
    {
        $this->anmelden('nutzer@example.org');
        $this->geocoder->ergebnis = Geocodierung::fehler();

        $this->absenden('/suchprofile/neu', self::gueltig());
        $this->client->followRedirect();

        self::assertSelectorTextContains('.hinweis.fehler', 'später noch einmal');
        self::assertSame(1, $this->anzahl());
    }

    /**
     * @return iterable<string, array{array<string, string>, string, string}>
     */
    public static function ungueltigeEingaben(): iterable
    {
        yield 'Name fehlt' => [['name' => ''], 'name', 'Gib dem Suchprofil einen Namen.'];
        yield 'kein Keyword' => [['keywords' => " \n "], 'keywords', 'Gib mindestens ein Keyword an.'];
        yield 'Ort fehlt' => [['ort' => '', 'umkreisKm' => ''], 'ort', 'Gib einen Ort an oder wähle „nur remote“.'];
        yield 'Umkreis 0' => [['umkreisKm' => '0'], 'umkreisKm', 'Gib zum Ort einen Umkreis größer als 0 km an.'];
        yield 'Umkreis keine Zahl' => [['umkreisKm' => 'weit'], 'umkreisKm', 'Gib den Umkreis als ganze Zahl an.'];
        yield 'Mindestgehalt negativ' => [['mindestgehalt' => '-100'], 'mindestgehalt', 'Das Mindestgehalt darf nicht negativ sein.'];
    }

    /**
     * @param array<string, string> $aenderung
     */
    #[DataProvider('ungueltigeEingaben')]
    public function testUngueltigeEingabeWirdNichtGespeichert(array $aenderung, string $feld, string $meldung): void
    {
        $this->anmelden('nutzer@example.org');

        $this->absenden('/suchprofile/neu', self::gueltig($aenderung));

        self::assertResponseStatusCodeSame(422);
        $zeile = $this->client->getCrawler()->filter('#suchprofil_'.$feld)->ancestors()->first();
        self::assertSame([$meldung], $zeile->filter('ul li')->each(static fn ($li): string => $li->text()));
        self::assertSame(0, $this->anzahl());
    }

    public function testBearbeitenZeigtGespeicherteWerteUndSpeichertAenderungen(): void
    {
        $jobsuchender = $this->anmelden('nutzer@example.org');
        $this->absenden('/suchprofile/neu', self::gueltig(['ausschlussKeywords' => "Senior\nLead"]));
        $id = $this->einziges()->getId();

        $crawler = $this->client->request('GET', '/suchprofile/'.$id.'/bearbeiten');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Suchprofil bearbeiten');
        self::assertSame("Senior\nLead", $crawler->filter('textarea[name="suchprofil[ausschlussKeywords]"]')->text(normalizeWhitespace: false));
        self::assertSame('Penzberg', $crawler->filter('input[name="suchprofil[ort]"]')->attr('value'));
        self::assertSelectorTextContains('.ort-status', 'Gefunden: Penzberg');

        $this->client->submitForm('Speichern', [
            'suchprofil[name]' => 'Umbenannt',
            'suchprofil[keywords]' => "Shopware\nTYPO3",
            'suchprofil[umkreisKm]' => '50',
        ]);

        self::assertResponseRedirects('/suchprofile', 303);
        $profil = $this->einziges();
        self::assertSame('Umbenannt', $profil->getName());
        self::assertSame(['Shopware', 'TYPO3'], $profil->getKeywords());
        self::assertSame(['Senior', 'Lead'], $profil->getAusschlussKeywords());
        self::assertSame(50, $profil->getUmkreisKm());
        self::assertSame($jobsuchender->getId(), $profil->getJobsuchender()->getId());
    }

    public function testDeaktivierenUndAktivieren(): void
    {
        $this->anmelden('nutzer@example.org');
        $this->absenden('/suchprofile/neu', self::gueltig());
        $this->client->followRedirect();

        $this->client->submitForm('Deaktivieren');
        self::assertResponseRedirects('/suchprofile', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.erfolg', 'ist jetzt inaktiv');
        self::assertSelectorTextContains('#suchprofil-1 .etikett', 'inaktiv');
        self::assertFalse($this->einziges()->istAktiv());

        $this->client->submitForm('Aktivieren');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.erfolg', 'ist jetzt aktiv');
        self::assertTrue($this->einziges()->istAktiv());
    }

    public function testLoeschen(): void
    {
        $this->anmelden('nutzer@example.org');
        $this->absenden('/suchprofile/neu', self::gueltig());
        $crawler = $this->client->followRedirect();

        self::assertStringContainsString('endgültig löschen', (string) $crawler->filter('form[action$="/loeschen"]')->attr('data-turbo-confirm'));
        $this->client->submitForm('Löschen');

        self::assertResponseRedirects('/suchprofile', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.erfolg', 'ist gelöscht');
        self::assertSelectorExists('#keine-suchprofile');
        self::assertSame(0, $this->anzahl());
    }

    public function testUmschaltenUndLoeschenBrauchenGueltigesCsrfToken(): void
    {
        $this->anmelden('nutzer@example.org');
        $this->absenden('/suchprofile/neu', self::gueltig());
        $id = $this->einziges()->getId();

        $this->client->request('POST', '/suchprofile/'.$id.'/umschalten', ['_token' => 'falsch']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/suchprofile/'.$id.'/loeschen', ['_token' => 'falsch']);
        self::assertResponseStatusCodeSame(403);

        self::assertTrue($this->einziges()->istAktiv());
    }

    public function testJederSiehtUndBearbeitetNurSeineEigenenSuchprofile(): void
    {
        $this->anmelden('anna@example.org');
        $this->absenden('/suchprofile/neu', self::gueltig(['name' => 'Annas Suche']));
        $annasId = $this->einziges()->getId();
        $this->client->request('GET', '/suchprofile');
        $umschaltenToken = (string) $this->client->getCrawler()->filter('form[action$="/umschalten"] input[name="_token"]')->attr('value');
        $loeschenToken = (string) $this->client->getCrawler()->filter('form[action$="/loeschen"] input[name="_token"]')->attr('value');

        $this->anmelden('bernd@example.org');
        $this->absenden('/suchprofile/neu', self::gueltig(['name' => 'Bernds Suche']));
        $this->client->followRedirect();

        self::assertSelectorTextContains('main', 'Bernds Suche');
        self::assertSelectorTextNotContains('main', 'Annas Suche');

        $this->client->request('GET', '/suchprofile/'.$annasId.'/bearbeiten');
        self::assertResponseStatusCodeSame(404);
        $this->client->request('POST', '/suchprofile/'.$annasId.'/bearbeiten', ['suchprofil' => self::gueltig(['name' => 'Übernommen'])]);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('POST', '/suchprofile/'.$annasId.'/umschalten', ['_token' => $umschaltenToken]);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('POST', '/suchprofile/'.$annasId.'/loeschen', ['_token' => $loeschenToken]);
        self::assertResponseStatusCodeSame(404);

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        $anna = $em->find(Suchprofil::class, $annasId);
        self::assertInstanceOf(Suchprofil::class, $anna);
        self::assertSame('Annas Suche', $anna->getName());
        self::assertTrue($anna->istAktiv());
        self::assertSame(2, $this->anzahl());
    }

    /**
     * @param array<string, string> $aenderung
     *
     * @return array<string, string>
     */
    private static function gueltig(array $aenderung = []): array
    {
        return array_merge([
            'name' => 'Symfony im Oberland',
            'keywords' => 'Symfony',
            'remoteModus' => 'egal',
            'ort' => 'Penzberg',
            'umkreisKm' => '30',
            'mindestgehalt' => '',
        ], $aenderung);
    }

    /**
     * Füllt das Formular auf der Seite aus und schickt es mit gültigem CSRF-Token ab.
     *
     * @param array<string, string|bool> $felder
     */
    private function absenden(string $url, array $felder): void
    {
        $crawler = $this->client->request('GET', $url);
        $formular = $crawler->selectButton('Speichern')->form();
        foreach ($felder as $feld => $wert) {
            $eingabe = $formular['suchprofil['.$feld.']'];
            if (\is_bool($wert)) {
                \assert($eingabe instanceof \Symfony\Component\DomCrawler\Field\ChoiceFormField);
                $wert ? $eingabe->tick() : $eingabe->untick();
            } else {
                \assert($eingabe instanceof \Symfony\Component\DomCrawler\Field\FormField);
                $eingabe->setValue($wert);
            }
        }
        $this->client->submit($formular);
    }

    /**
     * Meldet einen neuen Jobsuchenden an und ersetzt den Geocoder durch die Attrappe.
     */
    private function anmelden(string $email): Jobsuchender
    {
        $jobsuchender = $this->jobsuchendenAnlegen($email);
        $this->client->disableReboot();
        $this->client->loginUser($jobsuchender);
        if (!self::getContainer()->initialized(Geocoder::class)) {
            self::getContainer()->set(Geocoder::class, $this->geocoder);
        }

        return $jobsuchender;
    }

    private function einziges(): Suchprofil
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $profile = self::getContainer()->get(SuchprofilRepository::class)->findAll();
        self::assertCount(1, $profile);

        return $profile[0];
    }

    private function anzahl(): int
    {
        return self::getContainer()->get(SuchprofilRepository::class)->count([]);
    }
}
