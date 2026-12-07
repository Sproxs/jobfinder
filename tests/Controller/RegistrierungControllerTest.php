<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Repository\JobsuchenderRepository;
use App\Service\Registrierung;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use PHPUnit\Framework\Attributes\After;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class RegistrierungControllerTest extends WebTestCase
{
    use TestzustandZuruecksetzen;
    use JobsuchendeAnlegen;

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

    #[After]
    protected function setupTokenZuruecksetzen(): void
    {
        $this->setupTokenKonfigurieren('');
    }

    public function testErsteRegistrierungMeldetAnUndMachtZumAdmin(): void
    {
        $this->registrieren('erste@example.org', self::TEST_PASSWORT);

        self::assertResponseRedirects('/');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.nutzer', 'erste@example.org');

        $jobsuchender = self::getContainer()->get(JobsuchenderRepository::class)->findeMitEmail('erste@example.org');
        self::assertNotNull($jobsuchender);
        self::assertTrue($jobsuchender->istAdmin());
        self::assertNotSame(self::TEST_PASSWORT, $jobsuchender->getPassword());
        self::assertFalse(self::getContainer()->get(Registrierung::class)->istOffen());
    }

    public function testDoppelteEmailWirdAbgelehnt(): void
    {
        $this->jobsuchendenAnlegen('erste@example.org', istAdmin: true);
        self::getContainer()->get(Registrierung::class)->oeffnen();

        $this->registrieren('Erste@Example.org', self::TEST_PASSWORT);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form', 'Mit dieser E-Mail-Adresse ist schon jemand registriert.');
        self::assertSame(1, self::getContainer()->get(JobsuchenderRepository::class)->count());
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
        $jobsuchender = self::getContainer()->get(JobsuchenderRepository::class)->findeMitEmail('erste@example.org');
        self::assertNotNull($jobsuchender);
        self::assertTrue($jobsuchender->istAdmin());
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

        self::assertResponseRedirects('/');
        $zweiter = self::getContainer()->get(JobsuchenderRepository::class)->findeMitEmail('zweite@example.org');
        self::assertNotNull($zweiter);
        self::assertFalse($zweiter->istAdmin());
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
