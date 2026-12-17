<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Jobsuchender;
use App\Repository\JobsuchenderRepository;
use App\Service\Llm\ApiKeyVerschluesselung;
use App\Service\Llm\LlmAnbieter;
use App\Service\Llm\LlmFehler;
use App\Service\Llm\LlmFehlergrund;
use App\Service\Registrierung;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\LlmAnbieterAttrappe;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class EinstellungenControllerTest extends WebTestCase
{
    use TestzustandZuruecksetzen;
    use JobsuchendeAnlegen;

    private const string KEY = 'sk-ant-api03-eigener-key-9876543210zyxwvutsrqponmlkjihgfedcbaWXYZ';

    private KernelBrowser $client;
    private LlmAnbieterAttrappe $anbieter;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        // Ohne Neustart des Kernels zwischen den Anfragen bleibt die Attrappe eingesetzt
        $this->client->disableReboot();
        $this->anbieter = new LlmAnbieterAttrappe();
        self::getContainer()->set(LlmAnbieter::class, $this->anbieter);
    }

    private function registrierung(): Registrierung
    {
        return self::getContainer()->get(Registrierung::class);
    }

    public function testAdminSchaltetDieRegistrierungAufUndZu(): void
    {
        $this->registrierung()->schliessen();
        $this->client->loginUser($this->jobsuchendenAnlegen('admin@example.org', istAdmin: true));

        $this->client->request('GET', '/einstellungen');
        self::assertSelectorTextContains('#registrierung', 'zu');

        $this->client->submitForm('Registrierung öffnen');
        self::assertResponseRedirects('/einstellungen', 303);
        self::assertTrue($this->registrierung()->istOffen());

        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.erfolg', 'jetzt offen');

        $this->client->submitForm('Registrierung schließen');
        self::assertFalse($this->registrierung()->istOffen());
    }

    public function testNichtAdminSiehtDenSchalterNicht(): void
    {
        $this->client->loginUser($this->jobsuchendenAnlegen('nutzer@example.org'));

        $this->client->request('GET', '/einstellungen');

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('#registrierung');
    }

    public function testNichtAdminDarfNichtSchalten(): void
    {
        $this->registrierung()->schliessen();
        $this->client->loginUser($this->jobsuchendenAnlegen('nutzer@example.org'));

        $this->client->request('POST', '/einstellungen/registrierung', ['offen' => '1']);

        self::assertResponseStatusCodeSame(403);
        self::assertFalse($this->registrierung()->istOffen());
    }

    public function testSchaltenOhneGueltigesCsrfTokenWirdAbgelehnt(): void
    {
        $this->registrierung()->schliessen();
        $this->client->loginUser($this->jobsuchendenAnlegen('admin@example.org', istAdmin: true));

        $this->client->request('POST', '/einstellungen/registrierung', ['offen' => '1', '_token' => 'falsch']);

        self::assertResponseStatusCodeSame(403);
        self::assertFalse($this->registrierung()->istOffen());
    }

    public function testOhneAnmeldungGehtEsZurAnmeldung(): void
    {
        $this->client->request('GET', '/einstellungen');

        self::assertResponseRedirects('/anmelden');
    }

    public function testJederJobsuchendeSiehtDenAbschnittApiKeyUndTageslimit(): void
    {
        $this->client->loginUser($this->jobsuchendenAnlegen('nutzer@example.org'));

        $crawler = $this->client->request('GET', '/einstellungen');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#api-key', 'Kein API-Key hinterlegt');
        $feld = $crawler->filter('#api-key input[name="api_key"]');
        self::assertCount(1, $feld);
        self::assertSame('password', $feld->attr('type'));
        self::assertSame('', (string) $feld->attr('value'), 'nie vorbelegt');
        self::assertSelectorTextContains('#tageslimit', '300');
        self::assertSelectorTextContains('#tageslimit', 'Standard');
        self::assertSelectorTextContains('#tageslimit', 'Ausgabenlimit');
        self::assertSelectorExists('#tageslimit a[href^="https://console.anthropic.com"]');
        self::assertSelectorTextContains('#api-key', 'über dein eigenes Anthropic-Konto');
        self::assertSelectorTextContains('#tageslimit', 'deine Calls eines Kalendertags');
        self::assertSelectorTextNotContains('#api-key', 'Noch nicht wirksam');
        self::assertSelectorTextNotContains('#tageslimit', 'Server');
    }

    public function testDerKostenhinweisStehtMitUndOhneKey(): void
    {
        $this->anmelden('anna@example.org');

        $this->client->request('GET', '/einstellungen');
        self::assertSelectorTextContains('#api-key', 'Kein API-Key hinterlegt');
        $this->kostenhinweisPruefen();

        $this->keySpeichern(self::KEY);
        $this->client->followRedirect();
        self::assertSelectorTextContains('#api-key', 'hinterlegt am');
        $this->kostenhinweisPruefen();
    }

    public function testMitHaikuNenntDerKostenhinweisKeinAnderesModell(): void
    {
        $this->anmelden('anna@example.org');

        $this->client->request('GET', '/einstellungen');

        self::assertSelectorNotExists('#api-key .ki-kosten-anderes-modell');
        self::assertSelectorNotExists('#api-key .ki-kosten a[href="https://www.anthropic.com/pricing"]');
    }

    public function testMitAnderemModellSagtDerKostenhinweisDasUndVerlinktDiePreisliste(): void
    {
        $this->anbieter->modell = 'claude-sonnet-5-5';
        $this->anmelden('anna@example.org');

        $this->client->request('GET', '/einstellungen');

        $this->kostenhinweisPruefen();
        self::assertSelectorTextContains('#api-key .ki-kosten-anderes-modell', 'claude-sonnet-5-5');
        self::assertSelectorTextContains('#api-key .ki-kosten-anderes-modell', 'andere Kosten');
        self::assertSelectorExists('#api-key .ki-kosten-anderes-modell a[href="https://www.anthropic.com/pricing"]');
    }

    public function testKeyHinterlegenZeigtNurDatumUndDieLetztenVierZeichen(): void
    {
        $anna = $this->anmelden('anna@example.org');

        $this->keySpeichern(self::KEY);

        self::assertResponseRedirects('/einstellungen', 303);
        self::assertSame([self::KEY], $this->anbieter->gepruefteKeys);
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.erfolg', 'gespeichert');
        self::assertSelectorTextContains('#api-key', 'hinterlegt am');
        self::assertSelectorTextContains('#api-key', 'WXYZ');
        self::assertSame('', (string) $crawler->filter('#api-key input[name="api_key"]')->attr('value'), 'nie vorbelegt');
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString(self::KEY, $html);
        self::assertStringNotContainsString(substr(self::KEY, 0, -4), $html);

        $spalte = $this->spalte($anna);
        self::assertIsString($spalte);
        self::assertStringNotContainsString(self::KEY, $spalte, 'in der Datenbank nur verschlüsselt');
    }

    public function testKeyErsetzenUndLoeschen(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->keySpeichern(self::KEY);
        $vorher = $this->spalte($anna);

        $this->keySpeichern('sk-ant-api03-zweiter-key-ABCD');
        $this->client->followRedirect();
        self::assertSelectorTextContains('#api-key', 'ABCD');
        self::assertSelectorTextNotContains('#api-key', 'WXYZ');
        self::assertNotSame($vorher, $this->spalte($anna));

        $this->client->submitForm('API-Key löschen');
        self::assertResponseRedirects('/einstellungen', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.erfolg', 'gelöscht');
        self::assertSelectorTextContains('#api-key', 'Kein API-Key hinterlegt');
        self::assertNull($this->spalte($anna));
    }

    public function testAbgelehnterKeyWirdNichtGespeichertUndNirgendsAngezeigt(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->anbieter->pruefFehler = new LlmFehler(LlmFehlergrund::Zugang, 'HTTP 401 authentication_error – invalid x-api-key '.self::KEY);

        $this->keySpeichern(self::KEY);

        self::assertResponseRedirects('/einstellungen', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.fehler', 'abgelehnt');
        self::assertSelectorTextContains('#api-key', 'Kein API-Key hinterlegt');
        self::assertStringNotContainsString(self::KEY, (string) $this->client->getResponse()->getContent());
        self::assertNull($this->spalte($anna));
    }

    public function testBeiNichterreichbarkeitWirdNichtsGespeichert(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->anbieter->pruefFehler = new LlmFehler(LlmFehlergrund::Netz, 'Could not resolve host: api.anthropic.com');

        $this->keySpeichern(self::KEY);
        $this->client->followRedirect();

        self::assertSelectorTextContains('.hinweis.fehler', 'nicht erreichbar');
        self::assertNull($this->spalte($anna));
    }

    public function testNachFuenfPruefungenProStundeKommtEinHinweisStattEinerPruefung(): void
    {
        $this->anmelden('anna@example.org');
        $this->anbieter->pruefFehler = new LlmFehler(LlmFehlergrund::Zugang, 'HTTP 401');
        for ($i = 0; $i < 5; ++$i) {
            $this->keySpeichern(self::KEY);
        }

        $this->anbieter->pruefFehler = null;
        $this->keySpeichern(self::KEY);
        $this->client->followRedirect();

        self::assertCount(5, $this->anbieter->gepruefteKeys);
        self::assertSelectorTextContains('.hinweis.fehler', '5 Prüfungen pro Stunde');
        self::assertSelectorTextContains('#api-key', 'Kein API-Key hinterlegt');
    }

    public function testOhneServerSchluesselLaesstSichKeinKeySpeichernUndDieSeiteSagtEs(): void
    {
        self::getContainer()->set(ApiKeyVerschluesselung::class, new ApiKeyVerschluesselung(''));
        $anna = $this->anmelden('anna@example.org');

        $crawler = $this->client->request('GET', '/einstellungen');
        self::assertSelectorTextContains('#api-key', 'LLM_KEY_SCHLUESSEL');
        self::assertNotNull($crawler->filter('#api-key fieldset')->attr('disabled'), 'das Feld ist gesperrt');

        // Auch am gesperrten Feld vorbei wird nichts gespeichert
        $this->client->request('POST', '/einstellungen/api-key', [
            'api_key' => self::KEY,
            '_token' => (string) $crawler->filter('#api-key form.api-key-speichern input[name="_token"]')->attr('value'),
        ]);
        self::assertResponseRedirects('/einstellungen', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.fehler', 'LLM_KEY_SCHLUESSEL');
        self::assertSame([], $this->anbieter->gepruefteKeys);
        self::assertNull($this->spalte($anna));
    }

    /**
     * @return iterable<string, array{string, array<string, string>}>
     */
    public static function postOhneGueltigesToken(): iterable
    {
        yield 'speichern' => ['/einstellungen/api-key', ['api_key' => self::KEY, '_token' => 'falsch']];
        yield 'löschen' => ['/einstellungen/api-key/loeschen', ['_token' => 'falsch']];
        yield 'Tageslimit' => ['/einstellungen/tageslimit', ['tageslimit' => '5', '_token' => 'falsch']];
        yield 'ohne Token' => ['/einstellungen/api-key/loeschen', []];
    }

    /**
     * @param array<string, string> $daten
     */
    #[DataProvider('postOhneGueltigesToken')]
    public function testOhneGueltigesCsrfTokenWirdAbgelehnt(string $pfad, array $daten): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->keySpeichern(self::KEY);
        $vorher = $this->spalte($anna);
        $this->anbieter->gepruefteKeys = [];

        $this->client->request('POST', $pfad, $daten);

        self::assertResponseStatusCodeSame(403);
        self::assertSame([], $this->anbieter->gepruefteKeys);
        self::assertSame($vorher, $this->spalte($anna));
        self::assertNull($this->jobsuchender('anna@example.org')->getTageslimit());
    }

    public function testEigenesTageslimitSpeichernUndZurueckAufDenStandard(): void
    {
        $this->anmelden('anna@example.org');

        $this->tageslimitSpeichern('50');
        self::assertResponseRedirects('/einstellungen', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.erfolg', 'Tageslimit');
        self::assertSame(50, $this->jobsuchender('anna@example.org')->getTageslimit());
        self::assertSelectorTextContains('#tageslimit', '50');
        self::assertSame('50', $this->client->getCrawler()->filter('#tageslimit input[name="tageslimit"]')->attr('value'));

        $this->tageslimitSpeichern('0');
        $this->client->followRedirect();
        self::assertSame(0, $this->jobsuchender('anna@example.org')->getTageslimit());
        self::assertSelectorTextContains('#tageslimit', 'keine Calls');

        // ohne Obergrenze (Q3)
        $this->tageslimitSpeichern('100000');
        self::assertSame(100000, $this->jobsuchender('anna@example.org')->getTageslimit());

        $this->tageslimitSpeichern('');
        $this->client->followRedirect();
        self::assertNull($this->jobsuchender('anna@example.org')->getTageslimit());
        self::assertSelectorTextContains('#tageslimit', 'Standard');
        self::assertSelectorTextContains('#tageslimit', '300');
    }

    public function testEigenesTageslimitFuerAnschreibenSpeichernUndZurueckAufDenStandard(): void
    {
        $this->anmelden('anna@example.org');
        $crawler = $this->client->request('GET', '/einstellungen');
        self::assertStringContainsString('Höchstens 20 Calls für Entwürfe und Überarbeitungen pro Tag (Standard)', $crawler->filter('#tageslimit-anschreiben')->text());

        $this->tageslimitAnschreibenSpeichern('5');
        self::assertResponseRedirects('/einstellungen#tageslimit-anschreiben', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.erfolg', 'Tageslimit für Anschreiben');
        self::assertSame(5, $this->jobsuchender('anna@example.org')->getTageslimitAnschreiben());
        self::assertNull($this->jobsuchender('anna@example.org')->getTageslimit(), 'das Tageslimit fürs Bewerten bleibt');
        self::assertSame('5', $this->client->getCrawler()->filter('#tageslimit-anschreiben input[name="tageslimit_anschreiben"]')->attr('value'));

        $this->tageslimitAnschreibenSpeichern('0');
        $this->client->followRedirect();
        self::assertSame(0, $this->jobsuchender('anna@example.org')->getTageslimitAnschreiben());
        self::assertSelectorTextContains('#tageslimit-anschreiben', 'keine Entwürfe und keine Überarbeitungen');

        $this->tageslimitAnschreibenSpeichern('-1');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.fehler', 'ganze Zahl');
        self::assertSame(0, $this->jobsuchender('anna@example.org')->getTageslimitAnschreiben());

        $this->tageslimitAnschreibenSpeichern('');
        $this->client->followRedirect();
        self::assertNull($this->jobsuchender('anna@example.org')->getTageslimitAnschreiben());

        $this->client->request('POST', '/einstellungen/tageslimit-anschreiben', ['_token' => 'falsch', 'tageslimit_anschreiben' => '9']);
        self::assertResponseStatusCodeSame(403);
    }

    private function tageslimitAnschreibenSpeichern(string $wert): void
    {
        $this->client->request('GET', '/einstellungen');
        $this->client->submitForm('Tageslimit für Anschreiben speichern', ['tageslimit_anschreiben' => $wert]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function ungueltigeTageslimits(): iterable
    {
        yield 'negativ' => ['-1'];
        yield 'Kommazahl' => ['1.5'];
        yield 'Text' => ['viele'];
        yield 'zu groß für die Datenbank' => ['99999999999'];
    }

    #[DataProvider('ungueltigeTageslimits')]
    public function testUngueltigesTageslimitAendertNichts(string $eingabe): void
    {
        $this->anmelden('anna@example.org');
        $this->tageslimitSpeichern('50');

        $this->tageslimitSpeichern($eingabe);
        $this->client->followRedirect();

        self::assertSelectorTextContains('.hinweis.fehler', 'ganze Zahl');
        self::assertSame(50, $this->jobsuchender('anna@example.org')->getTageslimit());
    }

    public function testEinJobsuchenderSiehtUndAendertNurSeinenEigenenKeyUndSeinLimit(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->keySpeichern(self::KEY);
        $this->tageslimitSpeichern('42');
        $annasSpalte = $this->spalte($anna);

        $bernd = $this->anmelden('bernd@example.org');
        $this->client->request('GET', '/einstellungen');
        self::assertSelectorTextContains('#api-key', 'Kein API-Key hinterlegt');
        self::assertSelectorTextNotContains('#api-key', 'WXYZ');
        self::assertSelectorTextNotContains('#tageslimit', '42');

        $this->client->submitForm('Tageslimit speichern', ['tageslimit' => '7']);
        $this->keySpeichern('sk-ant-api03-berndskey-QRST');
        $this->client->request('GET', '/einstellungen');
        $this->client->submitForm('API-Key löschen');

        self::assertSame($annasSpalte, $this->spalte($anna), 'Annas Key bleibt');
        self::assertSame(42, $this->jobsuchender('anna@example.org')->getTageslimit());
        self::assertSame(7, $this->jobsuchender('bernd@example.org')->getTageslimit());
        self::assertNull($this->spalte($bernd));
    }

    private function kostenhinweisPruefen(): void
    {
        self::assertSelectorExists('#api-key .ki-kosten');
        self::assertSelectorTextContains('#api-key .ki-kosten', 'Claude Haiku 5.5');
        self::assertSelectorTextContains('#api-key .ki-kosten', 'eine Bewertung rund 0,001 $');
        self::assertSelectorTextContains('#api-key .ki-kosten', '1.000 Bewertungen rund 1 $');
        self::assertSelectorTextContains('#api-key .ki-kosten', 'Dezember 2026');
        self::assertSelectorTextContains('#api-key .ki-kosten', 'Lebenslauf');
        self::assertSelectorTextContains('#api-key .ki-kosten', 'Länge der Anzeigen');
        self::assertSelectorTextContains('#api-key .ki-kosten', 'Schätzung');
        self::assertSelectorTextNotContains('#api-key .ki-kosten', 'Vorausfüllen');
    }

    private function anmelden(string $email): Jobsuchender
    {
        $jobsuchender = $this->jobsuchendenAnlegen($email);
        $this->client->loginUser($jobsuchender);

        return $jobsuchender;
    }

    private function keySpeichern(string $key): void
    {
        $this->client->request('GET', '/einstellungen');
        $this->client->submitForm('API-Key prüfen und speichern', ['api_key' => $key]);
    }

    private function tageslimitSpeichern(string $wert): void
    {
        $this->client->request('GET', '/einstellungen');
        $this->client->submitForm('Tageslimit speichern', ['tageslimit' => $wert]);
    }

    private function spalte(Jobsuchender $jobsuchender): mixed
    {
        return self::getContainer()->get(Connection::class)->fetchOne(
            'SELECT api_key_verschluesselt FROM jobsuchender WHERE id = ?',
            [$jobsuchender->getId()],
        );
    }

    private function jobsuchender(string $email): Jobsuchender
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $jobsuchender = self::getContainer()->get(JobsuchenderRepository::class)->findOneBy(['email' => $email]);
        self::assertNotNull($jobsuchender);

        return $jobsuchender;
    }
}
