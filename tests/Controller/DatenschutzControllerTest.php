<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Öffentliche Datenschutzseite /datenschutz (#107).
 */
final class DatenschutzControllerTest extends WebTestCase
{
    use TestzustandZuruecksetzen;
    use JobsuchendeAnlegen;

    private const array KONTAKT_VARIABLEN = ['DATENSCHUTZ_NAME', 'DATENSCHUTZ_ANSCHRIFT', 'DATENSCHUTZ_EMAIL'];

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    /**
     * Setzt eine Umgebungsvariable wie in .env.local. Der Container liest sie erst,
     * wenn die Seite den Kontakt braucht, also beim nächsten Request.
     */
    private function konfigurieren(string $variable, string $wert): void
    {
        $_ENV[$variable] = $wert;
        $_SERVER[$variable] = $wert;
    }

    #[After]
    protected function kontaktZuruecksetzen(): void
    {
        foreach (self::KONTAKT_VARIABLEN as $variable) {
            $this->konfigurieren($variable, '');
        }
    }

    private function seitentext(): string
    {
        $this->client->request('GET', '/datenschutz');
        self::assertResponseIsSuccessful();

        return $this->client->getCrawler()->filter('main')->text();
    }

    public function testOhneAnmeldungErreichbar(): void
    {
        $this->client->request('GET', '/datenschutz');

        self::assertResponseStatusCodeSame(200);
        self::assertSelectorTextContains('h1', 'Datenschutzerklärung');
    }

    public function testAuchAngemeldetErreichbar(): void
    {
        $this->client->loginUser($this->jobsuchendenAnlegen('nutzer@example.org'));

        $this->client->request('GET', '/datenschutz');

        self::assertResponseStatusCodeSame(200);
        self::assertSelectorTextContains('.nutzer', 'nutzer@example.org');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function geschuetzteSeiten(): iterable
    {
        yield 'Startseite' => ['/'];
        yield 'Sichtungen' => ['/sichtungen'];
        yield 'Suchprofile' => ['/suchprofile'];
        yield 'Kandidatenprofil' => ['/kandidatenprofil'];
        yield 'Einstellungen' => ['/einstellungen'];
        yield 'Status' => ['/status'];
    }

    #[DataProvider('geschuetzteSeiten')]
    public function testAndereSeitenBleibenGeschuetzt(string $pfad): void
    {
        $this->client->request('GET', $pfad);

        self::assertResponseRedirects('/anmelden');
    }

    public function testEnthaeltDieAbschnitteEinsBisAcht(): void
    {
        $this->client->request('GET', '/datenschutz');

        $ueberschriften = $this->client->getCrawler()->filter('main h2')->each(
            static fn (Crawler $knoten): string => $knoten->text(),
        );
        self::assertSame([
            '1. Verantwortlicher und Kontakt',
            '2. Wozu die App dient',
            '3. Welche Daten verarbeitet werden',
            '4. Empfänger und Dienste',
            '5. Google Drive',
            '6. Speicherdauer',
            '7. Rechte der Betroffenen',
            '8. Stand',
        ], $ueberschriften);
    }

    public function testInhalteDerAbschnitte(): void
    {
        $text = $this->seitentext();

        // 2. Wozu die App dient
        self::assertStringContainsString('privates Werkzeug zur Stellensuche', $text);
        self::assertStringContainsString('offene Beta', $text);
        self::assertStringNotContainsString('Registrierung ist geschlossen', $text);
        // 3. Welche Daten verarbeitet werden
        foreach (['Passwort nur als Hash', 'Kandidatenprofil', 'Lebenslauf', 'Prioritäten', 'Wohnort', 'Koordinaten', 'Suchprofile', 'Bewerbungsstand', 'Verlauf', 'Notizen', 'Session-Cookie', 'in ihrer Datenbank', 'kein Tracking', 'IP-Adresse'] as $angabe) {
            self::assertStringContainsString($angabe, $text);
        }
        // 4. Empfänger und Dienste
        foreach (['netcup', 'Nominatim', 'OpenStreetMap', 'Bundesagentur für Arbeit', 'Anthropic', 'USA', 'healthchecks.io', 'keine personenbezogenen Daten'] as $empfaenger) {
            self::assertStringContainsString($empfaenger, $text);
        }
        // 5. Google Drive
        self::assertStringContainsString('rclone crypt', $text);
        self::assertStringContainsString('nicht zum Training von KI-Modellen', $text);
        // 6. Speicherdauer
        self::assertStringContainsString('die letzten 4 wöchentlichen', $text);
        self::assertStringContainsString('die letzten 3 vor einem Deploy', $text);
        // Sessions in der Datenbank (#141): Speicherort, Speicherdauer, nicht in den Backups
        self::assertStringContainsString('Sitzungen nach der Anmeldung: bis 14 Tage nach der letzten Anfrage', $text);
        // Entscheidung des PO vom 11.12.2026: Das Cookie entsteht schon vor der Anmeldung; Sitzungen ohne Anmeldung
        // leben höchstens 24 Minuten.
        self::assertStringContainsString('schon vor der Anmeldung', $text);
        self::assertStringNotContainsString('Nach der Anmeldung setzt die App ein Cookie', $text);
        self::assertStringContainsString('Sitzungen ohne Anmeldung, auch nach einem gescheiterten Anmeldeversuch: bis 24 Minuten', $text);
        self::assertStringContainsString('Sitzungen sind in keinem Backup enthalten', $text);
        // 7. Rechte der Betroffenen
        foreach (['Auskunft', 'Berichtigung', 'Löschung', 'Einschränkung', 'Datenübertragbarkeit', 'Widerspruch', 'Aufsichtsbehörde'] as $recht) {
            self::assertStringContainsString($recht, $text);
        }
        self::assertSelectorExists('a[href="https://myaccount.google.com/permissions"]');
        // 8. Stand
        self::assertMatchesRegularExpression('/Stand: \d{1,2}\. \w+ \d{4}/u', $text);
    }

    /**
     * Ergänzungen für die offene Beta (#144, Konzept § 4.1): Registrierung mit Mail, Mailversand über Google,
     * Löschfrist von 7 Tagen, Daten in Backups bis zu 4 Wochen, selbst hinzugefügte Anzeigen privat, Statusseite
     * nur für den Betreiber.
     */
    public function testNenntDieRegelnDerOffenenBeta(): void
    {
        $this->client->request('GET', '/datenschutz');
        $crawler = $this->client->getCrawler();

        $links = $crawler->filter('#mail-links')->text();
        foreach (['Registrierung', 'Passwort vergessen', 'Löschung', '48 Stunden', '1 Stunde', 'nur ein Hash'] as $angabe) {
            self::assertStringContainsString($angabe, $links);
        }
        $gmail = $crawler->filter('#gmail')->text();
        self::assertStringContainsString('Mailserver von Google', $gmail);
        self::assertStringContainsString('„Gesendet“', $gmail);
        $loeschfrist = $crawler->filter('#loeschfrist')->text();
        self::assertStringContainsString('7 Tage', $loeschfrist);
        self::assertStringContainsString('abbrechen', $loeschfrist);
        self::assertStringContainsString('nie bestätigt', $this->seitentext());
        self::assertStringContainsString('bis zu 4 Wochen', $this->seitentext());
        self::assertStringContainsString('nur du siehst sie', $crawler->filter('#eigene-anzeigen')->text());
        self::assertStringContainsString('sieht nur der Betreiber', $crawler->filter('#statusseite')->text());
    }

    /**
     * Kontenliste des Admins (#195): Der Betreiber sieht die Konten mit E-Mail, „zuletzt aktiv“ und Verbrauch.
     */
    public function testNenntDieKontenlisteDesBetreibers(): void
    {
        $this->client->request('GET', '/datenschutz');

        $kontenliste = $this->client->getCrawler()->filter('#kontenliste')->text();
        foreach (['nur der Betreiber', 'E-Mail-Adresse', '„zuletzt aktiv“', 'Verbrauch', 'LLM-Calls', 'API-Key selbst zeigt die Liste nie'] as $angabe) {
            self::assertStringContainsString($angabe, $kontenliste);
        }
        self::assertStringContainsString('„zuletzt aktiv“', $this->seitentext());
    }

    /**
     * Zulassung neuer Konten (#198): Der Betreiber sieht die Adresse neuer Konten und entscheidet; abgelehnte und
     * nicht zugelassene Konten werden gelöscht.
     */
    public function testNenntDieZulassungNeuerKonten(): void
    {
        $this->client->request('GET', '/datenschutz');

        $zulassung = $this->client->getCrawler()->filter('#zulassung')->text();
        foreach (['Neue Konten muss der Betreiber derzeit zulassen', 'sieht er nach der Bestätigung deiner E-Mail-Adresse die Adresse', 'entscheidet, ob er dein Konto zulässt', 'Lehnt er ab oder lässt er dein Konto innerhalb von 30 Tagen nach der Bestätigung nicht zu, wird es sofort endgültig gelöscht'] as $angabe) {
            self::assertStringContainsString($angabe, $zulassung);
        }
        self::assertStringContainsString('Ein Konto, das 30 Tage nach der Bestätigung der E-Mail-Adresse noch nicht zugelassen ist, ebenso.', $this->seitentext());
    }

    /**
     * Anfrage der KI-Freigabe (#197, Entscheidung des PO vom 14.12.2026): Die Kontenliste nennt, wann angefragt und
     * wann abgelehnt wurde, und wie lange beides gespeichert bleibt.
     */
    public function testNenntInDerKontenlisteDieAnfrageDerKiFreigabe(): void
    {
        $this->client->request('GET', '/datenschutz');

        $kontenliste = $this->client->getCrawler()->filter('#kontenliste')->text();
        foreach ([
            'Fragst du die KI-Freigabe selbst an, sieht der Betreiber dort, wann du angefragt hast',
            'wann er abgelehnt hat',
            'du sie zurückziehst, du einen gültigen eigenen API-Key hinterlegst oder das Konto endgültig gelöscht wird',
            'Eine Ablehnung bleibt gespeichert, bis der Betreiber eine Freigabe erteilt, du erneut anfragst oder das Konto endgültig gelöscht wird',
        ] as $angabe) {
            self::assertStringContainsString($angabe, $kontenliste);
        }
    }

    public function testDriveScopeUndLimitedUseStehenWoertlichDarin(): void
    {
        $text = $this->seitentext();

        self::assertStringContainsString('https://www.googleapis.com/auth/drive.file', $text);
        self::assertStringContainsString(
            'The use and transfer of information received from Google APIs to any other app will adhere to Google API Services User Data Policy, including the Limited Use requirements.',
            $text,
        );
        self::assertSelectorExists('a[href="https://developers.google.com/terms/api-services-user-data-policy"]');
    }

    /**
     * Ablauf der Bewertung mit eigenem API-Key (ADR 0006, Q1, #118); die rechtliche Bewertung klärt der PO selbst.
     */
    public function testBeschreibtDieBewertungUeberDasEigeneAnthropicKonto(): void
    {
        $this->client->request('GET', '/datenschutz');

        $anthropic = $this->client->getCrawler()->filter('#anthropic')->text();
        self::assertStringContainsString('Nur wenn du einen eigenen API-Key hinterlegt hast oder einer KI-Freigabe des Betreibers zugestimmt hast', $anthropic);
        self::assertStringContainsString('über dein eigenes Anthropic-Konto', $anthropic);
        self::assertStringContainsString('ohne Key und ohne KI-Freigabe geht nichts an Anthropic', $anthropic);
        // Nach dem Löschen des eigenen Keys springt bei zugestimmter KI-Freigabe der Key des Betreibers ein (ADR 0008, F1)
        self::assertStringNotContainsString('Löschst du den Key, gehen keine weiteren Daten an Anthropic', $anthropic);
        self::assertStringContainsString('Löschst du den Key, gehen über deinen Key keine weiteren Daten an Anthropic', $anthropic);
        self::assertStringContainsString('Hast du einer KI-Freigabe zugestimmt, gehen sie danach über das Anthropic-Konto des Betreibers an Anthropic, bis du die Freigabe beendest', $anthropic);
        // KI-Freigabe (#196, ADR 0008)
        $freigabe = $this->client->getCrawler()->filter('#ki-freigabe')->text();
        self::assertStringContainsString('Erst wenn du in der App zustimmst', $freigabe);
        self::assertStringContainsString('über das Anthropic-Konto des Betreibers an Anthropic', $freigabe);
        self::assertStringContainsString('Lebenslauf, Prioritäten und die Stellen', $freigabe);
        foreach (['Lebenslauf', 'Prioritäten', 'Stelle'] as $daten) {
            self::assertStringContainsString($daten, $anthropic);
        }
        // Per Text der eingefügte Anzeigentext (#92), per Link der Text der abgerufenen Seite (#93, PO 12.12.2026)
        self::assertStringContainsString('vorausfüllen, geht der eingefügte Text der Anzeige oder, bei einem Link, der Text der abgerufenen Seite an Anthropic', $anthropic);
        self::assertStringContainsString('Stand: 14. Dezember 2026', $this->seitentext());
        $apiKey = $this->client->getCrawler()->filter('#api-key')->text();
        self::assertStringContainsString('nur verschlüsselt', $apiKey);
        self::assertStringContainsString('Lebenslauf und Prioritäten speichert die App verschlüsselt', $this->seitentext());
        // Keine rechtliche Bewertung im Text
        foreach (['AVV', 'Auftragsverarbeitung', 'Art. 28', 'Rechtsgrundlage'] as $rechtlich) {
            self::assertStringNotContainsString($rechtlich, $this->seitentext());
        }
    }

    public function testKontaktKommtAusDerKonfiguration(): void
    {
        $this->konfigurieren('DATENSCHUTZ_NAME', 'Erika Beispiel');
        $this->konfigurieren('DATENSCHUTZ_ANSCHRIFT', 'Beispielweg 7, 12345 Beispielstadt');
        $this->konfigurieren('DATENSCHUTZ_EMAIL', 'datenschutz@example.org');

        $this->client->request('GET', '/datenschutz');

        self::assertResponseIsSuccessful();
        $kontakt = $this->client->getCrawler()->filter('#kontakt')->text();
        self::assertStringContainsString('Erika Beispiel', $kontakt);
        self::assertStringContainsString('Beispielweg 7, 12345 Beispielstadt', $kontakt);
        self::assertStringContainsString('datenschutz@example.org', $kontakt);
        self::assertStringNotContainsString('noch nicht hinterlegt', $kontakt);
        self::assertSelectorExists('#kontakt a[href="mailto:datenschutz@example.org"]');
    }

    public function testOhneKontaktStehtNochNichtHinterlegt(): void
    {
        $this->client->request('GET', '/datenschutz');

        self::assertResponseIsSuccessful();
        $kontakt = $this->client->getCrawler()->filter('#kontakt dd')->each(
            static fn (Crawler $knoten): string => $knoten->text(),
        );
        self::assertSame(['noch nicht hinterlegt', 'noch nicht hinterlegt', 'noch nicht hinterlegt'], $kontakt);
        self::assertSelectorNotExists('#kontakt a[href^="mailto:"]');
    }

    public function testFehltNurEinWertStehtNurDortNochNichtHinterlegt(): void
    {
        $this->konfigurieren('DATENSCHUTZ_NAME', 'Erika Beispiel');
        $this->konfigurieren('DATENSCHUTZ_ANSCHRIFT', '   ');
        $this->konfigurieren('DATENSCHUTZ_EMAIL', 'datenschutz@example.org');

        $this->client->request('GET', '/datenschutz');

        $kontakt = $this->client->getCrawler()->filter('#kontakt dd')->each(
            static fn (Crawler $knoten): string => $knoten->text(),
        );
        self::assertSame(['Erika Beispiel', 'noch nicht hinterlegt', 'datenschutz@example.org'], $kontakt);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function oeffentlicheSeiten(): iterable
    {
        yield 'Anmeldung' => ['/anmelden'];
        yield 'Registrierung' => ['/registrieren'];
        yield 'Datenschutz' => ['/datenschutz'];
    }

    #[DataProvider('oeffentlicheSeiten')]
    public function testFussVerlinktDatenschutzOhneAnmeldung(string $pfad): void
    {
        $this->client->request('GET', $pfad);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('footer.fuss a[href="/datenschutz"]', 'Datenschutz');
    }

    public function testFussVerlinktDatenschutzAuchAngemeldet(): void
    {
        $this->client->loginUser($this->jobsuchendenAnlegen('nutzer@example.org'));

        $this->client->request('GET', '/einstellungen');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('footer.fuss a[href="/datenschutz"]', 'Datenschutz');
    }
}
