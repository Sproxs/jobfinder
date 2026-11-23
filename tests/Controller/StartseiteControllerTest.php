<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class StartseiteControllerTest extends WebTestCase
{
    use TestzustandZuruecksetzen;
    use JobsuchendeAnlegen;

    public function testStartseiteIstNachAnmeldungErreichbar(): void
    {
        $client = static::createClient();
        $client->loginUser($this->jobsuchendenAnlegen('nutzer@example.org'));

        $client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Jobfinder');
    }
}
