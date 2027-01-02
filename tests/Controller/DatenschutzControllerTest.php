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

    public function testEnthaeltDieAbschnitteEinsBisNeun(): void
    {
        $this->client->request('GET', '/datenschutz');

        $ueberschriften = $this->client->getCrawler()->filter('main h2')->each(
            static fn (Crawler $knoten): string => $knoten->text(),
        );
        self::assertSame([
            '1. Verantwortlicher und Kontakt',
            '2. Wozu die App dient',
            '3. Welche Daten verarbeitet werden',
            '4. Rechtsgrundlagen',
            '5. Empfänger und Dienste',
            '6. Google Drive',
            '7. Speicherdauer',
            '8. Rechte der Betroffenen',
            '9. Stand',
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
        // 5. Empfänger und Dienste
        foreach (['netcup', 'Nominatim', 'OpenStreetMap', 'Bundesagentur für Arbeit', 'Anthropic', 'USA', 'healthchecks.io', 'keine personenbezogenen Daten'] as $empfaenger) {
            self::assertStringContainsString($empfaenger, $text);
        }
        // 6. Google Drive
        self::assertStringContainsString('rclone crypt', $text);
        self::assertStringContainsString('nicht zum Training von KI-Modellen', $text);
        // 7. Speicherdauer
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
        // 8. Rechte der Betroffenen
        foreach (['Auskunft', 'Berichtigung', 'Löschung', 'Einschränkung', 'Datenübertragbarkeit', 'Widerspruch', 'Aufsichtsbehörde'] as $recht) {
            self::assertStringContainsString($recht, $text);
        }
        self::assertSelectorExists('a[href="https://myaccount.google.com/permissions"]');
        // 9. Stand
        self::assertMatchesRegularExpression('/Stand: \d{1,2}\. \w+ \d{4}/u', $text);
    }

    /**
     * Ergänzungen für die offene Beta (#144, Konzept § 4.1): Registrierung mit Mail, Löschfrist von 7 Tagen, Daten in
     * Backups bis zu 4 Wochen, selbst hinzugefügte Anzeigen privat, Statusseite nur für die Admins.
     */
    public function testNenntDieRegelnDerOffenenBeta(): void
    {
        $this->client->request('GET', '/datenschutz');
        $crawler = $this->client->getCrawler();

        $links = $crawler->filter('#mail-links')->text();
        foreach (['Registrierung', 'Passwort vergessen', 'Löschung', '48 Stunden', '1 Stunde', 'nur ein Hash'] as $angabe) {
            self::assertStringContainsString($angabe, $links);
        }
        $loeschfrist = $crawler->filter('#loeschfrist')->text();
        self::assertStringContainsString('7 Tage', $loeschfrist);
        self::assertStringContainsString('abbrechen', $loeschfrist);
        self::assertStringContainsString('nie bestätigt', $this->seitentext());
        self::assertStringContainsString('bis zu 4 Wochen', $this->seitentext());
        self::assertStringContainsString('nur du siehst sie', $crawler->filter('#eigene-anzeigen')->text());
        self::assertStringContainsString('sehen nur die Admins', $crawler->filter('#statusseite')->text());
    }

    /**
     * Versand der Tagesmails auf der Statusseite (#269): nur Zahlen, Probemails zählen nicht; am Konto steht, wann
     * zuletzt eine Tagesmail gescheitert ist.
     */
    public function testNenntDieZahlenDerTagesmailAufDerStatusseite(): void
    {
        $this->client->request('GET', '/datenschutz');
        $crawler = $this->client->getCrawler();

        self::assertStringContainsString(
            'Zur Tagesmail zeigt sie nur Zahlen: wie viele Konten sie eingeschaltet haben und wie viele Tagesmails heute verschickt wurden und wie viele gescheitert sind, ohne Adressen, Namen und Inhalte; Probemails zählen nicht mit.',
            $crawler->filter('#statusseite')->text(),
        );
        self::assertStringContainsString(
            'wann die letzte Tagesmail rausging und wann zuletzt eine auch nach mehreren Versuchen nicht verschickt werden konnte',
            $crawler->filter('#tagesmail')->text(),
        );
    }

    /**
     * Kontenliste des Admins (#195): Die Admins sehen die Konten mit E-Mail, „zuletzt aktiv“ und Verbrauch.
     */
    public function testNenntDieKontenlisteDesBetreibers(): void
    {
        $this->client->request('GET', '/datenschutz');

        $kontenliste = $this->client->getCrawler()->filter('#kontenliste')->text();
        foreach (['nur die Admins', 'E-Mail-Adresse', '„zuletzt aktiv“', 'Verbrauch', 'LLM-Calls', 'API-Key selbst zeigt die Liste nie', 'für welche Funktionen sie gilt und wie es je Funktion steht'] as $angabe) {
            self::assertStringContainsString($angabe, $kontenliste);
        }
        self::assertStringContainsString('„zuletzt aktiv“', $this->seitentext());
    }

    /**
     * Zulassung neuer Konten (#198, #208): Die Admins sehen die Adresse neuer Konten und entscheiden; abgelehnte Konten
     * werden sofort gelöscht, nicht zugelassene beim nächsten täglichen Lauf.
     */
    public function testNenntDieZulassungNeuerKonten(): void
    {
        $this->client->request('GET', '/datenschutz');

        $zulassung = $this->client->getCrawler()->filter('#zulassung')->text();
        foreach ([
            'Neue Konten müssen die Admins derzeit zulassen',
            'sehen sie in der Kontenliste deine Adresse',
            'Per Mail bekommen sie deine Adresse und 7 Tage vor Ablauf der Frist eine Erinnerung mit dem Löschtermin',
            'Lehnt ein Admin ab, wird dein Konto sofort endgültig gelöscht',
            'ist es 30 Tage nach der Bestätigung nicht zugelassen, wird es beim nächsten täglichen Lauf endgültig gelöscht',
        ] as $angabe) {
            self::assertStringContainsString($angabe, $zulassung);
        }
        self::assertStringNotContainsString('Betreiber', $zulassung);
        self::assertStringContainsString('Ein Konto, das 30 Tage nach der Bestätigung der E-Mail-Adresse noch nicht zugelassen ist, wird beim nächsten täglichen Lauf endgültig gelöscht.', $this->seitentext());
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
            'Fragst du die KI-Freigabe selbst an, sehen die Admins dort, wann du angefragt hast',
            'wann er abgelehnt hat',
            'du sie zurückziehst, du einen gültigen eigenen API-Key hinterlegst oder das Konto endgültig gelöscht wird',
            'Eine Ablehnung bleibt gespeichert, bis ein Admin eine Freigabe erteilt, du erneut anfragst oder das Konto endgültig gelöscht wird',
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
        self::assertStringContainsString('Nur wenn du einen eigenen API-Key hinterlegt hast oder der jeweiligen Funktion einer KI-Freigabe des Betreibers zugestimmt hast', $anthropic);
        self::assertStringContainsString('über dein eigenes Anthropic-Konto', $anthropic);
        self::assertStringContainsString('ohne Key, ohne KI-Freigabe und ohne Claude-Abo (siehe unten) geht nichts an Anthropic.', $anthropic);
        // Nach dem Löschen des eigenen Keys springt bei zugestimmter KI-Freigabe der Key des Betreibers ein (ADR 0008, F1)
        self::assertStringNotContainsString('Löschst du den Key, gehen keine weiteren Daten an Anthropic', $anthropic);
        self::assertStringContainsString('Löschst du den Key, gehen über deinen Key keine weiteren Daten an Anthropic', $anthropic);
        // Je Funktion (#287): nur die Daten der zugestimmten Funktion, bis diese Funktion oder die ganze Freigabe endet
        self::assertStringNotContainsString('bis du die Freigabe beendest', $anthropic);
        self::assertStringContainsString('Hast du einer Funktion der KI-Freigabe zugestimmt, gehen die Daten dieser Funktion danach über das Anthropic-Konto des Betreibers an Anthropic, bis du diese Funktion oder die ganze Freigabe beendest', $anthropic);
        // KI-Freigabe (#196, ADR 0008)
        $freigabe = $this->client->getCrawler()->filter('#ki-freigabe')->text();
        self::assertStringContainsString('Erst wenn du in der App einer Funktion zustimmst oder die Freigabe selbst anfragst (die Anfrage gilt als Zustimmung', $freigabe);
        // Die Anfrage gilt nur für die Funktionen, die ihr Hinweis nannte; eine von vor #288 nannte Anschreiben nicht
        self::assertStringContainsString('die Anfrage gilt als Zustimmung zu den Funktionen, die ein Admin daraufhin freigibt und die der Hinweis beim Anfragen nannte; eine Anfrage, die schon vor der Freigabe von Anschreiben offen war, nannte Anschreiben nicht', $freigabe);
        self::assertStringContainsString('Beendet ein Admin die ganze Freigabe, bekommst du eine Mail.', $freigabe);
        self::assertStringContainsString('über das Anthropic-Konto des Betreibers an Anthropic', $freigabe);
        self::assertStringContainsString('beim Bewerten Lebenslauf, Prioritäten und die Stellen', $freigabe);
        // Je Funktion (#287): zustimmen, beenden, neu dazugeschaltete Funktionen
        self::assertStringContainsString('Die Freigabe gilt je Funktion', $freigabe);
        self::assertStringContainsString('beim Vorausfüllen nur der Text der Anzeige oder der abgerufenen Seite', $freigabe);
        self::assertStringContainsString('erst nach deiner erneuten Zustimmung', $freigabe);
        self::assertStringContainsString('Du kannst jede Funktion einzeln oder die ganze Freigabe jederzeit in den Einstellungen beenden', $freigabe);
        foreach (['Lebenslauf', 'Prioritäten', 'Stelle'] as $daten) {
            self::assertStringContainsString($daten, $anthropic);
        }
        // Per Text der eingefügte Anzeigentext (#92), per Link der Text der abgerufenen Seite (#93, PO 12.12.2026)
        self::assertStringContainsString('vorausfüllen, geht der eingefügte Text der Anzeige oder, bei einem Link, der Text der abgerufenen Seite an Anthropic', $anthropic);
        self::assertStringContainsString('Stand: 2. Januar 2027', $this->seitentext());
        $apiKey = $this->client->getCrawler()->filter('#api-key')->text();
        self::assertStringContainsString('nur verschlüsselt', $apiKey);
        self::assertStringContainsString('Lebenslauf, Prioritäten und Musteranschreiben speichert die App verschlüsselt', $this->seitentext());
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
        self::assertSelectorTextSame('footer.fuss a[href="/datenschutz"]', 'Anbieter und Datenschutz');
    }

    public function testFussVerlinktDatenschutzAuchAngemeldet(): void
    {
        $this->client->loginUser($this->jobsuchendenAnlegen('nutzer@example.org'));

        $this->client->request('GET', '/einstellungen');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('footer.fuss a[href="/datenschutz"]', 'Anbieter und Datenschutz');
    }

    /**
     * Rechtsgrundlagen (#208, Entscheidungen des PO vom 14.12.2026): Vertrag, Einwilligung für die KI-Freigabe,
     * berechtigtes Interesse, TDDDG für die Cookies, Pflichtangaben und keine automatisierte Entscheidung.
     */
    public function testNenntDieRechtsgrundlagen(): void
    {
        $this->client->request('GET', '/datenschutz');
        $crawler = $this->client->getCrawler();

        self::assertSelectorTextSame('#rechtsgrundlagen h2', '4. Rechtsgrundlagen');
        $text = $crawler->filter('#rechtsgrundlagen')->text();
        foreach ([
            'Art. 6 Abs. 1 lit. b DSGVO',
            'die Bewertung mit deinem eigenen API-Key',
            'Die Bewertung, das Vorausfüllen und Anschreiben über das Anthropic-Konto des Betreibers (KI-Freigabe) beruhen auf deiner Einwilligung, die du je Funktion erteilst (Art. 6 Abs. 1 lit. a DSGVO)',
            'für eine Funktion, indem du sie beendest, oder für alle, indem du die Freigabe beendest',
            'der Widerruf wirkt für die Zukunft',
            'Art. 6 Abs. 1 lit. f DSGVO',
            'Protokolle, die Drosselung von Anmeldungen, Registrierungen und Mails, Backups, die Statusseite, die Kontenliste und die Zulassung neuer Konten beruhen auf dem berechtigten Interesse des Betreibers',
            'Angaben Dritter in selbst hinzugefügten Anzeigen',
            'Session-Cookie und CSRF-Cookie sind für den Betrieb unbedingt erforderlich (§ 25 Abs. 2 Nr. 2 TDDDG)',
            'Für ein Konto brauchst du eine E-Mail-Adresse und ein Passwort',
            'Alles andere ist freiwillig',
            'eine automatisierte Entscheidung im Sinne von Art. 22 DSGVO findet nicht statt',
        ] as $angabe) {
            self::assertStringContainsString($angabe, $text);
        }
    }

    /**
     * Vertragspartner und Drittlandübermittlung in Abschnitt 5 (#208).
     */
    public function testNenntVertragspartnerUndDrittlandUebermittlung(): void
    {
        $this->client->request('GET', '/datenschutz');
        $crawler = $this->client->getCrawler();

        $netcup = $crawler->filter('#netcup')->text();
        foreach (['netcup GmbH (Karlsruhe, Deutschland)', 'Hosting und Mailversand', 'Auftragsverarbeiter'] as $angabe) {
            self::assertStringContainsString($angabe, $netcup);
        }
        $anthropic = $crawler->filter('#anthropic-vertrag')->text();
        foreach (['nach deinem eigenen Vertrag mit Anthropic', 'Anthropic Ireland, Limited (Dublin, Irland) Auftragsverarbeiter des Betreibers', 'Standardvertragsklauseln', 'nach 30 Tagen', 'nicht zum Training'] as $angabe) {
            self::assertStringContainsString($angabe, $anthropic);
        }
        $nominatim = $crawler->filter('#nominatim')->text();
        foreach (['OpenStreetMap Foundation (Vereinigtes Königreich)', 'auch aus selbst hinzugefügten Anzeigen und aus deinen weitergeleiteten Mails', 'Angemessenheitsbeschluss'] as $angabe) {
            self::assertStringContainsString($angabe, $nominatim);
        }
        $google = $crawler->filter('#google')->text();
        foreach (['Google Ireland Limited, Gordon House, Barrow Street, Dublin 4, Irland', 'Google LLC', 'EU-US Data Privacy Framework'] as $angabe) {
            self::assertStringContainsString($angabe, $google);
        }
        self::assertStringContainsString('„Vermittler ausschließen“', $crawler->filter('#bundesagentur')->text());
        self::assertStringContainsString('ruft der Server die Seite ab; ihr Betreiber sieht dabei nur die Adresse des Servers', $crawler->filter('#stelle-per-url')->text());
    }

    /**
     * Adzuna wird nicht eingebunden (Entscheidung des PO vom 22.12.2026, #236); seit #247 gibt es den Messbefehl
     * nicht mehr, also geht nichts an Adzuna und die Datenschutzerklärung nennt es nicht.
     */
    public function testNenntAdzunaNicht(): void
    {
        $this->client->request('GET', '/datenschutz');

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('#adzuna');
        self::assertStringNotContainsStringIgnoringCase('Adzuna', (string) $this->client->getResponse()->getContent());
    }

    /**
     * Mailversand über netcup statt Gmail (#208, Entscheidung des PO vom 14.12.2026), mit allen Mailarten aus
     * templates/emails/.
     */
    public function testMailversandUeberNetcupOhneGmail(): void
    {
        $this->client->request('GET', '/datenschutz');
        $crawler = $this->client->getCrawler();

        self::assertSelectorNotExists('#gmail');
        $mail = $crawler->filter('#mail')->text();
        self::assertStringStartsWith('netcup (Mailversand):', $mail);
        foreach ([
            'Bestätigung der E-Mail-Adresse', // bestaetigung
            'Zurücksetzen des Passworts', // passwort_zuruecksetzen
            'Löschung des Kontos', // konto_loeschung
            'KI-Freigabe (erteilt, beendet)', // ki_freigabe_erteilt, ki_freigabe_beendet
            'Zulassung (zugelassen, abgelehnt)', // konto_zugelassen, konto_abgelehnt
            'Hinweise auf wartende Konten', // konto_wartet
            'Erinnerungen an deren Löschtermin', // konten_verfallen_bald
            'wenn du sie eingeschaltet oder eine Probemail angefordert hast, die Tagesmail mit deinen neuen Treffern, Terminen, Hinweisen auf Funkstille und deinen automatischen Bewerbungen', // tagesmail (#260, #263, #264, #267, #305)
            'Mailserver von netcup',
            'nicht in einem Ordner „Gesendet“',
        ] as $angabe) {
            self::assertStringContainsString($angabe, $mail);
        }
        $text = $this->seitentext();
        self::assertStringNotContainsString('Gmail', $text);
        self::assertStringNotContainsString('Kopien der verschickten Mails im', $text);
    }

    /**
     * Tagesmail (#260): freiwillig, Inhalt der Mail, was gespeichert wird; Empfänger ist netcup (Mailversand). Dazu der
     * Link „Tagesmail abbestellen“ (#262), die Termine (#263), die Funkstille (#264) und das Ende nach 60 Tagen ohne
     * Anmeldung (#266), die Probemail (#267) und die automatischen Bewerbungen (#305).
     */
    public function testNenntDieTagesmail(): void
    {
        $this->client->request('GET', '/datenschutz');
        $crawler = $this->client->getCrawler();

        $tagesmail = $crawler->filter('#tagesmail')->text();
        foreach ([
            'Freiwillig',
            'in den Einstellungen selbst ein und aus, Standard ist aus',
            'Score, Titel, Firma, nächster Ort mit Entfernung oder Arbeitsmodell, Gehalt und einen Link in die App',
            'ohne die Begründung der Bewertung',
            // #263: Termine oben in der Mail, ohne Notiz, ohne verworfene Treffer und Absagen
            'Oben stehen deine Termine von heute bis zum Tag der nächsten Tagesmail',
            'Tag, Uhrzeit, Art, Titel und Firma der Stelle, Ort oder Link und ein Link zum Treffer, ohne deine Notiz zum Termin',
            'Termine an Treffern, die du verworfen oder für die du eine Absage bekommen hast, nicht',
            // #264: Funkstille einmal, wenn sie beginnt, und was dazu gespeichert wird
            'Darunter steht einmal, wenn sie beginnt, jede Funkstille an deinen Bewerbungen',
            'je Bewerbung Titel und Firma der Stelle, wann du dich beworben hast, und ein Link zum Treffer',
            'Gibt es weder neue Treffer noch Termine noch Funkstille noch Neues zum automatischen Bewerben noch einen Hinweis auf eine ausgefallene KI-Bewertung, kommt keine Mail, außer der letzten nach 60 Tagen ohne Nutzung und einer Probemail, die du selbst anforderst',
            // #305: automatisch bewerben ganz oben, ohne Adresse und Text
            'Ist für dein Konto das automatische Bewerben freigegeben, steht ganz oben, welche Bewerbungen der Jobfinder seit der letzten Tagesmail verschickt hat (auch im Probelauf, dann so gekennzeichnet) und welche seitdem neu auf dich warten',
            'ohne Bewerbungsadresse und ohne den Text der Bewerbung',
            'solange der Versand eingeschaltet ist und pausiert, der Grund der Pause',
            'wann er für die Tagesmail geprüft wurde und wann sie zuletzt eine Funkstille daran gemeldet hat',
            'In den Backups bleiben sie, bis diese rotiert sind',
            // #262: Abbestellen ohne Anmeldung
            'ohne Anmeldung über den Link „Tagesmail abbestellen“ am Ende jeder Tagesmail',
            // #266: Ende nach 60 Tagen ohne Anmeldung
            'Hast du die App 60 Tage lang nicht angemeldet genutzt, gezählt ab dem Tag, an dem du zuletzt aktiv warst, oder ab dem Einschalten, je nachdem, was später war',
            'kommt an deinem nächsten Tag der Tagesmail eine letzte Mail, die das sagt; danach ist die Tagesmail aus',
            'Das Öffnen einer Mail zählt dabei nicht',
            'An deinem Konto ändert sich dadurch sonst nichts; es wird nicht gelöscht.',
            // #267: Probemail
            'Mit dem Knopf „Probemail schicken“ in den Einstellungen schickst du dir selbst eine Probemail',
            'Treffer der letzten 24 Stunden, höchstens 3 pro Stunde, nur an die E-Mail-Adresse deines Kontos, auch wenn die Tagesmail aus ist',
            'Sie ändert nichts an der Tagesmail',
        ] as $angabe) {
            self::assertStringContainsString($angabe, $tagesmail);
        }
        $links = $crawler->filter('#mail-links')->text();
        foreach (['„Tagesmail abbestellen“', 'interne Nummer deines Kontos', 'nicht deine E-Mail-Adresse', 'läuft nicht ab', 'kann nur die Tagesmail ausschalten, meldet nicht an und zeigt keine Daten deines Kontos'] as $angabe) {
            self::assertStringContainsString($angabe, $links);
        }
        self::assertStringContainsString('die Tagesmail mit deinen neuen Treffern, Terminen, Hinweisen auf Funkstille und deinen automatischen Bewerbungen', $crawler->filter('#mail')->text());
        self::assertStringContainsString('Mailserver von netcup, der dafür deine E-Mail-Adresse und den Inhalt der Mail erhält', $crawler->filter('#mail')->text());
    }

    /**
     * Ergänzungen in Abschnitt 3 (#208): Bewertungen und Sichtungen, LLM-Calls, alle Anmeldeversuche, CSRF-Cookie,
     * Protokolle ohne Nutzer-IP, Hinweis zu besonderen Kategorien.
     */
    public function testNenntBewertungenAnmeldeversucheCookiesUndProtokolle(): void
    {
        $this->client->request('GET', '/datenschutz');
        $crawler = $this->client->getCrawler();

        $bewertungen = $crawler->filter('#bewertungen')->text();
        foreach (['Bewertungen und Sichtungen', 'Score, Begründung, Pro und Contra', 'Frühere Bewertungen bleiben beim Neubewerten erhalten', 'Gründe, warum sie kein Treffer ist', 'unverschlüsselt'] as $angabe) {
            self::assertStringContainsString($angabe, $bewertungen);
        }
        self::assertStringContainsString('jeder LLM-Call mit Zeitpunkt, Zweck, Modell, verbrauchten Tokens und der Angabe, ob er über deinen Key oder eine KI-Freigabe lief', $crawler->filter('#api-key')->text());
        $anmeldeversuche = $crawler->filter('#anmeldeversuche')->text();
        self::assertStringContainsString('eine Anmeldung versucht wurde, erfolgreich oder nicht', $anmeldeversuche);
        self::assertStringContainsString('Nach einem Fehlversuch steht die eingegebene E-Mail-Adresse in der Sitzung', $anmeldeversuche);
        self::assertStringContainsString('CSRF-Cookie', $crawler->filter('#csrf-cookie')->text());
        $protokolle = $crawler->filter('#protokolle')->text();
        foreach (['Protokolle:', 'Browserkennung und verweisender Seite', 'ohne deine IP-Adresse', 'in diesem Zugriffsprotokoll erscheinen die Links aus den Mails nur gekürzt', 'Die App protokolliert technische Abläufe', 'können die Fehlermeldungen von Webserver und App die aufgerufene Adresse und die verweisende Seite vollständig enthalten, auch einen Link aus einer Mail'] as $angabe) {
            self::assertStringContainsString($angabe, $protokolle);
        }
        self::assertStringNotContainsString('Zugriffsprotokolle', $this->seitentext());
        $kategorien = $crawler->filter('#besondere-kategorien')->text();
        foreach (['Gesundheit', 'Behinderung', 'Religion', 'politischer Meinung', 'Gewerkschaftszugehörigkeit', 'sexueller Orientierung'] as $angabe) {
            self::assertStringContainsString($angabe, $kategorien);
        }
        self::assertStringContainsString('die letzten Suchanfragen an die Bundesagentur mit Suchbegriff, Wohnort und Umkreis, ohne Angabe des Kontos', $crawler->filter('#statusseite')->text());
        foreach (['#statusseite', '#kontenliste', '#zulassung'] as $abschnitt) {
            self::assertStringNotContainsString('Betreiber', $crawler->filter($abschnitt)->text());
        }
    }

    /**
     * Dokumentenablage (#211, Konzept § 4.11): welche Dateien, verschlüsselt, nicht an Anthropic, Angaben Dritter,
     * Löschen und Backups; Rechtsgrundlage Vertrag.
     */
    public function testNenntDieDokumentenablage(): void
    {
        $this->client->request('GET', '/datenschutz');
        $crawler = $this->client->getCrawler();

        $dokumente = $crawler->filter('#dokumente')->text();
        foreach (['Unterlagen:', 'PDF, JPG oder PNG', 'Lebenslauf', 'Zeugnisse', 'Art, Titel, Dateiname, Größe', 'verschlüsselt', 'gehen nicht an Anthropic', 'Angaben Dritter', 'löschst du selbst', 'mit dem Konto', 'Backups'] as $angabe) {
            self::assertStringContainsString($angabe, $dokumente);
        }
        self::assertStringContainsString('die Ablage deiner Unterlagen', $crawler->filter('#rechtsgrundlagen')->text());
    }

    /**
     * Bewerbungsmappe (#217, Antwort des PO vom 15.12.2026 auf Frage 2 im PR #228): das Anschreiben als PDF unter den
     * Unterlagen, gelöscht in der Detailansicht und mit dem Treffer; die festgehaltenen Mappen als eigener Punkt.
     */
    public function testNenntAnschreibenAlsPdfUndFestgehalteneMappen(): void
    {
        $this->client->request('GET', '/datenschutz');
        $crawler = $this->client->getCrawler();

        $dokumente = $crawler->filter('#dokumente')->text();
        self::assertStringContainsString('das fertige Anschreiben, das du an einem Treffer als PDF hochlädst', $dokumente);
        self::assertStringContainsString('ein Anschreiben in der Detailansicht seines Treffers', $dokumente);
        self::assertStringContainsString('mit dem Treffer wird sein Anschreiben gelöscht', $dokumente);

        $mappen = $crawler->filter('#mappen')->text();
        foreach (['Bewerbungsmappen:', 'wann und in welchem Format (PDF oder ZIP)', 'Art, Titel (verschlüsselt) und eine Prüfsumme', 'auch wenn du das Dokument später löschst', 'Die Mappe selbst speichert die App nicht', 'mit dem Treffer und mit dem Konto gelöscht', 'Backups'] as $angabe) {
            self::assertStringContainsString($angabe, $mappen);
        }
        self::assertStringContainsString('samt der festgehaltenen Bewerbungsmappen', $crawler->filter('#rechtsgrundlagen')->text());
    }

    /**
     * Ansprechpartner (#213, Konzept § 4.11): Daten Dritter, welche Angaben, verschlüsselt, nur beim Entwerfen eines
     * Anschreibens an Anthropic (#215), Löschen und Backups; Rechtsgrundlage berechtigtes Interesse.
     */
    public function testNenntAnsprechpartnerAlsDatenDritter(): void
    {
        $this->client->request('GET', '/datenschutz');
        $crawler = $this->client->getCrawler();

        $ansprechpartner = $crawler->filter('#ansprechpartner')->text();
        foreach (['Ansprechpartner:', 'Daten Dritter', 'Name', 'Rolle', 'E-Mail-Adresse', 'Telefonnummer', 'verschlüsselt', 'An Anthropic gehen sie nur', 'Anschreiben entwerfen', 'löschst du selbst', 'mit dem Treffer', 'mit dem Konto', 'Backups'] as $angabe) {
            self::assertStringContainsString($angabe, $ansprechpartner);
        }
        self::assertStringNotContainsString('gehen nicht an Anthropic', $ansprechpartner);
        self::assertStringContainsString('Ansprechpartner bei Firmen', $crawler->filter('#berechtigtes-interesse')->text());
    }

    /**
     * Bewerbungsadresse (#299, Konzept § 4.12): Suche im Text jeder Anzeige in der App nach festen Regeln, ohne Abruf (danach liest die KI, #326); die
     * erkannten Adressen verschlüsselt an der Anzeige (Entscheidung des PO vom 29.12.2026), sichtbar nur für freigegebene
     * Konten, gelöscht mit der Anzeige; die Zählung über alle Treffer nur als Zahlen ohne Adressen und ohne Konto; die
     * eigene Adresse verschlüsselt als mögliches Datum Dritter, Löschen und Backups; berechtigtes Interesse.
     */
    public function testNenntBewerbungsadresse(): void
    {
        $this->client->request('GET', '/datenschutz');
        $crawler = $this->client->getCrawler();

        $bewerbungsadresse = $crawler->filter('#bewerbungsadresse')->text();
        foreach (['Bewerbungsadresse:', 'im Text jeder Anzeige', 'nach festen Regeln', 'ohne Abruf fremder Seiten', 'verschlüsselt an der Anzeige', 'auch bei Konten, für die das automatische Bewerben nicht freigegeben ist', 'bestimmt sie sie neu', 'Daten Dritter', 'nur, wenn das automatische Bewerben für dein Konto freigegeben ist', 'die du sehen darfst', 'Gelöscht werden sie mit ihrer Anzeige', 'solange die Anzeige gespeichert ist', 'über die Treffer aller Konten', 'auch bei Konten ohne Freigabe', 'nur eine Zählung ohne Adressen und ohne Bezug auf ein Konto', 'die Zählung selbst wird nicht gespeichert', 'Datum Dritter', 'mit dem Treffer', 'mit dem Konto', 'In den Backups bleiben die erkannten Adressen'] as $angabe) {
            self::assertStringContainsString($angabe, $bewerbungsadresse);
        }
        // Die Entscheidung des PO vom 29.12.2026 (an der Anzeige speichern) hebt „nicht eigens gespeichert“ auf.
        self::assertStringNotContainsString('nicht eigens gespeichert', $bewerbungsadresse);
        $berechtigtesInteresse = $crawler->filter('#berechtigtes-interesse')->text();
        self::assertStringContainsString('Bewerbungsadressen, die du an deinen Treffern einträgst', $berechtigtesInteresse);
        self::assertStringContainsString('die Bewerbungsadressen, die die App im Text der Anzeigen erkennt und an ihnen speichert', $berechtigtesInteresse);
        // Die Zählung über alle Konten dient dem Betreiber, nicht dem Vertrag mit dem Jobsuchenden (Mangel 4 der Prüfung von PR #309).
        self::assertStringContainsString('Die Zählung der Bewerbungsadressen über die Texte aller Treffer aller Konten beruht auf dem berechtigten Interesse des Betreibers', $berechtigtesInteresse);
        self::assertStringNotContainsString('Zählung der Bewerbungsadressen', $crawler->filter('#rechtsgrundlage-vertrag')->text());
    }

    /**
     * Originalanzeige der Firma (#300, Konzept § 4.12): Abruf nur für passende Treffer freigegebener Konten, höchstens
     * einmal je Anzeige, mit robots.txt, nie LinkedIn, StepStone, Indeed oder Arbeitnow; Ergebnis verschlüsselt an der
     * Anzeige, die Seite selbst nicht.
     */
    public function testNenntDenAbrufDerOriginalanzeige(): void
    {
        $this->client->request('GET', '/datenschutz');
        $crawler = $this->client->getCrawler();

        $abschnitt = $crawler->filter('#originalanzeige')->text();
        foreach (['Originalanzeige der Firma:', 'keine Bewerbungsadresse', 'nur bei Konten mit Freigabe', '„Gemerkt“', '„Bewerben“', 'in der Regel einmal je Anzeige', 'robots.txt', 'nie bei LinkedIn, StepStone, Indeed, Arbeitnow', 'wählt danach ein KI-Modell von Anthropic unter ihnen die Bewerbungsadresse aus', 'verschlüsselt an der Anzeige', 'Bewerbungslink', 'die Auswahl der KI', 'seit wann sie wartet', 'Zeitpunkt des Abrufs', 'Die Seite selbst wird nicht gespeichert', 'Daten Dritter', 'mit ihrer Anzeige', 'Backups'] as $angabe) {
            self::assertStringContainsString($angabe, $abschnitt);
        }
        self::assertStringContainsString('nur die Adresse des Servers', $crawler->filter('#originalanzeige-abruf')->text());
        self::assertStringContainsString('die, die sie in der Originalanzeige der Firma oder auf der Webseite der Firma findet', $crawler->filter('#berechtigtes-interesse')->text());
    }

    /**
     * #366: Nicht mehr „höchstens einmal je Anzeige“; genannt sind die Wiederholungen von Originalanzeige und Webseite
     * (kurzer Ausfall, einmal nach der Umstellung, „Erneut suchen“), dass das bisherige Ergebnis bleibt, und was dafür
     * gespeichert wird.
     */
    public function testNenntDieGanzeAnzeigeAmTreffer(): void
    {
        $crawler = $this->client->request('GET', '/datenschutz');

        $text = $crawler->filter('#ganze-anzeige')->text();
        foreach (['„Ganze Anzeige einfügen“', 'wie bei „Stelle per URL“', 'den vollen Titel und den Text der Anzeige', 'den Link, wenn du einen angibst, und wann', 'Angaben Dritter', 'Nur du siehst das, spätere Mails ändern es nicht', 'spätestens mit deinem Konto', 'einmal neu bewertet'] as $angabe) {
            self::assertStringContainsString($angabe, $text);
        }
        self::assertStringContainsString('an einem Treffer die ganze Anzeige hinzu und lässt sie vorausfüllen', $crawler->filter('#anthropic')->text());
        self::assertStringContainsString('an einem Treffer die ganze Anzeige per Link hinzu', $crawler->filter('#stelle-per-url')->text());
    }

    public function testNenntDieWiederholungDerAdresssuche(): void
    {
        $crawler = $this->client->request('GET', '/datenschutz');

        self::assertStringNotContainsString('höchstens einmal je Anzeige', $crawler->filter('#originalanzeige')->text());
        self::assertStringNotContainsString('höchstens einmal je Anzeige', $crawler->filter('#webseite-der-firma')->text());
        $original = $crawler->filter('#originalanzeige-wiederholung')->text();
        foreach (['solange der Treffer keine Bewerbungsadresse hat', 'nach etwa einer Stunde und noch einmal nach einem Tag', 'einmal für Suchen, die vor dieser Fassung der Erklärung abgeschlossen waren', '„Erneut suchen“', 'höchstens einmal am Tag je Anzeige', 'nur, wenn die robots.txt es inzwischen erlaubt', 'bleibt das bisherige daneben gespeichert', 'bleibt das bisherige Ergebnis gespeichert'] as $angabe) {
            self::assertStringContainsString($angabe, $original);
        }
        self::assertStringContainsString('wie oft er danach schon wiederholt wurde', $crawler->filter('#originalanzeige-ausfall')->text());
        self::assertStringContainsString('auch das bisherige Ergebnis, und wann du zuletzt „Erneut suchen“ getippt hast', $crawler->filter('#originalanzeige-ausfall')->text());
        $webseite = $crawler->filter('#webseite-wiederholung')->text();
        foreach (['dieselben Seiten nach etwa einer Stunde und noch einmal nach einem Tag ab, ohne neue Websuche', 'läuft einmal neu', '„Erneut suchen“ startet sie mit neuer Websuche', 'bleibt das bisherige gespeichert'] as $angabe) {
            self::assertStringContainsString($angabe, $webseite);
        }
        self::assertStringContainsString('wann du zuletzt „Erneut suchen“ getippt hast', $crawler->filter('#webseite-wiederholung-gespeichert')->text());
    }

    /**
     * Webseite der Firma (#327, Konzept § 4.12): Suche nur für passende Treffer, in der Regel einmal je Anzeige, Websuche nur
     * über das Claude-Abo mit Firmenname, Ort, Links und Mail-Domains, Abruf durch den Server mit robots.txt, nie
     * Jobportale; Ergebnis verschlüsselt an der Anzeige, die Seiten selbst nicht.
     */
    public function testNenntDieSucheAufDerWebseiteDerFirma(): void
    {
        $this->client->request('GET', '/datenschutz');
        $crawler = $this->client->getCrawler();

        $abschnitt = $crawler->filter('#webseite-der-firma')->text();
        foreach (['Webseite der Firma:', 'in der Regel einmal je Anzeige', 'nie, wenn die Anzeige eine Bewerbung per Mail ausschließt', 'Websuche von Anthropic', 'Steht es auf dem API-Key, nimmt die App ohne Websuche nur die Links und die Domains der Mailadressen aus der Anzeige', 'bei „Claude-Abo mit API-Key als Ersatz“, wenn die geplante Aufgabe nach 4 Stunden nicht geantwortet hat, du einen gültigen eigenen API-Key hast', 'Bei „Claude-Abo“ ohne Ersatz (und beim Ersatz ohne gültigen Key) wartet die Suche weiter auf die geplante Aufgabe', 'ein passender Treffer eines anderen Kontos zur selben Anzeige übernehmen', 'deren Seiten den Namen der Firma nennen', 'höchstens 3 weitere Seiten', 'robots.txt', 'nie bei Jobportalen', 'verschlüsselt an der Anzeige', 'Die Seiten selbst werden nicht gespeichert', 'Daten Dritter', 'Backups', 'auch für den automatischen Versand'] as $angabe) {
            self::assertStringContainsString($angabe, $abschnitt);
        }
        $anthropic = $crawler->filter('#anthropic-webseite')->text();
        foreach (['der Name der Firma, der Ort der Stelle und die Links und Domains der Mailadressen', 'Dein Lebenslauf und andere Angaben aus deinem Konto gehen dabei nicht mit', 'Über den API-Key gibt es keine Websuche'] as $angabe) {
            self::assertStringContainsString($angabe, $anthropic);
        }
        self::assertStringContainsString('Originalanzeige oder die Webseite einer Firma', $crawler->filter('#originalanzeige-abruf')->text());
        self::assertStringContainsString('bei der Suche auf der Webseite der Firma statt', $crawler->filter('#anthropic-claude-abo')->text());
        self::assertStringContainsString('woher die Adresse stammt (etwa „auf der Webseite der Firma“)', $crawler->filter('#tagesmail-bewerbungen')->text());
    }

    /**
     * Die Seite der Stelle (#364): höchstens 3 weitere Seiten, zuerst die der Stelle; Überschrift und bis zu 300 Zeichen
     * Umgebung je Adresse gehen an Anthropic, samt Namen von Ansprechpartnern, und bleiben wie die Zeile an der Anzeige
     * (Entscheidung des PO vom 01.01.2027, Option B).
     */
    public function testNenntUmgebungUndSeiteDerStelle(): void
    {
        $this->client->request('GET', '/datenschutz');
        $crawler = $this->client->getCrawler();

        $webseite = $crawler->filter('#webseite-der-firma')->text();
        foreach (['höchstens 3 weitere Seiten derselben Webseite', 'zuerst die Seite, deren Link zum Titel der Stelle passt', 'nie erkennbare Seiten anderer Stellen', 'höchstens 6 Seiten je Suche', 'die Überschrift des Abschnitts und bis zu 300 Zeichen Text vor und nach der Zeile (wie bei der Originalanzeige, auch nachdem die KI gewählt hat)'] as $angabe) {
            self::assertStringContainsString($angabe, $webseite);
        }
        self::assertStringNotContainsString('höchstens 2 weitere', $webseite);
        self::assertStringNotContainsString('solange die Auswahl der KI aussteht auch die Überschrift', $webseite);
        $originalanzeige = $crawler->filter('#originalanzeige')->text();
        foreach (['die Überschrift des Abschnitts und bis zu 300 Zeichen Text der Seite vor und nach dieser Zeile', 'Name, Rolle und Telefonnummer von Ansprechpartnern', 'Überschrift und Umgebung bleiben wie die Zeile gespeichert, auch nachdem die KI gewählt hat'] as $angabe) {
            self::assertStringContainsString($angabe, $originalanzeige);
        }
        self::assertStringNotContainsString('nicht weiter aufgehoben', $originalanzeige);
        foreach (['der Überschrift ihres Abschnitts, bis zu 300 Zeichen Text der Seite davor und danach', 'nicht die ganze Seite', 'auch Ansprechpartner, die neben der Adresse stehen', 'Dein Lebenslauf und andere Angaben aus deinem Konto gehen dabei nicht mit'] as $angabe) {
            self::assertStringContainsString($angabe, $crawler->filter('#anthropic-bewerbungsadresse')->text());
        }
        self::assertStringContainsString('bis zu 300 Zeichen Text davor und danach (darin auch Namen von Ansprechpartnern)', $crawler->filter('#anthropic-webseite')->text());
        self::assertStringContainsString('darin auch Namen von Ansprechpartnern, zur Auswahl der Bewerbungsadresse an Anthropic', $crawler->filter('#berechtigtes-interesse')->text());
    }

    /**
     * Auswahl der Bewerbungsadresse per LLM-Call (Korrektur zu #300, Konzept § 4.12): Kontaktdaten Dritter aus der
     * Originalanzeige gehen an Anthropic, über den eigenen API-Key oder das eigene Claude-Abo, nie über die KI-Freigabe.
     */
    public function testNenntDieAuswahlDerBewerbungsadresseDurchDieKi(): void
    {
        $this->client->request('GET', '/datenschutz');
        $crawler = $this->client->getCrawler();

        $abschnitt = $crawler->filter('#anthropic-bewerbungsadresse')->text();
        foreach (['Originalanzeige einer Firma', 'Titel und Firma der Stelle', 'je mit der Zeile der Seite', 'nicht die ganze Seite', 'Kontaktdaten Dritter an Anthropic', 'Dein Lebenslauf und andere Angaben aus deinem Konto gehen dabei nicht mit', '„Anschreiben schreiben über“', 'eigenen API-Key', 'Claude-Abo', 'nie über eine KI-Freigabe des Betreibers', 'passenden Treffers eines freigegebenen Kontos', 'auch die Anfrage eines anderen Kontos', 'über dessen Weg', 'kommt sie über dieses Konto 4 Stunden lang nicht voran'] as $angabe) {
            self::assertStringContainsString($angabe, $abschnitt);
        }
        self::assertStringNotContainsString('für das Konto des Treffers, für den die Originalanzeige abgerufen wurde', $abschnitt);
        self::assertStringContainsString('bei der Auswahl der Bewerbungsadresse', $crawler->filter('#anthropic-claude-abo')->text());
        self::assertStringContainsString('zur Auswahl der Bewerbungsadresse an Anthropic', $crawler->filter('#berechtigtes-interesse')->text());
    }

    /**
     * Die KI liest den Anzeigentext (#326, Konzept § 4.12): der ganze Text samt Kontaktdaten Dritter geht an Anthropic,
     * auf dem Weg des Anschreibens; das Ergebnis steht verschlüsselt an der Anzeige.
     */
    public function testNenntDasLesenDesAnzeigentextsDurchDieKi(): void
    {
        $this->client->request('GET', '/datenschutz');
        $crawler = $this->client->getCrawler();

        $abschnitt = $crawler->filter('#anthropic-anzeigentext')->text();
        foreach (['um die Bewerbungsadresse zu finden', 'die Ansprechpartner zu nennen', 'auch, wenn der Text keine Adresse nennt', 'die festen Regeln schon eine Bewerbungsadresse erkannt haben', 'für deine Bewerbungen', 'einmal nachgelesen', 'der ganze Text der Anzeige', 'Kontaktdaten Dritter an Anthropic', 'Dein Lebenslauf und andere Angaben aus deinem Konto gehen dabei nicht mit', 'wie bei der Auswahl in der Originalanzeige', 'auch eine Bewerbung eines anderen freigegebenen Kontos', 'auch eine abgeschlossene', 'über deren Weg weiter (ihren API-Key oder ihr Claude-Abo)', 'nur noch für eine Bewerbung weiter, zählen davon nur die Ansprechpartner', 'je Text einer Anzeige einmal'] as $angabe) {
            self::assertStringContainsString($angabe, $abschnitt);
        }
        $bewerbungsadresse = $crawler->filter('li#bewerbungsadresse')->text();
        self::assertStringNotContainsString('ohne KI', $bewerbungsadresse);
        self::assertStringContainsString('speichert die App verschlüsselt an der Anzeige und löscht es mit ihr', $bewerbungsadresse);
        self::assertStringContainsString('solange die Stelle ausgeschrieben ist', $bewerbungsadresse);
        foreach (['eine Prüfsumme des gelesenen Texts', 'seit wann das Lesen wartet', 'ab wann es erneut versucht wird'] as $angabe) {
            self::assertStringContainsString($angabe, $bewerbungsadresse);
        }
        self::assertSame('Abschnitt 5, „Anthropic“', $crawler->filter('li#bewerbungsadresse a[href="#anthropic-anzeigentext"]')->text());
        self::assertStringContainsString('beim Lesen des Anzeigentexts', $crawler->filter('#anthropic-claude-abo')->text());
        self::assertStringContainsString('zum Lesen der Bewerbungsadresse und der Ansprechpartner an Anthropic', $crawler->filter('#berechtigtes-interesse')->text());
    }

    /**
     * Die KI liest den Ansprechpartner aus der Anzeige (#331, Konzept § 4.11): bis zu 3 Personen, nur was wörtlich im Text
     * steht, verschlüsselt an der Anzeige und gelöscht mit ihr; am Treffer nur, wenn er noch keinen hat, und nur einmal;
     * nur bei freigegebenen Konten; Rechtsgrundlage berechtigtes Interesse.
     */
    public function testNenntDieAnsprechpartnerAusDerAnzeige(): void
    {
        $this->client->request('GET', '/datenschutz');
        $crawler = $this->client->getCrawler();

        $abschnitt = $crawler->filter('#ansprechpartner-aus-der-anzeige')->text();
        foreach (['für das automatische Bewerben freigegeben', 'bis zu 3 Personen', 'Name, Rolle, E-Mail-Adresse und Telefonnummer', 'deren Name wörtlich im Text steht', 'verschlüsselt an der Anzeige', 'löscht sie mit der Anzeige', '„aus der Anzeige“', 'noch keinen hat', 'was du löschst, kommt nicht wieder', 'Bei Konten ohne Freigabe legt die App keine an'] as $angabe) {
            self::assertStringContainsString($angabe, $abschnitt);
        }
        self::assertStringContainsString('die genannten Ansprechpartner', $crawler->filter('li#bewerbungsadresse')->text());
        self::assertStringContainsString('die die App daraus an der Anzeige speichert und an deinen Treffern einträgt', $crawler->filter('#berechtigtes-interesse')->text());
    }

    /**
     * Anschreiben (#215, Konzept § 4.11): Text verschlüsselt, Musteranschreiben im Kandidatenprofil; beim Entwerfen
     * gehen Lebenslauf, Prioritäten, Musteranschreiben, Stelle und Ansprechpartner (Entscheidung des PO vom 15.12.2026)
     * an Anthropic; Rechtsgrundlage Vertrag. Seit #288 (Entscheidung des PO vom 26.12.2026) auch über eine KI-Freigabe,
     * dann auf Grund der Einwilligung.
     */
    public function testNenntDieAnschreibenUndWasDafuerAnAnthropicGeht(): void
    {
        $this->client->request('GET', '/datenschutz');
        $crawler = $this->client->getCrawler();

        $anschreiben = $crawler->filter('#anschreiben')->text();
        foreach (['Anschreiben:', 'verschlüsselt', 'löschst du selbst', 'mit dem Treffer', 'mit dem Konto', 'Backups'] as $angabe) {
            self::assertStringContainsString($angabe, $anschreiben);
        }
        self::assertStringContainsString('Musteranschreiben', $crawler->filter('#kandidatenprofil')->text());

        $anthropic = $crawler->filter('#anthropic-anschreiben')->text();
        foreach (['Anschreiben', 'Lebenslauf', 'Prioritäten', 'Musteranschreiben', 'Text der Stelle', 'Ansprechpartner des Treffers', 'Name, Rolle, E-Mail-Adresse und Telefonnummer', 'eigenes Anthropic-Konto'] as $angabe) {
            self::assertStringContainsString($angabe, $anthropic);
        }
        self::assertStringNotContainsString('nie über eine KI-Freigabe', $anthropic);
        self::assertStringContainsString('oder, wenn du den Anschreiben einer KI-Freigabe zugestimmt hast und keinen gültigen eigenen API-Key hast, über das Anthropic-Konto des Betreibers', $anthropic);
        self::assertStringContainsString('Notizen und Unterlagen gehen dabei nicht an Anthropic', $anthropic);
        self::assertStringContainsString('deine Anschreiben und ihre Entwürfe mit deinem eigenen API-Key', $crawler->filter('#rechtsgrundlage-vertrag')->text());
        self::assertStringContainsString('Anschreiben über eine KI-Freigabe beruhen dagegen auf deiner Einwilligung', $crawler->filter('#rechtsgrundlage-vertrag')->text());
    }

    /**
     * Anschreiben über die KI-Freigabe (#288): Einwilligung je Funktion auch für Anschreiben, die Ansprechpartner gehen
     * auch dann an Anthropic, und die KI-Freigabe nennt Anschreiben mit ihren Daten.
     */
    public function testNenntAnschreibenUeberDieKiFreigabe(): void
    {
        $this->client->request('GET', '/datenschutz');
        $crawler = $this->client->getCrawler();

        self::assertStringContainsString('Die Bewertung, das Vorausfüllen und Anschreiben über das Anthropic-Konto des Betreibers (KI-Freigabe) beruhen auf deiner Einwilligung, die du je Funktion erteilst', $crawler->filter('#einwilligung')->text());
        self::assertStringContainsString('auch wenn ein Anschreiben über eine KI-Freigabe entworfen wird', $crawler->filter('#berechtigtes-interesse')->text());
        $freigabe = $crawler->filter('#ki-freigabe')->text();
        self::assertStringContainsString('für jede Funktion einzeln: Bewerten, Vorausfüllen und Anschreiben', $freigabe);
        self::assertStringContainsString('bei Anschreiben dieselben Daten wie mit eigenem Key (siehe oben)', $freigabe);
        $kontenliste = $crawler->filter('#kontenliste')->text();
        self::assertStringContainsString('ihre Tageslimits und wie viele Calls über den Key des Admins liefen, je für Bewerten und Vorausfüllen und für Anschreiben', $kontenliste);
    }

    /**
     * Anschreiben überarbeiten (#216, Konzept § 4.11, Entscheidung des PO vom 16.12.2026, Option A): Die Fassung vor
     * der letzten Überarbeitung wird verschlüsselt aufgehoben und mit Treffer und Konto gelöscht; beim Überarbeiten
     * gehen aktueller Text und Anweisung an Anthropic, die Ansprechpartner nicht. Die Anweisung liegt verschlüsselt am
     * Anschreiben, bis die Überarbeitung abgeschlossen ist (Entscheidung des PO vom 17.12.2026, Option B).
     */
    public function testNenntVorigeFassungUndWasBeimUeberarbeitenAnAnthropicGeht(): void
    {
        $this->client->request('GET', '/datenschutz');
        $crawler = $this->client->getCrawler();

        $anschreiben = $crawler->filter('#anschreiben')->text();
        self::assertStringNotContainsString('frühere Fassungen hebt sie nicht auf', $anschreiben);
        self::assertStringNotContainsString('Zeitpunkt des Entwurfs', $anschreiben);
        self::assertStringContainsString('bei einem Entwurf, einer Überarbeitung oder einer Vorbereitung, Modell und Zeitpunkt des letzten KI-Schritts', $anschreiben);
        foreach (['Fassung vor der letzten Überarbeitung', '„Rückgängig“', 'Ältere Fassungen hebt sie nicht auf', 'ein neuer Entwurf und eine Vorbereitung, die neu schreibt, verwerfen auch die vorige Fassung', 'mit dem Konto Text und vorige Fassung gelöscht', 'leerst und speicherst; das löscht auch die vorige Fassung', 'und deine Anweisung zum Überarbeiten, bis die Überarbeitung abgeschlossen ist'] as $angabe) {
            self::assertStringContainsString($angabe, $anschreiben);
        }

        $anthropic = $crawler->filter('#anthropic-anschreiben')->text();
        foreach (['Anschreiben überarbeiten', 'außer den Ansprechpartnern', 'der aktuelle Text des Anschreibens', 'deine Anweisung'] as $angabe) {
            self::assertStringContainsString($angabe, $anthropic);
        }
    }

    /**
     * Alert-Adresse und weitergeleitete Mails (#250): Adresse, Postfach bei netcup, nicht erkannte Mails, Aufbewahrung.
     */
    public function testNenntAlertAdresseWeitergeleiteteMailsAufbewahrungUndNetcup(): void
    {
        $this->client->request('GET', '/datenschutz');
        $crawler = $this->client->getCrawler();

        $mails = $crawler->filter('#alert-mails')->text();
        foreach (['Alert-Adresse', 'zufälligen Teil', 'weiterleiten', 'Postfach des Betreibers bei netcup', 'alle 30 Minuten', 'ungelesen', 'nicht erkannte Mails', 'verschlüsselt', 'nur du siehst sie', 'einzeln löschen', 'keine Adressen und keine Inhalte'] as $angabe) {
            self::assertStringContainsString($angabe, $mails);
        }
        self::assertStringContainsString('die du an deine Alert-Adresse weiterleitest', $crawler->filter('#netcup')->text());
        self::assertStringContainsString('Alert-Adresse', $crawler->filter('#rechtsgrundlage-vertrag')->text());
        $dauer = $crawler->filter('#speicherdauer-alert-mails')->text();
        foreach (['höchstens 30 Minuten', '30 Tage nach ihrem Eingang', 'mit dem Konto', 'Backups'] as $angabe) {
            self::assertStringContainsString($angabe, $dauer);
        }
        self::assertStringContainsString('nicht erkannte Mails sehen auch die Admins nicht', $crawler->filter('#statusseite')->text());
    }

    /**
     * Stellen aus weitergeleiteten Mails (#252, #253): was je Stelle gespeichert wird und die Ausnahme für die Links von
     * StepStone und Indeed, die sich nicht kürzen lassen und deshalb nur verschlüsselt gespeichert werden.
     */
    public function testNenntDieStellenAusMailsUndDieVerschluesseltenLinks(): void
    {
        $this->client->request('GET', '/datenschutz');

        $stellen = $this->client->getCrawler()->filter('#stellen-aus-mails')->text();
        foreach (['Titel, Firma, Ort', 'nur du siehst', 'LinkedIn', 'gekürzt', 'StepStone', 'Indeed', 'samt der persönlichen Kennungen', 'nur verschlüsselt', 'nicht im Protokoll', 'nicht an Anthropic', 'Gehalt', 'bis dein Konto gelöscht wird'] as $angabe) {
            self::assertStringContainsString($angabe, $stellen);
        }
    }

    /**
     * Arbeitsmodell aus Mails (#293, Entscheidung des PO vom 27.12.2026, Option A): es wird mit der Anzeige gespeichert,
     * bei LinkedIn aus der HTML-Fassung gelesen, die danach verworfen wird, und geht in die Bewertung.
     */
    public function testNenntDasArbeitsmodellAusMails(): void
    {
        $this->client->request('GET', '/datenschutz');

        $stellen = $this->client->getCrawler()->filter('#stellen-aus-mails')->text();
        foreach (['Titel, Firma, Ort, den Link und, wenn die Mail es nennt, das Arbeitsmodell', 'remote, hybrid, vor Ort oder Homeoffice möglich', 'HTML-Fassung der Mail', 'danach verwirft', 'Das Arbeitsmodell geht in die Bewertung'] as $angabe) {
            self::assertStringContainsString($angabe, $stellen);
        }
        self::assertStringContainsString('Stand: 2. Januar 2027', $this->seitentext());
    }

    /**
     * Einzelvorschläge von StepStone (#320): Die Beschreibung der Stelle aus der Mail wird gespeichert und geht in die
     * Bewertung; den vollen Titel liest die App aus der HTML-Fassung, die sie danach verwirft.
     */
    public function testNenntDieBeschreibungAusStepstoneMails(): void
    {
        $this->client->request('GET', '/datenschutz');

        $stellen = $this->client->getCrawler()->filter('#stellen-aus-mails')->text();
        self::assertStringContainsString('einen kurzen Textausschnitt und Gehalt; sie gehen wie eine Beschreibung der Stelle in die Bewertung. Enthält eine Mail von StepStone auch die Beschreibung der Stelle, speichert die App sie ebenfalls; sie geht wie bei anderen Quellen in die Bewertung.', $stellen);
        self::assertStringContainsString('Bei LinkedIn liest die App das Arbeitsmodell, bei StepStone den vollen Titel der Stelle aus der HTML-Fassung der Mail, die sie danach verwirft.', $stellen);
    }

    /**
     * Berichtigung zu den Alert-Mails (#296, Wortlaut vom PO am 28.12.2026 freigegeben): teilweise gelesene Mails,
     * Nominatim, Reste nach dem Löschen, Laufzeit der Anzeigen aus Mails, Protokoll und Angaben Dritter.
     */
    public function testBeschreibtTeilweiseGeleseneMails(): void
    {
        $this->client->request('GET', '/datenschutz');
        $crawler = $this->client->getCrawler();

        $satz = 'Kann die App nur einen Teil der Stellen einer Mail lesen, speichert sie die gelesenen und hebt die Mail zusätzlich wie eine nicht erkannte Mail auf, mit Absender, Betreff und Text; einen Hinweis darauf siehst nur du, auch in der Trefferliste.';
        self::assertStringContainsString($satz, $crawler->filter('#alert-mails')->text());
        $stellen = $crawler->filter('#stellen-aus-mails')->text();
        self::assertStringContainsString($satz, $stellen);
        // „der Rest der Mail wird nicht gespeichert“ gilt nur noch für vollständig gelesene Mails
        self::assertStringContainsString('Kann sie alle Stellen einer Mail lesen, wird der Rest der Mail nicht gespeichert.', $stellen);
        self::assertSame(1, substr_count($stellen, 'Rest der Mail'));
    }

    public function testNominatimBekommtAuchDieOrteAusMails(): void
    {
        $this->client->request('GET', '/datenschutz');

        self::assertStringContainsString(
            'Der Wohnort (Ort oder PLZ) und die Orte von Stellen, auch aus selbst hinzugefügten Anzeigen und aus deinen weitergeleiteten Mails, gehen zum Geocoding an Nominatim, ohne Bezug zu deinem Konto.',
            $this->client->getCrawler()->filter('#nominatim')->text(),
        );
    }

    public function testNachDemLoeschenBleibenFirmaUndTitelAuchVonStellenAusMails(): void
    {
        $this->client->request('GET', '/datenschutz');

        self::assertStringContainsString(
            'und, wenn eine selbst hinzugefügte Anzeige oder eine Anzeige aus einer deiner Mails eine neue Stelle angelegt hat, deren Firma und Titel.',
            $this->client->getCrawler()->filter('#nach-dem-loeschen')->text(),
        );
    }

    public function testNenntDieLaufzeitDerStellenAusMails(): void
    {
        $this->client->request('GET', '/datenschutz');

        $stellen = $this->client->getCrawler()->filter('#stellen-aus-mails')->text();
        self::assertStringContainsString('Nennt 30 Tage lang keine neue Mail eine Stelle, gilt sie für dich als nicht mehr ausgeschrieben; die Anzeige bleibt gespeichert, bis dein Konto gelöscht wird.', $stellen);
        self::assertStringNotContainsString('Diese Anzeigen löscht die App mit deinem Konto', $stellen);
    }

    public function testProtokollNenntDenOrtBeiGestoerterOrtssuche(): void
    {
        $this->client->request('GET', '/datenschutz');

        self::assertStringContainsString(
            'Ins Protokoll der App kommen nur Zahlen, keine Adressen und keine Inhalte der Mails; nur wenn die Ortssuche (Nominatim) gestört ist, kann dort der Ort einer Stelle stehen, ohne Bezug zu deinem Konto.',
            $this->client->getCrawler()->filter('#alert-mails')->text(),
        );
    }

    public function testAngabenDritterInWeitergeleitetenMailsBeruhenAufBerechtigtemInteresse(): void
    {
        $this->client->request('GET', '/datenschutz');

        $text = $this->client->getCrawler()->filter('#berechtigtes-interesse')->text();
        self::assertStringContainsString('dasselbe gilt für Angaben Dritter in den Mails, die du an deine Alert-Adresse weiterleitest, etwa Namen von Recruitern, ', $text);
        self::assertStringContainsString('(Art. 6 Abs. 1 lit. f DSGVO)', $text);
    }

    /**
     * Automatische Bewerbung vorbereiten (#302): Gehaltswunsch und Startdatum, was an Anthropic geht (nur über den
     * eigenen Key, Angaben nur auf Nachfrage der Anzeige) und wie lange es gespeichert bleibt.
     */
    public function testNenntDieVorbereitungAutomatischerBewerbungen(): void
    {
        $this->client->request('GET', '/datenschutz');
        $crawler = $this->client->getCrawler();

        $absatz = $crawler->filter('#automatische-bewerbung')->text();
        foreach (['Gehaltswunsch und dein Startdatum', 'nur verschlüsselt', 'Mailtext ins Anschreiben', 'die Mängel nur verschlüsselt', 'Verschickt wird beim Vorbereiten nichts.'] as $angabe) {
            self::assertStringContainsString($angabe, $absatz);
        }
        $anthropic = $crawler->filter('#anthropic-automatische-bewerbung')->text();
        foreach (['zweiter Aufruf prüft ihn', 'Lebenslauf, deine Prioritäten', 'nie über eine KI-Freigabe des Betreibers', 'Notizen und Unterlagen gehen dabei nicht an Anthropic'] as $angabe) {
            self::assertStringContainsString($angabe, $anthropic);
        }
        // Korrektur zu #302: Gehaltswunsch und Startdatum gehen beim Schreiben immer mit, die KI entscheidet über die
        // Nachfrage; der Ansprechpartner geht mit Name und Rolle an die schreibende KI
        foreach (['auch wenn die Anzeige nicht danach fragt', 'Ob sie danach fragt, entscheidet die KI selbst', 'An die Prüfung gehen Gehaltswunsch und Startdatum, wenn die KI gemeldet hat', 'die Ansprechpartner des Treffers mit Name und Rolle', 'nicht mit E-Mail-Adresse und Telefonnummer'] as $angabe) {
            self::assertStringContainsString($angabe, $anthropic);
        }
        // Entscheidung des PO vom 30.12.2026 (Option A): Bei einem Text, den die KI nicht geschrieben hat, gehen beide
        // Angaben an die Prüfung, die selbst über die Nachfrage entscheidet
        foreach (['Bei einem Text, den die KI nicht geschrieben hat (dein eigenes oder ein von dir im Probelauf bearbeitetes Anschreiben), gehen beide an die Prüfung, auch wenn die Anzeige nicht danach fragt', 'Dann entscheidet die Prüfung selbst, ob die Anzeige danach fragt'] as $angabe) {
            self::assertStringContainsString($angabe, $anthropic);
        }
        self::assertStringNotContainsString('Startdatum nur, wenn die KI gemeldet hat', $anthropic);
        self::assertStringContainsString('oder, bei einem Text, den sie nicht geschrieben hat, die Prüfung gemeldet hat', $absatz);
        self::assertStringNotContainsString('festen Formulierungen', $anthropic);
        self::assertStringNotContainsString('Ansprechpartner, Notizen und Unterlagen gehen dabei nicht', $anthropic);
        self::assertStringContainsString('beim Vorbereiten einer Bewerbung mit Name und Rolle', $crawler->filter('#ansprechpartner')->text());
        self::assertStringContainsString('ob die Anzeige nach Gehaltswunsch und Startdatum fragt', $absatz);
        self::assertStringContainsString('bis du sie in den Einstellungen leerst oder dein Konto gelöscht wird', $crawler->filter('#speicherdauer-automatische-bewerbung')->text());

        // Vollständig über alle Abschnitte (dritte Prüfung): Rechtsgrundlage, Daten der Vorbereitung, Protokoll,
        // besondere Kategorien, Anschreiben, Tageslimit, Sitzung und keine automatisierte Entscheidung
        self::assertStringContainsString('die Vorbereitung automatischer Bewerbungen samt Gehaltswunsch und Startdatum, der vorbereiteten Bewerbung mit Betreff und Mängeln und dem Schreiben und Prüfen mit deinem eigenen API-Key', $crawler->filter('#rechtsgrundlage-vertrag')->text());
        foreach (['eine Prüfsumme des zuletzt geschriebenen Texts', 'wie oft geschrieben wurde', 'Ins Protokoll kommen dabei nur die Nummer des Treffers'] as $angabe) {
            self::assertStringContainsString($angabe, $absatz);
        }
        self::assertStringContainsString('in Gehaltswunsch und Startdatum', $crawler->filter('#besondere-kategorien')->text());
        self::assertStringContainsString('beim Vorbereiten einer Bewerbung', $crawler->filter('#besondere-kategorien')->text());
        $anschreiben = $crawler->filter('#anschreiben')->text();
        self::assertStringContainsString('oder beim Vorbereiten einer Bewerbung schreiben lässt', $anschreiben);
        self::assertStringContainsString('ein neuer Entwurf und eine Vorbereitung, die neu schreibt, verwerfen auch die vorige Fassung', $anschreiben);
        self::assertStringContainsString('das auch für das Vorbereiten automatischer Bewerbungen, die Auswahl der Bewerbungsadresse, das Lesen des Anzeigentexts und die Auswahl auf der Webseite der Firma gilt', $crawler->filter('#api-key')->text());
        self::assertStringContainsString('ohne Passwort, API-Key, Gehaltswunsch und Startdatum', $crawler->filter('#sitzung')->text());
        self::assertStringContainsString('ob eine vorbereitete Bewerbung versandfertig ist oder auf dich wartet', $crawler->filter('#keine-automatisierte-entscheidung')->text());
    }

    /**
     * Versand automatischer Bewerbungen (#303): Schalter, was in die Mail geht, was festgehalten wird, die Firma als
     * Empfängerin, die Pause nach abgelehnter Anmeldung und wie lange es gespeichert bleibt.
     */
    public function testNenntDenVersandAutomatischerBewerbungen(): void
    {
        $this->client->request('GET', '/datenschutz');
        $crawler = $this->client->getCrawler();

        $absatz = $crawler->filter('#bewerbung-versand')->text();
        foreach (['Aus (Standard), Probelauf oder Echt', 'in deinem Namen über dein eigenes Postfach', 'im Probelauf an deine eigene Adresse', 'als Standard markiert hast', 'nie doppelt', 'sofort ein zweites Mal', 'jede verschickte Mail fest, auch die aus dem Probelauf', 'die du dort geändert oder eingetragen hast', 'Empfänger, Zeitpunkt, Text', 'nur verschlüsselt', 'auf „Beworben“', 'keine Adressen, Texte oder Dokumente'] as $angabe) {
            self::assertStringContainsString($angabe, $absatz);
        }
        self::assertStringContainsString('Im Probelauf geht nichts an eine Firma.', $crawler->filter('#bewerbung-empfaenger')->text());
        self::assertStringContainsString('deine Bewerbungen samt Anhang', $crawler->filter('#eigener-mailanbieter')->text());
        self::assertStringContainsString('verschickt nichts mehr, bis du den Zugang mit einer neuen Testmail erneuerst', $crawler->filter('#postfach')->text());
        self::assertStringContainsString('den Versand deiner Bewerbungen über dein Postfach', $crawler->filter('#rechtsgrundlage-vertrag')->text());
        self::assertStringContainsString('nach dem Versand, Empfänger, Zeitpunkt, Text und Dokumentangaben jeder verschickten Mail', $crawler->filter('#speicherdauer-automatische-bewerbung')->text());
        self::assertStringContainsString('mit dem Schalter für den Versand selbst fest', $crawler->filter('#keine-automatisierte-entscheidung')->text());
    }

    /**
     * #365: Bewerbungslink von der Webseite der Firma, Adressen eines Jobportals werden ab diesem Stand nicht gespeichert
     * (der Altbestand bleibt bis zur Löschung der Anzeige, zählt aber nicht), und
     * „Übernehmen“ einer allgemeinen Adresse gilt wie eine eigene Angabe.
     */
    public function testBewerbungslinkJobportalUndUebernehmen(): void
    {
        $crawler = $this->client->request('GET', '/datenschutz');

        self::assertStringContainsString('Formular zum Bewerben als Bewerbungslink', $crawler->filter('#webseite-bewerbungslink')->text());
        $jobportal = $crawler->filter('#originalanzeige-jobportal')->text();
        self::assertStringContainsString('Adressen des Portals selbst werden bei Abrufen seit dieser Fassung der Erklärung weder an Anthropic gegeben noch gespeichert', $jobportal);
        self::assertStringContainsString('auch nicht im Text rund um andere Adressen', $jobportal);
        self::assertStringContainsString('Bei früheren Abrufen gingen sie an Anthropic', $jobportal);
        self::assertStringContainsString('bleiben verschlüsselt an der Anzeige gespeichert, bis die Anzeige gelöscht wird', $jobportal);
        self::assertStringContainsString('zählen aber nicht mehr', $jobportal);
        self::assertStringContainsString('übernimmst mit „Übernehmen“ eine allgemeine Adresse der Firma', $crawler->filter('#bewerbungsadresse')->text());
    }

    public function testStandTraegtDasDatumDerBerichtigung(): void
    {
        self::assertStringContainsString('Stand: 2. Januar 2027', $this->seitentext());
    }

    /**
     * Vorschläge zum Trennen (#234, Entscheidung 11 des PO vom 19.12.2026, Option A): welche Anzeige ein Jobsuchender
     * wann vorgeschlagen hat, wer sie sieht, wie lange sie gespeichert bleiben und was nach der Kontolöschung bleibt.
     */
    public function testNenntDieVorschlaegeZumTrennen(): void
    {
        $this->client->request('GET', '/datenschutz');
        $crawler = $this->client->getCrawler();

        $vorschlaege = $crawler->filter('#vorschlaege-zum-trennen')->text();
        foreach (['Vorschläge zum Trennen:', 'welche Anzeige', 'an welcher Stelle', 'wann du sie vorgeschlagen hast', 'ob ein Admin getrennt oder abgelehnt hat', 'nur die Admins', 'ohne deinen Namen und ohne deine E-Mail-Adresse', 'solange das Konto besteht', 'offenen Vorschläge', 'entschiedenen', 'ohne Bezug zu deinem Konto', 'Backups'] as $angabe) {
            self::assertStringContainsString($angabe, $vorschlaege);
        }
        self::assertStringContainsString('Vorschläge zum Trennen', $crawler->filter('#statusseite')->text());
        self::assertStringContainsString('Vorschläge zum Trennen', $crawler->filter('#rechtsgrundlage-vertrag')->text());
        $reste = $crawler->filter('#nach-dem-loeschen')->text();
        self::assertStringContainsString('entschiedene Vorschläge zum Trennen', $reste);
        self::assertStringContainsString('Stand: 2. Januar 2027', $this->seitentext());
    }

    /**
     * Speicherdauer (#208): Löschung beim nächsten täglichen Lauf, Drive-Papierkorb, was nach dem Löschen bleibt.
     */
    public function testSpeicherdauerNenntTaeglichenLaufPapierkorbUndReste(): void
    {
        $this->client->request('GET', '/datenschutz');
        $crawler = $this->client->getCrawler();

        self::assertStringContainsString('beim nächsten täglichen Lauf endgültig gelöscht', $crawler->filter('#loeschfrist')->text());
        $text = $this->seitentext();
        self::assertStringContainsString('Ein Konto, das nie bestätigt wird, wird beim nächsten täglichen Lauf gelöscht', $text);
        self::assertStringContainsString('In Google Drive liegen gelöschte Backups danach noch bis zu 30 Tage im Papierkorb.', $text);
        self::assertStringContainsString('auch die Bewertungen und die Quellenläufe', $text);
        $reste = $crawler->filter('#nach-dem-loeschen')->text();
        self::assertStringContainsString('der Ortstext im Ortscache', $reste);
        self::assertStringContainsString('deren Firma und Titel', $reste);
    }

    /**
     * Widerspruchsrecht als eigener Absatz und zuständige Aufsichtsbehörde (#208).
     */
    public function testNenntWiderspruchsrechtUndAufsichtsbehoerde(): void
    {
        $this->client->request('GET', '/datenschutz');
        $crawler = $this->client->getCrawler();

        $widerspruch = $crawler->filter('#widerspruch')->text();
        self::assertStringStartsWith('Widerspruchsrecht (Art. 21 DSGVO):', $widerspruch);
        self::assertStringContainsString('aus Gründen, die sich aus deiner besonderen Situation ergeben, jederzeit widersprechen', $widerspruch);
        self::assertStringContainsString('Bayerische Landesamt für Datenschutzaufsicht (BayLDA), Promenade 18, 91522 Ansbach', $crawler->filter('#aufsichtsbehoerde')->text());
    }

    /**
     * Eigenes Postfach für automatische Bewerbungen (#301, Konzept § 4.12): Zugang, Testmail, Verschlüsselung,
     * Protokoll, Mailanbieter, Kontenliste und Speicherdauer.
     */
    public function testNenntDasEigenePostfach(): void
    {
        $this->client->request('GET', '/datenschutz');
        $crawler = $this->client->getCrawler();

        $postfach = $crawler->filter('#postfach')->text();
        self::assertStringContainsString('E-Mail-Adresse, App-Passwort, Server und Port', $postfach);
        self::assertStringContainsString('nur verschlüsselt, zeigt es nie wieder an und schreibt es in kein Protokoll', $postfach);
        self::assertStringContainsString('erst, wenn eine Testmail an deine eigene Adresse rausgegangen ist', $postfach);
        self::assertStringContainsString('nur bei Servern im öffentlichen Internet', $postfach);
        self::assertStringContainsString('jederzeit löschen', $postfach);
        self::assertStringContainsString('nach deinem eigenen Vertrag mit ihm', $crawler->filter('#eigener-mailanbieter')->text());
        self::assertStringContainsString('ob und seit wann ein Admin es für das Konto freigegeben hat', $crawler->filter('#kontenliste')->text());
        self::assertStringContainsString('dein eigenes Postfach für das automatische Bewerben', $crawler->filter('#rechtsgrundlage-vertrag')->text());
        self::assertStringContainsString('bis du es in den Einstellungen löschst oder dein Konto gelöscht wird', $crawler->filter('#speicherdauer-postfach')->text());
    }

    /**
     * Berichtigung zum automatischen Bewerben und Claude-Abo, dazu Termine und Bewertungsausfall in der Tagesmail (#324).
     */
    public function testBerichtigungZumAutomatischenBewerbenUndClaudeAbo(): void
    {
        $this->client->request('GET', '/datenschutz');
        $crawler = $this->client->getCrawler();

        $anthropic = $crawler->filter('#anthropic')->text();
        self::assertStringContainsString('ohne Key, ohne KI-Freigabe und ohne Claude-Abo (siehe unten) geht nichts an Anthropic.', $anthropic);
        self::assertStringNotContainsString('ohne Key und ohne KI-Freigabe geht nichts an Anthropic', $anthropic);

        $vertrag = $crawler->filter('#rechtsgrundlage-vertrag')->text();
        self::assertStringContainsString('dem Schreiben und Prüfen mit deinem eigenen API-Key oder über dein eigenes Claude-Abo', $vertrag);
        self::assertStringContainsString('deine Anschreiben und ihre Entwürfe mit deinem eigenen API-Key oder über dein eigenes Claude-Abo', $vertrag);
        self::assertStringContainsString('dein Abo-Schlüssel', $vertrag);
        self::assertStringContainsString('deine Termine', $vertrag);
        self::assertStringContainsString('die Bewertung mit deinem eigenen API-Key sowie', $vertrag);
        self::assertStringNotContainsString('die Bewertung mit deinem eigenen API-Key oder', $vertrag);

        self::assertStringContainsString(
            'Schaltest du auf „Echt“, verschickt die App auch die noch passenden Bewerbungen aus dem Probelauf, die du danach nicht bearbeitet hast, und die bereits versandfertigen an die Firmen; wie viele es sind, zeigt sie dir vorher.',
            $crawler->filter('#bewerbung-versand')->text(),
        );
        self::assertStringContainsString(
            'Abruf und Auswahl der Adresse durch die KI geschehen auch, wenn der Versand auf „Aus“ steht.',
            $crawler->filter('#originalanzeige')->text(),
        );
        self::assertStringContainsString(
            'Es sammelt Stellenanzeigen, prüft sie gegen die Suchprofile seiner Nutzer und hilft, Anschreiben zu schreiben und den Stand der eigenen Bewerbungen festzuhalten. Für freigegebene Konten bereitet es Bewerbungen vor und verschickt sie auf Wunsch über das eigene Postfach.',
            $crawler->filter('#zweck')->text(),
        );
        self::assertStringContainsString(
            'Termine: Termine, die du an einem Treffer einträgst, mit Art, Datum und, wenn du sie angibst, Uhrzeit, Dauer, Ort oder Link und Notiz. Die App speichert sie unverschlüsselt und zeigt sie nur dir. Einen Termin löschst du selbst in der Detailansicht des Treffers; mit dem Treffer und mit dem Konto werden seine Termine gelöscht. In den Backups bleiben sie, bis diese rotiert sind (Abschnitt 7).',
            $crawler->filter('#termine')->text(),
        );

        $tagesmail = $crawler->filter('#tagesmail')->text();
        self::assertStringContainsString('Warten Treffer seit mehr als 24 Stunden auf ihre KI-Bewertung, steht darin auch, wie viele es sind und warum.', $tagesmail);
        self::assertStringContainsString('noch Neues zum automatischen Bewerben noch einen Hinweis auf eine ausgefallene KI-Bewertung', $tagesmail);

        self::assertStringContainsString(
            'Anthropic speichert auch den Verlauf der geplanten Aufgabe mit diesen Daten, nach eigenen Angaben 30 Tage oder, wenn du in deinem Claude-Konto die Nutzung zum Training erlaubst, 5 Jahre (Stand Dezember 2026). Einzelne Verläufe kannst du in deinem Claude-Konto löschen.',
            $crawler->filter('#anthropic-claude-abo')->text(),
        );
    }

    /**
     * Ältere Treffer beim automatischen Bewerben (#325): nicht mehr nur „neue Treffer ab deiner Schwelle“.
     */
    public function testAeltereTrefferBeimAutomatischenBewerben(): void
    {
        $this->client->request('GET', '/datenschutz');
        $crawler = $this->client->getCrawler();

        $vorbereiten = $crawler->filter('#automatische-bewerbung')->text();
        self::assertStringContainsString('(Treffer bei „Neu“ und „Gemerkt“ ab deiner Schwelle, ältere von vor dem Einschalten erst, wenn sie eine Bewerbungsadresse haben, und Treffer, bei denen du „Bewerben“ tippst)', $vorbereiten);
        // #344: die neuen Zeitpunkte am Treffer
        self::assertStringContainsString('wann du „Bewerben“ getippt hast, wann du eine automatische Bewerbung mit „Stoppen“ oder „Verwerfen“ angehalten hast und wann du bestätigt hast, dich trotz einer früheren Bewerbung an dieselbe Firma in den letzten 90 Tagen zu bewerben', $vorbereiten);
        self::assertStringNotContainsString('neue Treffer ab deiner Schwelle', $vorbereiten);

        $originalanzeige = $crawler->filter('#originalanzeige')->text();
        self::assertStringContainsString('(nur bei Konten mit Freigabe; Treffer bei „Neu“ und „Gemerkt“ ab deiner Schwelle, auch ältere, und Treffer, bei denen du „Bewerben“ getippt hast)', $originalanzeige);
        self::assertStringNotContainsString('neue Treffer ab deiner Schwelle', $originalanzeige);
    }
}
