<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Repository\JobsuchenderRepository;
use App\Service\Registrierung;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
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

    private function registrieren(string $email, string $passwort, ?string $wiederholung = null): void
    {
        $this->client->request('GET', '/registrieren');
        $this->client->submitForm('Registrieren', [
            'registrierung[email]' => $email,
            'registrierung[passwort][first]' => $passwort,
            'registrierung[passwort][second]' => $wiederholung ?? $passwort,
        ]);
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
}
