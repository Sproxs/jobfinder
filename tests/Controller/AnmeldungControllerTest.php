<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Service\Registrierung;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class AnmeldungControllerTest extends WebTestCase
{
    use TestzustandZuruecksetzen;
    use JobsuchendeAnlegen;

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
        self::assertSelectorTextContains('h1', 'Jobfinder');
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

    public function testRegistrierungslinkNurBeiOffenerRegistrierung(): void
    {
        $this->client->request('GET', '/anmelden');
        self::assertSelectorExists('a[href="/registrieren"]');

        self::getContainer()->get(Registrierung::class)->schliessen();
        $this->client->request('GET', '/anmelden');
        self::assertSelectorNotExists('a[href="/registrieren"]');
    }
}
