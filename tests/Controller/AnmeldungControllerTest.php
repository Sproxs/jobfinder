<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Repository\JobsuchenderRepository;
use App\Service\Registrierung;
use App\Tests\BestaetigungsmailsVerschicken;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Mime\Email;

final class AnmeldungControllerTest extends WebTestCase
{
    use TestzustandZuruecksetzen;
    use BestaetigungsmailsVerschicken;
    use JobsuchendeAnlegen;
    use ClockSensitiveTrait;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    private function anmelden(string $email, string $passwort): void
    {
        $this->client->request('GET', '/anmelden');
        $this->client->submitForm('Anmelden', ['email' => $email, 'passwort' => $passwort]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function geschuetzteSeiten(): iterable
    {
        yield 'Startseite' => ['/'];
        yield 'Einstellungen' => ['/einstellungen'];
    }

    #[DataProvider('geschuetzteSeiten')]
    public function testOhneAnmeldungGehtEsZurAnmeldung(string $pfad): void
    {
        $this->client->request('GET', $pfad);

        self::assertResponseRedirects('/anmelden');
    }

    public function testAnmeldenUndAbmelden(): void
    {
        $this->jobsuchendenAnlegen('nutzer@example.org');

        $this->anmelden('Nutzer@Example.org', self::TEST_PASSWORT);
        self::assertResponseRedirects('/');
        $this->client->followRedirect();
        self::assertSelectorTextContains('h1', 'Treffer');
        self::assertSelectorTextContains('.nutzer', 'nutzer@example.org');

        $this->client->submitForm('Abmelden');
        self::assertResponseRedirects('/anmelden');

        $this->client->request('GET', '/');
        self::assertResponseRedirects('/anmelden');
    }

    public function testFalschesPasswortMeldetNichtAn(): void
    {
        $this->jobsuchendenAnlegen('nutzer@example.org');

        $this->anmelden('nutzer@example.org', 'ein-falsches-passwort');
        self::assertResponseRedirects('/anmelden');
        $this->client->followRedirect();

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('.hinweis.fehler');
        self::assertInputValueSame('email', 'nutzer@example.org');
    }

    public function testNachFuenfFehlversuchenWirdGedrosselt(): void
    {
        $this->jobsuchendenAnlegen('gedrosselt@example.org');

        for ($versuch = 1; $versuch <= 5; ++$versuch) {
            $this->anmelden('gedrosselt@example.org', 'ein-falsches-passwort');
        }

        // Auch das richtige Passwort hilft jetzt nicht mehr.
        $this->anmelden('gedrosselt@example.org', self::TEST_PASSWORT);
        $this->client->followRedirect();

        self::assertSelectorTextContains('.hinweis.fehler', 'Zu viele fehlgeschlagene Anmeldeversuche');
    }

    /**
     * Legt ein unbestätigtes Konto über die Registrierung an und liefert den Pfad des Bestätigungslinks.
     */
    private function unbestaetigtRegistrieren(string $email, string $passwort = self::TEST_PASSWORT): string
    {
        if (0 === self::getContainer()->get(JobsuchenderRepository::class)->count()) {
            $this->jobsuchendenAnlegen('admin@example.org', istAdmin: true);
        }
        self::getContainer()->get(Registrierung::class)->oeffnen();
        self::getContainer()->get(Registrierung::class)->registrieren($email, $passwort);

        return $this->linkAusMail();
    }

    private function linkAusMail(): string
    {
        $this->bestaetigungsmailsVerschicken();
        $mails = self::getMailerMessages();
        $mail = end($mails);
        self::assertInstanceOf(Email::class, $mail);
        if (1 !== preg_match('#http://localhost:8080(/registrieren/bestaetigen/[A-Za-z0-9_-]+)#', (string) $mail->getTextBody(), $treffer)) {
            self::fail('Kein Bestätigungslink in der Mail.');
        }

        return $treffer[1];
    }

    public function testAnmeldenMitUnbestaetigtemKontoGehtNichtUndZeigtHinweisMitErneutSenden(): void
    {
        $this->unbestaetigtRegistrieren('neu@example.org');

        $this->anmelden('Neu@Example.org', self::TEST_PASSWORT);

        self::assertResponseRedirects('/anmelden');
        $this->client->followRedirect();
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.hinweis.fehler', 'Dein Konto ist noch nicht bestätigt.');
        self::assertSelectorExists('form[action="/registrieren/erneut-senden"] button');
        self::assertSelectorTextContains('form[action="/registrieren/erneut-senden"]', 'Mail erneut senden');
        self::assertSelectorNotExists('.nutzer');

        $this->client->request('GET', '/');
        self::assertResponseRedirects('/anmelden');
    }

    /** B3: Der Hinweis erscheint nur nach richtigem Passwort, sonst wie bei falschen Zugangsdaten. */
    public function testUnbestaetigtesKontoMitFalschemPasswortSiehtAusWieFalscheZugangsdaten(): void
    {
        $this->unbestaetigtRegistrieren('neu@example.org');

        $this->anmelden('gibt-es-nicht@example.org', 'ein-falsches-passwort');
        $unbekannt = $this->client->followRedirect()->filter('.hinweis.fehler')->text();

        $this->anmelden('neu@example.org', 'ein-falsches-passwort');
        $this->client->followRedirect();

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextSame('.hinweis.fehler', $unbekannt);
        self::assertSelectorTextNotContains('main', 'bestätigt');
        self::assertSelectorNotExists('form[action="/registrieren/erneut-senden"]');

        // Ohne den Hinweis gibt es auch kein erneutes Senden.
        $this->erneutSendenOhneFormular();
        self::assertResponseRedirects('/anmelden');
        $this->assertBestaetigungsmails(0);
    }

    public function testMailErneutSendenSchicktEinenNeuenLinkUndMachtDenAltenUngueltig(): void
    {
        $alterLink = $this->unbestaetigtRegistrieren('neu@example.org');
        $this->anmelden('neu@example.org', self::TEST_PASSWORT);
        $this->client->followRedirect();

        $this->client->submitForm('Mail erneut senden');

        self::assertResponseRedirects('/anmelden');
        $this->assertBestaetigungsmails(1);
        $mail = self::getMailerMessage();
        self::assertNotNull($mail);
        self::assertEmailAddressContains($mail, 'To', 'neu@example.org');
        $neuerLink = $this->linkAusMail();
        self::assertNotSame($alterLink, $neuerLink);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.erfolg', 'erneut gesendet');

        $this->client->request('GET', $alterLink);
        self::assertResponseStatusCodeSame(410);
        $this->client->request('GET', $neuerLink);
        $this->client->submitForm('E-Mail-Adresse bestätigen');
        self::assertResponseRedirects('/anmelden');

        // Es gilt weiter das Passwort der Registrierung.
        $this->anmelden('neu@example.org', self::TEST_PASSWORT);
        self::assertResponseRedirects('/');
    }

    public function testMailErneutSendenIstGedrosselt(): void
    {
        $this->unbestaetigtRegistrieren('neu@example.org');

        for ($nummer = 1; $nummer <= 3; ++$nummer) {
            $this->anmelden('neu@example.org', self::TEST_PASSWORT);
            $this->client->followRedirect();
            $this->client->submitForm('Mail erneut senden');
            self::assertResponseRedirects('/anmelden');
            $this->assertBestaetigungsmails(1);
        }

        // Das vierte Mal innerhalb der Stunde: keine Mail mehr.
        $this->anmelden('neu@example.org', self::TEST_PASSWORT);
        $this->client->followRedirect();
        $this->client->submitForm('Mail erneut senden');

        self::assertResponseStatusCodeSame(429);
        self::assertSelectorTextContains('.hinweis.fehler', 'Zu viele Mails');
        $this->assertBestaetigungsmails(0);
    }

    /** Ist das Konto inzwischen bestätigt, schickt „Mail erneut senden“ nichts mehr. */
    public function testMailErneutSendenNachDerBestaetigungSchicktNichts(): void
    {
        $link = $this->unbestaetigtRegistrieren('neu@example.org');
        $this->anmelden('neu@example.org', self::TEST_PASSWORT);
        $crawler = $this->client->followRedirect();
        $formular = $crawler->selectButton('Mail erneut senden')->form();
        $this->client->request('GET', $link);
        $this->client->submitForm('E-Mail-Adresse bestätigen');

        $this->client->submit($formular);

        self::assertResponseRedirects('/anmelden');
        $this->assertBestaetigungsmails(0);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.fehler', 'Es wurde keine Mail gesendet');
    }

    public function testMailErneutSendenBrauchtCsrfToken(): void
    {
        $this->unbestaetigtRegistrieren('neu@example.org');
        $this->anmelden('neu@example.org', self::TEST_PASSWORT);
        $this->client->followRedirect();

        $this->client->request('POST', '/registrieren/erneut-senden', ['_token' => 'falsch']);

        self::assertResponseStatusCodeSame(403);
        $this->assertBestaetigungsmails(0);
    }

    public function testNachDerBestaetigungGehtDieAnmeldungOhneHinweis(): void
    {
        $link = $this->unbestaetigtRegistrieren('neu@example.org');
        $this->client->request('GET', $link);
        $this->client->submitForm('E-Mail-Adresse bestätigen');
        self::assertResponseRedirects('/anmelden');

        $this->anmelden('neu@example.org', self::TEST_PASSWORT);

        self::assertResponseRedirects('/');
    }

    /** Ist der Link abgelaufen, gibt es kein „richtiges“ Passwort mehr; weiter geht es nur mit einer neuen Registrierung. */
    public function testUnbestaetigtesKontoOhneGueltigenLinkKannSichNichtAnmelden(): void
    {
        self::mockTime('2026-12-12 10:00:00');
        $this->unbestaetigtRegistrieren('neu@example.org');

        self::mockTime('2026-12-14 10:00:01');
        $this->anmelden('neu@example.org', self::TEST_PASSWORT);
        $this->client->followRedirect();

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorNotExists('form[action="/registrieren/erneut-senden"]');
        self::assertSelectorTextNotContains('main', 'bestätigt');
    }

    /**
     * Schickt „Mail erneut senden“ mit gültigem CSRF-Token ab, ohne dass die Anmeldeseite das Formular zeigt.
     */
    private function erneutSendenOhneFormular(): void
    {
        $session = $this->client->getRequest()->getSession();
        $session->set('_csrf/bestaetigung_erneut_senden', 'token-aus-dem-test');
        $session->save();
        $this->client->request('POST', '/registrieren/erneut-senden', ['_token' => 'token-aus-dem-test']);
    }

    public function testRegistrierungslinkNurBeiOffenerRegistrierung(): void
    {
        $this->client->request('GET', '/anmelden');
        self::assertSelectorExists('a[href="/registrieren"]');

        self::getContainer()->get(Registrierung::class)->schliessen();
        $this->client->request('GET', '/anmelden');
        self::assertSelectorNotExists('a[href="/registrieren"]');
    }
}
