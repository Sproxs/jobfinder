<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Service\Registrierung;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class EinstellungenControllerTest extends WebTestCase
{
    use TestzustandZuruecksetzen;
    use JobsuchendeAnlegen;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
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
}
