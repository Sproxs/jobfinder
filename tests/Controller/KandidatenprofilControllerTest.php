<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Jobsuchender;
use App\Message\NeuesSichten;
use App\Repository\KandidatenprofilRepository;
use App\Service\Geocoding\Geocoder;
use App\Service\Geocoding\Geocodierung;
use App\Service\Llm\ApiKeyVerschluesselung;
use App\Tests\AsyncNachrichten;
use App\Tests\GeocoderAttrappe;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\KandidatenprofilRoh;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class KandidatenprofilControllerTest extends WebTestCase
{
    use AsyncNachrichten;
    use TestzustandZuruecksetzen;
    use JobsuchendeAnlegen;
    use KandidatenprofilRoh;

    private KernelBrowser $client;
    private GeocoderAttrappe $geocoder;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->geocoder = new GeocoderAttrappe();
    }

    public function testOhneAnmeldungGehtEsZurAnmeldung(): void
    {
        $this->client->request('GET', '/kandidatenprofil');

        self::assertResponseRedirects('/anmelden');
    }

    public function testSeiteZeigtLeeresFormular(): void
    {
        $this->anmelden('nutzer@example.org');

        $crawler = $this->client->request('GET', '/kandidatenprofil');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Kandidatenprofil');
        self::assertCount(1, $crawler->filter('textarea[name="kandidatenprofil[lebenslauf]"]'));
        self::assertCount(1, $crawler->filter('textarea[name="kandidatenprofil[prioritaeten]"]'));
        self::assertCount(1, $crawler->filter('input[name="kandidatenprofil[wohnort]"]'));
        self::assertSelectorNotExists('#wohnort-status');
    }

    /**
     * Hinweis zu besonderen Kategorien personenbezogener Daten am Feld „Lebenslauf“ (#208, Entscheidung des PO vom
     * 14.12.2026).
     */
    public function testLebenslaufHatHinweisZuBesonderenKategorien(): void
    {
        $this->anmelden('nutzer@example.org');

        $this->client->request('GET', '/kandidatenprofil');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#kandidatenprofil_lebenslauf_help');
        $hilfe = $this->client->getCrawler()->filter('#kandidatenprofil_lebenslauf_help')->text();
        foreach (['Prioritäten', 'Gesundheit', 'Behinderung', 'Religion', 'politischer Meinung', 'Gewerkschaftszugehörigkeit', 'sexueller Orientierung', 'an Anthropic'] as $angabe) {
            self::assertStringContainsString($angabe, $hilfe);
        }
    }

    public function testSpeichernMitGefundenemWohnortZeigtDenOrt(): void
    {
        $this->anmelden('nutzer@example.org');
        $this->geocoder->ergebnis = Geocodierung::gefunden(47.7529, 11.3766);

        $this->speichern('Fachinformatiker, Symfony', 'Hybrid', 'Penzberg');

        self::assertResponseRedirects('/kandidatenprofil', 303);
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.erfolg', 'gespeichert');
        self::assertSelectorTextContains('#wohnort-status', 'Gefunden: Penzberg');
        self::assertSelectorTextContains('#wohnort-status', '47.7529');
        self::assertSame(['Penzberg'], $this->geocoder->anfragen);
        self::assertSame('Fachinformatiker, Symfony', $crawler->filter('textarea[name="kandidatenprofil[lebenslauf]"]')->text());
        self::assertSame('Hybrid', $crawler->filter('textarea[name="kandidatenprofil[prioritaeten]"]')->text());
        self::assertSame('Penzberg', $crawler->filter('input[name="kandidatenprofil[wohnort]"]')->attr('value'));
    }

    public function testNichtGefundenerWohnortWirdAngezeigt(): void
    {
        $this->anmelden('nutzer@example.org');
        $this->geocoder->ergebnis = Geocodierung::keinTreffer();

        $this->speichern('', '', 'Xyzzy');
        $this->client->followRedirect();

        self::assertSelectorTextContains('#wohnort-status', 'Ort nicht gefunden');
        self::assertSelectorNotExists('.hinweis.fehler');
    }

    public function testTechnischerFehlerBittetUmErneutesSpeichern(): void
    {
        $this->anmelden('nutzer@example.org');
        $this->geocoder->ergebnis = Geocodierung::fehler();

        $this->speichern('', '', 'Penzberg');
        $this->client->followRedirect();

        self::assertSelectorTextContains('#wohnort-status', 'Ort nicht gefunden');
        self::assertSelectorTextContains('.hinweis.fehler', 'später noch einmal');
    }

    public function testJederSiehtUndBearbeitetNurSeinEigenesProfil(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->geocoder->ergebnis = Geocodierung::gefunden(47.7529, 11.3766);
        $this->speichern('Lebenslauf von Anna', 'Prioritäten von Anna', 'Penzberg');

        $this->anmelden('bernd@example.org');
        $crawler = $this->client->request('GET', '/kandidatenprofil');
        self::assertSame('', $crawler->filter('textarea[name="kandidatenprofil[lebenslauf]"]')->text());
        self::assertSelectorTextNotContains('main', 'Anna');
        self::assertSelectorNotExists('#wohnort-status');

        $this->geocoder->ergebnis = Geocodierung::keinTreffer();
        $this->speichern('Lebenslauf von Bernd', '', 'Xyzzy');

        $profile = self::getContainer()->get(KandidatenprofilRepository::class);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        $anna = $em->find(Jobsuchender::class, $anna->getId());
        self::assertInstanceOf(Jobsuchender::class, $anna);
        self::assertSame('Lebenslauf von Anna', $profile->vonJobsuchendem($anna)?->getLebenslauf());
        self::assertSame('Penzberg', $anna->getWohnortLabel());
        self::assertSame(2, $profile->count([]));
    }

    public function testOhneGueltigesCsrfTokenWirdNichtsGespeichert(): void
    {
        $this->anmelden('nutzer@example.org');

        $this->client->request('POST', '/kandidatenprofil', ['kandidatenprofil' => [
            'lebenslauf' => 'Text', 'prioritaeten' => '', 'wohnort' => '', '_token' => 'falsch',
        ]]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, self::getContainer()->get(KandidatenprofilRepository::class)->count([]));
    }

    public function testGeaenderterWohnortStoesstNeuesSichtenAnUndSagtEsInDerMeldung(): void
    {
        $jobsuchender = $this->anmelden('nutzer@example.org');
        $this->geocoder->ergebnis = Geocodierung::gefunden(47.7529, 11.3766);

        $this->speichern('Lebenslauf', 'Prioritäten', 'Penzberg');

        self::assertSame([$jobsuchender->getId()], $this->neuesSichten());
        self::assertResponseRedirects('/kandidatenprofil', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.erfolg', 'Das Kandidatenprofil ist gespeichert.');
        self::assertSelectorTextContains('.hinweis.erfolg', 'Weil sich der Wohnort geändert hat, werden deine Stellen neu gesichtet.');

        // Anderer Ort, aber dasselbe Label: neue Koordinaten zählen als Änderung
        $this->geocoder->ergebnis = Geocodierung::gefunden(47.7600, 11.3800);
        $this->speichern('Lebenslauf', 'Prioritäten', 'Penzberg');
        self::assertCount(2, $this->neuesSichten());

        $this->speichern('Lebenslauf', 'Prioritäten', '');
        self::assertCount(3, $this->neuesSichten());
    }

    public function testSpeichernOhneGeaendertenWohnortStoesstKeinNeuesSichtenAn(): void
    {
        $this->anmelden('nutzer@example.org');
        $this->geocoder->ergebnis = Geocodierung::gefunden(47.7529, 11.3766);
        $this->speichern('Lebenslauf', 'Prioritäten', 'Penzberg');
        self::assertCount(1, $this->neuesSichten());

        // Nur Lebenslauf und Prioritäten geändert, Wohnort mit anderem Leerraum
        $this->speichern('Neuer Lebenslauf', 'Neue Prioritäten', '  Penzberg ');

        self::assertCount(1, $this->neuesSichten());
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.erfolg', 'Das Kandidatenprofil ist gespeichert.');
        self::assertSelectorTextNotContains('.hinweis.erfolg', 'neu gesichtet');
    }

    public function testOhneWohnortVorherUndNachherKeinNeuesSichten(): void
    {
        $this->anmelden('nutzer@example.org');

        $this->speichern('Lebenslauf', 'Prioritäten', '');

        self::assertSame([], $this->neuesSichten());
    }

    /**
     * IDs der Jobsuchenden, für die ein neues Sichten im Transport `async` wartet.
     *
     * @return list<int>
     */
    private function neuesSichten(): array
    {
        return array_map(static fn (NeuesSichten $n): int => $n->jobsuchenderId, $this->asyncNachrichten(NeuesSichten::class));
    }

    public function testGespeichertesStehtVerschluesseltInDerDatenbankUndLesbarImFormular(): void
    {
        $jobsuchender = $this->anmelden('nutzer@example.org');

        $this->speichern('Erika Musterfrau, Symfony seit 2019', 'Hybrid, Produktfirma', '');
        self::assertResponseRedirects('/kandidatenprofil', 303);

        $roh = $this->kandidatenprofilRoh($jobsuchender);
        self::assertStringStartsWith('verschluesselt:v1:', $roh['lebenslauf']);
        self::assertStringStartsWith('verschluesselt:v1:', $roh['prioritaeten']);
        self::assertStringNotContainsString('Musterfrau', $roh['lebenslauf']);
        self::assertStringNotContainsString('Produktfirma', $roh['prioritaeten']);

        $crawler = $this->client->followRedirect();
        self::assertSelectorNotExists('#kandidatenprofil-sperre');
        self::assertSame('Erika Musterfrau, Symfony seit 2019', $crawler->filter('textarea[name="kandidatenprofil[lebenslauf]"]')->text());
        self::assertSame('Hybrid, Produktfirma', $crawler->filter('textarea[name="kandidatenprofil[prioritaeten]"]')->text());
    }

    public function testDasMusteranschreibenIstOptionalUndStehtVerschluesseltInDerDatenbank(): void
    {
        $jobsuchender = $this->anmelden('nutzer@example.org');
        $this->speichern('Erika Musterfrau, Symfony seit 2019', 'Hybrid', '');
        $vorher = $this->kandidatenprofilRoh($jobsuchender);
        self::assertStringStartsWith('verschluesselt:v1:', $this->musteranschreibenRoh($jobsuchender), 'auch ein leeres steht verschlüsselt');

        $crawler = $this->client->request('GET', '/kandidatenprofil');
        self::assertStringContainsString('Stilvorlage', $crawler->filter('#kandidatenprofil_musteranschreiben_help')->text());
        $this->client->submitForm('Speichern', [
            'kandidatenprofil[lebenslauf]' => 'Erika Musterfrau, Symfony seit 2019',
            'kandidatenprofil[prioritaeten]' => 'Hybrid',
            'kandidatenprofil[musteranschreiben]' => 'Sehr geehrte Damen und Herren, mit Freude habe ich gelesen …',
            'kandidatenprofil[wohnort]' => '',
        ]);
        self::assertResponseRedirects('/kandidatenprofil', 303);

        $roh = $this->musteranschreibenRoh($jobsuchender);
        self::assertStringStartsWith('verschluesselt:v1:', $roh);
        self::assertStringNotContainsString('Freude', $roh);
        self::assertSame($vorher['geaendert_am'], $this->kandidatenprofilRoh($jobsuchender)['geaendert_am'], 'das Musteranschreiben lässt Bewertungen nicht veralten');

        $crawler = $this->client->followRedirect();
        self::assertSame('Sehr geehrte Damen und Herren, mit Freude habe ich gelesen …', $crawler->filter('textarea[name="kandidatenprofil[musteranschreiben]"]')->text());
    }

    private function musteranschreibenRoh(Jobsuchender $jobsuchender): string
    {
        $wert = self::getContainer()->get(Connection::class)->fetchOne('SELECT musteranschreiben FROM kandidatenprofil WHERE jobsuchender_id = :id', ['id' => $jobsuchender->getId()]);
        self::assertIsString($wert);

        return $wert;
    }

    public function testNichtEntschluesselbaresProfilZeigtEinenHinweisStattEinesFehlersUndWirdNichtUeberschrieben(): void
    {
        $jobsuchender = $this->anmelden('nutzer@example.org');
        // Wie nach einer Wiederherstellung auf einem Server mit anderem LLM_KEY_SCHLUESSEL
        $this->kandidatenprofilRohSchreiben($jobsuchender, self::mitAnderemSchluesselVerschluesselt('Mein Lebenslauf'), self::mitAnderemSchluesselVerschluesselt('Meine Prioritäten'));
        $vorher = $this->kandidatenprofilRoh($jobsuchender);

        $crawler = $this->client->request('GET', '/kandidatenprofil');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#kandidatenprofil-sperre', 'lassen sich gerade nicht entschlüsseln');
        self::assertSelectorTextContains('#kandidatenprofil-sperre', 'werden nicht überschrieben');
        self::assertStringNotContainsString('verschluesselt:v1:', (string) $this->client->getResponse()->getContent(), 'kein Geheimtext auf der Seite');
        self::assertSame('', $crawler->filter('textarea[name="kandidatenprofil[lebenslauf]"]')->text());
        self::assertNotNull($crawler->filter('textarea[name="kandidatenprofil[lebenslauf]"]')->attr('disabled'));
        self::assertNotNull($crawler->filter('textarea[name="kandidatenprofil[prioritaeten]"]')->attr('disabled'));
        self::assertNull($crawler->filter('input[name="kandidatenprofil[wohnort]"]')->attr('disabled'));
        self::assertCount(0, $crawler->filter('#lebenslauf-pdf'), 'kein PDF-Upload, solange nichts übernommen werden kann');

        // Auch an den gesperrten Feldern vorbei wird nichts überschrieben; der Wohnort wird gespeichert
        $this->geocoder->ergebnis = Geocodierung::gefunden(47.7529, 11.3766);
        $this->client->request('POST', '/kandidatenprofil', ['kandidatenprofil' => [
            'lebenslauf' => 'überschrieben',
            'prioritaeten' => 'überschrieben',
            'wohnort' => 'Penzberg',
            '_token' => (string) $crawler->filter('input[name="kandidatenprofil[_token]"]')->attr('value'),
        ]]);

        self::assertResponseRedirects('/kandidatenprofil', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.erfolg', 'Lebenslauf und Prioritäten sind unverändert');
        self::assertSelectorExists('#kandidatenprofil-sperre');
        self::assertSame($vorher, $this->kandidatenprofilRoh($jobsuchender));
        self::assertSame('Penzberg', $this->neuLaden($jobsuchender)->getWohnortLabel());
    }

    public function testOhneServerSchluesselZeigtDieSeiteEinenHinweisUndSpeichertNichts(): void
    {
        self::getContainer()->set(ApiKeyVerschluesselung::class, new ApiKeyVerschluesselung(''));
        $jobsuchender = $this->anmelden('nutzer@example.org');

        $crawler = $this->client->request('GET', '/kandidatenprofil');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#kandidatenprofil-sperre', 'LLM_KEY_SCHLUESSEL fehlt');
        self::assertNotNull($crawler->filter('textarea[name="kandidatenprofil[lebenslauf]"]')->attr('disabled'));

        $this->client->request('POST', '/kandidatenprofil', ['kandidatenprofil' => [
            'lebenslauf' => 'Lebenslauf',
            'prioritaeten' => 'Prioritäten',
            'wohnort' => '',
            '_token' => (string) $crawler->filter('input[name="kandidatenprofil[_token]"]')->attr('value'),
        ]]);

        self::assertResponseRedirects('/kandidatenprofil', 303);
        self::assertSame(0, self::getContainer()->get(KandidatenprofilRepository::class)->count([]), 'nichts im Klartext gespeichert');
    }

    public function testOhneServerSchluesselBleibtVerschluesseltesUnberuehrt(): void
    {
        self::getContainer()->set(ApiKeyVerschluesselung::class, new ApiKeyVerschluesselung(''));
        $jobsuchender = $this->anmelden('nutzer@example.org');
        $this->kandidatenprofilRohSchreiben($jobsuchender, self::mitServerSchluesselVerschluesselt('Mein Lebenslauf'), self::mitServerSchluesselVerschluesselt(''));
        $vorher = $this->kandidatenprofilRoh($jobsuchender);

        $crawler = $this->client->request('GET', '/kandidatenprofil');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#kandidatenprofil-sperre', 'lassen sich gerade nicht entschlüsseln');
        $this->client->request('POST', '/kandidatenprofil', ['kandidatenprofil' => [
            'lebenslauf' => 'überschrieben',
            'prioritaeten' => 'überschrieben',
            'wohnort' => '',
            '_token' => (string) $crawler->filter('input[name="kandidatenprofil[_token]"]')->attr('value'),
        ]]);
        self::assertResponseRedirects('/kandidatenprofil', 303);
        self::assertSame($vorher, $this->kandidatenprofilRoh($jobsuchender));
    }

    public function testOhneServerSchluesselBleibtAltbestandImKlartextLesbarUndUnberuehrt(): void
    {
        self::getContainer()->set(ApiKeyVerschluesselung::class, new ApiKeyVerschluesselung(''));
        $jobsuchender = $this->anmelden('nutzer@example.org');
        $this->kandidatenprofilRohSchreiben($jobsuchender, 'Lebenslauf von früher', 'Prioritäten von früher');
        $vorher = $this->kandidatenprofilRoh($jobsuchender);

        $crawler = $this->client->request('GET', '/kandidatenprofil');

        self::assertSelectorTextContains('#kandidatenprofil-sperre', 'LLM_KEY_SCHLUESSEL fehlt');
        self::assertSame('Lebenslauf von früher', $crawler->filter('textarea[name="kandidatenprofil[lebenslauf]"]')->text());
        $this->geocoder->ergebnis = Geocodierung::gefunden(47.7529, 11.3766);
        $this->client->request('POST', '/kandidatenprofil', ['kandidatenprofil' => [
            'lebenslauf' => 'überschrieben',
            'prioritaeten' => 'überschrieben',
            'wohnort' => 'Penzberg',
            '_token' => (string) $crawler->filter('input[name="kandidatenprofil[_token]"]')->attr('value'),
        ]]);
        self::assertResponseRedirects('/kandidatenprofil', 303);
        self::assertSame($vorher, $this->kandidatenprofilRoh($jobsuchender));
        self::assertSame('Penzberg', $this->neuLaden($jobsuchender)->getWohnortLabel());
    }

    private function neuLaden(Jobsuchender $jobsuchender): Jobsuchender
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $geladen = $entityManager->find(Jobsuchender::class, $jobsuchender->getId());
        self::assertInstanceOf(Jobsuchender::class, $geladen);

        return $geladen;
    }

    /**
     * Meldet einen neuen Jobsuchenden an und ersetzt den Geocoder durch die Attrappe.
     * Ohne Neustart des Kernels zwischen den Anfragen bleibt die Attrappe aktiv.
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

    private function speichern(string $lebenslauf, string $prioritaeten, string $wohnort): void
    {
        $this->client->request('GET', '/kandidatenprofil');
        $this->client->submitForm('Speichern', [
            'kandidatenprofil[lebenslauf]' => $lebenslauf,
            'kandidatenprofil[prioritaeten]' => $prioritaeten,
            'kandidatenprofil[wohnort]' => $wohnort,
        ]);
    }
}
