<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Jobsuchender;
use App\Message\BestaetigungsmailSenden;
use App\Repository\JobsuchenderRepository;
use App\Repository\KontoLinkRepository;
use App\Service\Registrierung;
use App\Tests\AsyncNachrichten;
use App\Tests\BestaetigungsmailsVerschicken;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use PHPUnit\Framework\Attributes\After;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Mailer\Messenger\SendEmailMessage;
use Symfony\Component\Mime\Email;

final class RegistrierungControllerTest extends WebTestCase
{
    use TestzustandZuruecksetzen;
    use BestaetigungsmailsVerschicken;
    use JobsuchendeAnlegen;
    use AsyncNachrichten;
    use ClockSensitiveTrait;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    private function registrieren(string $email, string $passwort, ?string $wiederholung = null, ?string $setupToken = null): void
    {
        $this->client->request('GET', '/registrieren');
        $felder = [
            'registrierung[email]' => $email,
            'registrierung[passwort][first]' => $passwort,
            'registrierung[passwort][second]' => $wiederholung ?? $passwort,
        ];
        if (null !== $setupToken) {
            $felder['registrierung[setupToken]'] = $setupToken;
        }
        $this->client->submitForm('Registrieren', $felder);
    }

    /**
     * Setzt REGISTRIERUNG_SETUP_TOKEN wie in .env.local. Der Container liest die Variable erst,
     * wenn die Registrierung gebraucht wird, also beim nächsten Request.
     */
    private function setupTokenKonfigurieren(string $token): void
    {
        $_ENV['REGISTRIERUNG_SETUP_TOKEN'] = $token;
        $_SERVER['REGISTRIERUNG_SETUP_TOKEN'] = $token;
    }

    private function anmelden(string $email, string $passwort): void
    {
        $this->client->request('GET', '/anmelden');
        $this->client->submitForm('Anmelden', ['email' => $email, 'passwort' => $passwort]);
    }

    private function adminUndOffeneRegistrierung(): Jobsuchender
    {
        $admin = $this->jobsuchendenAnlegen('admin@example.org', istAdmin: true);
        self::getContainer()->get(Registrierung::class)->oeffnen();

        return $admin;
    }

    /**
     * Pfad des Bestätigungslinks aus der Mail der letzten Anfrage.
     */
    private function linkAusMail(): string
    {
        $this->bestaetigungsmailsVerschicken();
        $mail = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $mail);
        if (1 !== preg_match('#http://localhost:8080(/registrieren/bestaetigen/[A-Za-z0-9_-]+)#', (string) $mail->getTextBody(), $treffer)) {
            self::fail('Kein Bestätigungslink in der Mail.');
        }

        return $treffer[1];
    }

    #[After]
    protected function setupTokenZuruecksetzen(): void
    {
        $this->setupTokenKonfigurieren('');
    }

    /** Das erste Konto der Instanz gilt ohne Bestätigungsmail als bestätigt (ADR 0007) und ist gleich angemeldet. */
    public function testErsteRegistrierungMeldetAnMachtZumAdminUndIstOhneMailBestaetigt(): void
    {
        $this->registrieren('erste@example.org', self::TEST_PASSWORT);

        self::assertResponseRedirects('/');
        $this->assertBestaetigungsmails(0);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.nutzer', 'erste@example.org');

        $jobsuchender = self::getContainer()->get(JobsuchenderRepository::class)->findeMitEmail('erste@example.org');
        self::assertNotNull($jobsuchender);
        self::assertTrue($jobsuchender->istAdmin());
        self::assertTrue($jobsuchender->istBestaetigt());
        self::assertNotSame(self::TEST_PASSWORT, $jobsuchender->getPassword());
        self::assertFalse(self::getContainer()->get(Registrierung::class)->istOffen());
        self::assertSame(0, self::getContainer()->get(KontoLinkRepository::class)->count());

        // Auch die Anmeldung mit dem Passwort geht sofort.
        $this->client->submitForm('Abmelden');
        $this->anmelden('erste@example.org', self::TEST_PASSWORT);
        self::assertResponseRedirects('/');
    }

    public function testNachDerRegistrierungIstManNichtAngemeldetUndBekommtEineMailMitBestaetigungslink(): void
    {
        $this->adminUndOffeneRegistrierung();

        $this->registrieren('Neu@Example.org', self::TEST_PASSWORT);

        self::assertResponseRedirects('/registrieren/gesendet');
        $this->assertBestaetigungsmails(1);
        $mail = self::getMailerMessage();
        self::assertNotNull($mail);
        self::assertEmailAddressContains($mail, 'To', 'neu@example.org');
        self::assertEmailTextBodyContains($mail, 'http://localhost:8080/registrieren/bestaetigen/');
        self::assertEmailTextBodyContains($mail, '48 Stunden');

        $neu = self::getContainer()->get(JobsuchenderRepository::class)->findeMitEmail('neu@example.org');
        self::assertNotNull($neu);
        self::assertFalse($neu->istBestaetigt());
        self::assertFalse($neu->istAdmin());

        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h2', 'Bitte E-Mail-Adresse bestätigen');
        self::assertSelectorNotExists('.nutzer');

        $this->client->request('GET', '/');
        self::assertResponseRedirects('/anmelden');
    }

    /**
     * Mails gehen über den Worker: Die Anfrage legt nur den Auftrag mit der ID des Links in den Transport `async`.
     * Token und Mail entstehen erst im Worker, die fertige Mail liegt nie im Transport.
     */
    public function testBestaetigungsmailGehtAlsMessageAnDenWorkerMitAbsenderAusDerKonfiguration(): void
    {
        $this->adminUndOffeneRegistrierung();

        $this->registrieren('neu@example.org', self::TEST_PASSWORT);

        $nachrichten = $this->asyncNachrichten(BestaetigungsmailSenden::class);
        self::assertCount(1, $nachrichten);
        $links = self::getContainer()->get(KontoLinkRepository::class)->findAll();
        self::assertCount(1, $links);
        self::assertSame($links[0]->getId(), $nachrichten[0]->kontoLinkId);
        self::assertCount(0, $this->asyncNachrichten(SendEmailMessage::class));
        self::assertEmailCount(0);

        $this->assertBestaetigungsmails(1);
        self::assertCount(0, $this->asyncNachrichten(SendEmailMessage::class));
        $mail = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $mail);
        self::assertSame('neu@example.org', $mail->getTo()[0]->getAddress());
        // MAILER_ABSENDER aus .env
        self::assertSame('jobfinder@example.org', $mail->getFrom()[0]->getAddress());
        self::assertSame('Jobfinder', $mail->getFrom()[0]->getName());
    }

    /**
     * Der Link aus der Mail zeigt nur die Seite mit dem Knopf (PO 12.12.2026); erst der Knopf löst ihn ein.
     */
    private function knopfDruecken(string $link): void
    {
        $this->client->request('GET', $link);
        self::assertResponseIsSuccessful();
        $this->client->submitForm('E-Mail-Adresse bestätigen');
    }

    public function testKlickAufDenBestaetigungslinkBestaetigtUndDanachGehtDieAnmeldung(): void
    {
        $this->adminUndOffeneRegistrierung();
        $this->registrieren('neu@example.org', self::TEST_PASSWORT);
        $link = $this->linkAusMail();

        $this->client->request('GET', $link);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h2', 'E-Mail-Adresse bestätigen');
        self::assertSelectorExists(\sprintf('form[method="post"][action="%s"] input[name="_token"]', $link));
        self::assertSelectorNotExists('.nutzer');

        $this->client->submitForm('E-Mail-Adresse bestätigen');

        self::assertResponseRedirects('/anmelden');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.erfolg', 'Deine E-Mail-Adresse ist bestätigt.');
        self::assertSelectorNotExists('.nutzer');
        $neu = self::getContainer()->get(JobsuchenderRepository::class)->findeMitEmail('neu@example.org');
        self::assertTrue($neu?->istBestaetigt());

        $this->anmelden('neu@example.org', self::TEST_PASSWORT);
        self::assertResponseRedirects('/');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.nutzer', 'neu@example.org');
    }

    /**
     * Postfächer lassen Links in Mails von Scannern vorab öffnen: Der Abruf allein darf nichts bestätigen
     * (PO 12.12.2026), sonst wäre ein Konto ohne Klick des Inhabers aktiv, mit dem Passwort eines Fremden.
     */
    public function testAbrufDesBestaetigungslinksAlleinBestaetigtNichts(): void
    {
        $this->adminUndOffeneRegistrierung();
        $this->registrieren('neu@example.org', self::TEST_PASSWORT);
        $link = $this->linkAusMail();

        // Ein Scanner ruft den Link ab, auch mehrfach und ohne Cookies.
        $this->client->request('GET', $link);
        self::assertResponseIsSuccessful();
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', $link);
        self::assertResponseIsSuccessful();

        $jobsuchende = self::getContainer()->get(JobsuchenderRepository::class);
        $neu = $jobsuchende->findeMitEmail('neu@example.org');
        self::assertNotNull($neu);
        self::assertFalse($neu->istBestaetigt());
        self::assertSame('', $neu->getPassword(), 'Das Passwort gilt erst mit dem Knopf.');
        self::assertNull(self::getContainer()->get(KontoLinkRepository::class)->findAll()[0]->getEingeloestAm());

        $this->anmelden('neu@example.org', self::TEST_PASSWORT);
        self::assertResponseRedirects('/anmelden');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.fehler', 'Dein Konto ist noch nicht bestätigt.');

        // Der Link ist danach nicht verbraucht: Der Inhaber kann noch bestätigen.
        $this->knopfDruecken($link);
        self::assertResponseRedirects('/anmelden');
        self::getContainer()->get('doctrine')->getManager()->clear();
        self::assertTrue(self::getContainer()->get(JobsuchenderRepository::class)->findeMitEmail('neu@example.org')?->istBestaetigt());
    }

    public function testBestaetigenBrauchtCsrfToken(): void
    {
        $this->adminUndOffeneRegistrierung();
        $this->registrieren('neu@example.org', self::TEST_PASSWORT);
        $link = $this->linkAusMail();

        $this->client->request('POST', $link);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', $link, ['_token' => 'falsch']);
        self::assertResponseStatusCodeSame(403);

        self::assertFalse(self::getContainer()->get(JobsuchenderRepository::class)->findeMitEmail('neu@example.org')?->istBestaetigt());
    }

    public function testBestaetigungslinkIstNurEinmalNutzbar(): void
    {
        $this->adminUndOffeneRegistrierung();
        $this->registrieren('neu@example.org', self::TEST_PASSWORT);
        $link = $this->linkAusMail();

        // Die Seite ist zweimal offen (z. B. in zwei Tabs), der Knopf wirkt nur einmal.
        $formular = $this->client->request('GET', $link)->selectButton('E-Mail-Adresse bestätigen')->form();
        $this->client->submit($formular);
        self::assertResponseRedirects('/anmelden');

        $this->client->submit($formular);
        self::assertResponseStatusCodeSame(410);
        self::assertSelectorTextContains('h2', 'Dieser Link gilt nicht mehr');

        $this->client->request('GET', $link);
        self::assertResponseStatusCodeSame(410);
        self::assertSelectorTextContains('h2', 'Dieser Link gilt nicht mehr');
        self::assertSelectorNotExists('form');
    }

    public function testBestaetigungslinkGiltNach48StundenNichtMehr(): void
    {
        self::mockTime('2026-12-12 10:00:00');
        $this->adminUndOffeneRegistrierung();
        $this->registrieren('neu@example.org', self::TEST_PASSWORT);
        $link = $this->linkAusMail();
        $formular = $this->client->request('GET', $link)->selectButton('E-Mail-Adresse bestätigen')->form();

        self::mockTime('2026-12-14 10:00:01');
        $this->client->request('GET', $link);

        self::assertResponseStatusCodeSame(410);
        self::assertSelectorTextContains('.hinweis.fehler', 'abgelaufen');
        self::assertSelectorNotExists('form');

        // Auch der Knopf einer Seite, die vor Ablauf geöffnet wurde, bestätigt danach nichts mehr.
        $this->client->submit($formular);
        self::assertResponseStatusCodeSame(410);
        self::assertFalse(self::getContainer()->get(JobsuchenderRepository::class)->findeMitEmail('neu@example.org')?->istBestaetigt());
    }

    public function testUnbekannterBestaetigungslinkBestaetigtNichts(): void
    {
        $this->client->request('GET', '/registrieren/bestaetigen/gibt-es-nicht');

        self::assertResponseStatusCodeSame(410);
        self::assertSelectorNotExists('form');
    }

    public function testErneuteRegistrierungMitUnbestaetigterAdresseSchicktEineNeueMail(): void
    {
        $this->adminUndOffeneRegistrierung();
        $this->registrieren('neu@example.org', 'passwort-der-ersten-registrierung');
        $ersterLink = $this->linkAusMail();

        $this->registrieren('Neu@Example.org', 'passwort-der-zweiten-registrierung');

        self::assertResponseRedirects('/registrieren/gesendet');
        $this->assertBestaetigungsmails(1);
        $zweiterLink = $this->linkAusMail();
        self::assertNotSame($ersterLink, $zweiterLink);
        self::assertSame(2, self::getContainer()->get(JobsuchenderRepository::class)->count());

        // Der ältere Link gilt nicht mehr; es gilt das Passwort der Registrierung, deren Link geklickt wird (B3).
        $this->client->request('GET', $ersterLink);
        self::assertResponseStatusCodeSame(410);
        $this->knopfDruecken($zweiterLink);
        self::assertResponseRedirects('/anmelden');

        $this->anmelden('neu@example.org', 'passwort-der-ersten-registrierung');
        self::assertResponseRedirects('/anmelden');
        $this->anmelden('neu@example.org', 'passwort-der-zweiten-registrierung');
        self::assertResponseRedirects('/');
    }

    /** Die Antwort verrät nicht, dass es zu der Adresse schon ein bestätigtes Konto gibt. */
    public function testBestaetigteAdresseErgibtDieselbeAntwortWieEineNeue(): void
    {
        $admin = $this->adminUndOffeneRegistrierung();
        $hashVorher = $admin->getPassword();

        $this->registrieren('ganz-neu@example.org', self::TEST_PASSWORT);
        $statusNeu = $this->client->getResponse()->getStatusCode();
        $zielNeu = $this->client->getResponse()->headers->get('Location');
        $this->assertBestaetigungsmails(1);
        $seiteNeu = $this->client->followRedirect()->filter('main')->html();

        $this->registrieren('Admin@Example.org', 'ein-ganz-anderes-passwort');
        self::assertSame($statusNeu, $this->client->getResponse()->getStatusCode());
        self::assertSame($zielNeu, $this->client->getResponse()->headers->get('Location'));
        $this->assertBestaetigungsmails(0);
        self::assertSame($seiteNeu, $this->client->followRedirect()->filter('main')->html());
        self::assertSelectorTextNotContains('main', 'admin@example.org');

        // Am bestätigten Konto ändert sich nichts.
        $gespeichert = self::getContainer()->get(JobsuchenderRepository::class)->findeMitEmail('admin@example.org');
        self::assertSame($hashVorher, $gespeichert?->getPassword());
        self::assertSame(2, self::getContainer()->get(JobsuchenderRepository::class)->count());
        self::assertSame(1, self::getContainer()->get(KontoLinkRepository::class)->count());
    }

    public function testRegistrierungenWerdenJeIpGedrosselt(): void
    {
        $this->adminUndOffeneRegistrierung();

        for ($nummer = 1; $nummer <= 5; ++$nummer) {
            $this->registrieren(\sprintf('neu-%d@example.org', $nummer), self::TEST_PASSWORT);
            self::assertResponseRedirects('/registrieren/gesendet');
            $this->assertBestaetigungsmails(1);
        }

        // Die sechste Registrierung innerhalb der Stunde wird abgewiesen: kein Konto, keine Mail.
        $this->registrieren('neu-6@example.org', self::TEST_PASSWORT);

        self::assertResponseStatusCodeSame(429);
        self::assertSelectorTextContains('form', 'Zu viele Registrierungen');
        $this->assertBestaetigungsmails(0);
        self::assertNull(self::getContainer()->get(JobsuchenderRepository::class)->findeMitEmail('neu-6@example.org'));

        // Eine andere IP ist nicht betroffen.
        $this->client->setServerParameter('REMOTE_ADDR', '192.0.2.7');
        $this->registrieren('neu-6@example.org', self::TEST_PASSWORT);

        self::assertResponseRedirects('/registrieren/gesendet');
        $this->assertBestaetigungsmails(1);
    }

    /** Ungültige Eingaben lösen keine Mail aus und zählen deshalb nicht für die Drossel. */
    public function testAbgelehnteEingabenZaehlenNichtFuerDieDrossel(): void
    {
        $this->adminUndOffeneRegistrierung();

        for ($nummer = 1; $nummer <= 6; ++$nummer) {
            $this->registrieren('neu@example.org', 'zu-kurz');
            self::assertResponseStatusCodeSame(422);
        }

        $this->registrieren('neu@example.org', self::TEST_PASSWORT);
        self::assertResponseRedirects('/registrieren/gesendet');
    }

    public function testZuKurzesPasswortWirdAbgelehnt(): void
    {
        $this->registrieren('erste@example.org', 'zu-kurz');

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form', 'mindestens 12 Zeichen');
        self::assertSame(0, self::getContainer()->get(JobsuchenderRepository::class)->count());
    }

    public function testAbweichendeWiederholungWirdAbgelehnt(): void
    {
        $this->registrieren('erste@example.org', self::TEST_PASSWORT, 'ein-anderes-passwort');

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form', 'Die Passwörter stimmen nicht überein.');
    }

    public function testGeschlosseneRegistrierungZeigtNurEinenHinweis(): void
    {
        self::getContainer()->get(Registrierung::class)->schliessen();

        $crawler = $this->client->request('GET', '/registrieren');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h2', 'Registrierung geschlossen');
        self::assertCount(0, $crawler->filter('form[name="registrierung"]'));
    }

    public function testGeschlosseneRegistrierungNimmtKeinAbsendenAn(): void
    {
        $this->client->request('GET', '/registrieren');
        $formular = $this->client->getCrawler()->selectButton('Registrieren')->form([
            'registrierung[email]' => 'jemand@example.org',
            'registrierung[passwort][first]' => self::TEST_PASSWORT,
            'registrierung[passwort][second]' => self::TEST_PASSWORT,
        ]);

        // Zwischen Laden und Absenden wird die Registrierung geschlossen.
        self::getContainer()->get(Registrierung::class)->schliessen();
        $this->client->submit($formular);

        self::assertSelectorTextContains('h2', 'Registrierung geschlossen');
        self::assertSame(0, self::getContainer()->get(JobsuchenderRepository::class)->count());
    }

    public function testOhneSetupTokenGibtEsKeinFeld(): void
    {
        $crawler = $this->client->request('GET', '/registrieren');

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('input[name="registrierung[setupToken]"]'));
    }

    public function testMitSetupTokenZeigtDieErsteRegistrierungDasFeld(): void
    {
        $this->setupTokenKonfigurieren('geheimes-setup-token');

        $crawler = $this->client->request('GET', '/registrieren');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('input[type="password"][name="registrierung[setupToken]"]'));
        self::assertSelectorTextContains('form', 'Setup-Token');
    }

    public function testErsteRegistrierungOhneSetupTokenWirdAbgelehnt(): void
    {
        $this->setupTokenKonfigurieren('geheimes-setup-token');

        $this->registrieren('erste@example.org', self::TEST_PASSWORT, setupToken: '');

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form', 'Bitte das Setup-Token angeben.');
        self::assertSame(0, self::getContainer()->get(JobsuchenderRepository::class)->count());
    }

    public function testErsteRegistrierungMitFalschemSetupTokenWirdAbgelehnt(): void
    {
        $this->setupTokenKonfigurieren('geheimes-setup-token');

        $this->registrieren('erste@example.org', self::TEST_PASSWORT, setupToken: 'falsches-setup-token');

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form', 'Das Setup-Token stimmt nicht.');
        self::assertSame(0, self::getContainer()->get(JobsuchenderRepository::class)->count());
        self::assertTrue(self::getContainer()->get(Registrierung::class)->istOffen());
    }

    public function testErsteRegistrierungMitRichtigemSetupTokenWirdAdmin(): void
    {
        $this->setupTokenKonfigurieren('geheimes-setup-token');

        $this->registrieren('erste@example.org', self::TEST_PASSWORT, setupToken: 'geheimes-setup-token');

        self::assertResponseRedirects('/');
        $this->assertBestaetigungsmails(0);
        $jobsuchender = self::getContainer()->get(JobsuchenderRepository::class)->findeMitEmail('erste@example.org');
        self::assertNotNull($jobsuchender);
        self::assertTrue($jobsuchender->istAdmin());
        self::assertTrue($jobsuchender->istBestaetigt());
        self::assertFalse(self::getContainer()->get(Registrierung::class)->istOffen());
    }

    public function testAbDemZweitenNutzerGibtEsKeinFeldUndEsGiltDerAdminSchalter(): void
    {
        $this->setupTokenKonfigurieren('geheimes-setup-token');
        $this->jobsuchendenAnlegen('erste@example.org', istAdmin: true);
        self::getContainer()->get(Registrierung::class)->oeffnen();

        $crawler = $this->client->request('GET', '/registrieren');
        self::assertCount(0, $crawler->filter('input[name="registrierung[setupToken]"]'));

        $this->registrieren('zweite@example.org', self::TEST_PASSWORT);

        self::assertResponseRedirects('/registrieren/gesendet');
        $zweiter = self::getContainer()->get(JobsuchenderRepository::class)->findeMitEmail('zweite@example.org');
        self::assertNotNull($zweiter);
        self::assertFalse($zweiter->istAdmin());
        self::assertFalse($zweiter->istBestaetigt());
    }

    /** Der Admin-Schalter gilt weiter: Zwischen Laden und Absenden geschlossen, entsteht kein Konto und keine Mail. */
    public function testAdminSchalterGiltAuchMitBestaetigungsmail(): void
    {
        $this->adminUndOffeneRegistrierung();
        $this->client->request('GET', '/registrieren');
        $formular = $this->client->getCrawler()->selectButton('Registrieren')->form([
            'registrierung[email]' => 'jemand@example.org',
            'registrierung[passwort][first]' => self::TEST_PASSWORT,
            'registrierung[passwort][second]' => self::TEST_PASSWORT,
        ]);

        self::getContainer()->get(Registrierung::class)->schliessen();
        $this->client->submit($formular);

        self::assertSelectorTextContains('h2', 'Registrierung geschlossen');
        $this->assertBestaetigungsmails(0);
        self::assertSame(1, self::getContainer()->get(JobsuchenderRepository::class)->count());
    }

    public function testAbDemZweitenNutzerZeigtGeschlosseneRegistrierungNurDenHinweis(): void
    {
        $this->setupTokenKonfigurieren('geheimes-setup-token');
        $this->jobsuchendenAnlegen('erste@example.org', istAdmin: true);
        self::getContainer()->get(Registrierung::class)->schliessen();

        $this->client->request('GET', '/registrieren');

        self::assertSelectorTextContains('h2', 'Registrierung geschlossen');
    }

    public function testFehlversucheMitSetupTokenWerdenJeIpGedrosselt(): void
    {
        $this->setupTokenKonfigurieren('geheimes-setup-token');

        for ($versuch = 1; $versuch <= 5; ++$versuch) {
            $this->registrieren('erste@example.org', self::TEST_PASSWORT, setupToken: 'falsch-'.$versuch);
            self::assertResponseStatusCodeSame(422);
            self::assertSelectorTextContains('form', 'Das Setup-Token stimmt nicht.');
        }

        // Der sechste Versuch innerhalb der Minute wird abgewiesen, auch mit richtigem Token.
        $this->registrieren('erste@example.org', self::TEST_PASSWORT, setupToken: 'geheimes-setup-token');

        self::assertResponseStatusCodeSame(429);
        self::assertSelectorTextContains('form', 'Zu viele Fehlversuche');
        self::assertSame(0, self::getContainer()->get(JobsuchenderRepository::class)->count());

        // Eine andere IP ist nicht betroffen.
        $this->client->setServerParameter('REMOTE_ADDR', '192.0.2.7');
        $this->registrieren('erste@example.org', self::TEST_PASSWORT, setupToken: 'geheimes-setup-token');

        self::assertResponseRedirects('/');
        self::assertSame(1, self::getContainer()->get(JobsuchenderRepository::class)->count());
    }
}
