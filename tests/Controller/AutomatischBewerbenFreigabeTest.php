<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Jobsuchender;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/**
 * Freigabe des automatischen Bewerbens in der Kontenliste (Konzept § 4.1, § 4.12, #301): jeder Admin, je Konto, auch
 * das eigene (Entscheidung des PO vom 28.12.2026). Erst danach sieht das Konto den Abschnitt „Eigenes Postfach“.
 */
final class AutomatischBewerbenFreigabeTest extends WebTestCase
{
    use TestzustandZuruecksetzen;
    use JobsuchendeAnlegen;
    use ClockSensitiveTrait;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        self::mockTime(new \DateTimeImmutable('2026-12-28 18:00:00'));
    }

    public function testEinAdminGibtEinKontoFreiDanachSiehtEsDasPostfach(): void
    {
        $admin = $this->jobsuchendenAnlegen('admin@example.org', istAdmin: true);
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->client->loginUser($admin);

        $crawler = $this->client->request('GET', '/konten');
        $formular = $crawler->filter('#konto-'.$anna->getId().' form.automatisch-bewerben-freigeben');
        self::assertCount(1, $formular);
        self::assertStringContainsString('Zurücknehmen lässt sich die Freigabe hier nicht', (string) $formular->attr('data-turbo-confirm'));

        $this->client->submit($formular->selectButton('Freigeben')->form());

        self::assertResponseRedirects('/konten#konto-'.$anna->getId(), 303);
        self::assertSame('2026-12-28 18:00', $this->frisch($anna)->getAutomatischBewerbenFreigegebenAm()?->format('Y-m-d H:i'));
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('Automatisches Bewerben für anna@example.org freigegeben', $crawler->text());
        self::assertStringContainsString('freigegeben am 28.12.2026', $crawler->filter('#konto-'.$anna->getId().' .automatisch-bewerben')->text());
        self::assertCount(0, $crawler->filter('#konto-'.$anna->getId().' form.automatisch-bewerben-freigeben'));

        $this->client->loginUser($this->frisch($anna));
        $crawler = $this->client->request('GET', '/einstellungen');
        self::assertCount(1, $crawler->filter('#postfach'));
    }

    public function testEinAdminKannAuchSeinEigenesKontoFreigeben(): void
    {
        $admin = $this->jobsuchendenAnlegen('admin@example.org', istAdmin: true);
        $this->client->loginUser($admin);

        $crawler = $this->client->request('GET', '/konten');
        $this->client->submit($crawler->filter('#konto-'.$admin->getId().' form.automatisch-bewerben-freigeben')->selectButton('Freigeben')->form());

        self::assertTrue($this->frisch($admin)->istAutomatischBewerbenFreigegeben());
    }

    public function testOhneAdminRolleOderMitFalschemTokenAendertSichNichts(): void
    {
        $admin = $this->jobsuchendenAnlegen('admin@example.org', istAdmin: true);
        $anna = $this->jobsuchendenAnlegen('anna@example.org');

        $this->client->loginUser($anna);
        $this->client->request('POST', '/konten/'.$anna->getId().'/automatisch-bewerben', ['_token' => 'egal']);
        self::assertResponseStatusCodeSame(403);

        $this->client->loginUser($admin);
        $this->client->request('POST', '/konten/'.$anna->getId().'/automatisch-bewerben', ['_token' => 'falsch']);
        self::assertResponseStatusCodeSame(403);

        self::assertFalse($this->frisch($anna)->istAutomatischBewerbenFreigegeben());
    }

    public function testWartendeKontenUndKontenInDerLoeschfristLassenSichNichtFreigeben(): void
    {
        $admin = $this->jobsuchendenAnlegen('admin@example.org', istAdmin: true);
        $wartend = $this->jobsuchendenAnlegen('wartend@example.org', zugelassen: false);
        $loeschfrist = $this->jobsuchendenAnlegen('weg@example.org');
        $loeschfrist->loeschungBeantragen(new \DateTimeImmutable('2026-12-27 10:00:00'));
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $this->client->loginUser($admin);

        $crawler = $this->client->request('GET', '/konten');
        foreach ([$wartend, $loeschfrist] as $konto) {
            self::assertCount(0, $crawler->filter('#konto-'.$konto->getId()), 'die Kontenliste zeigt das Konto nicht');
            $this->client->request('POST', '/konten/'.$konto->getId().'/automatisch-bewerben', ['_token' => $this->tokenFuer((int) $konto->getId())]);
            self::assertResponseStatusCodeSame(404);
            self::assertFalse($this->frisch($konto)->istAutomatischBewerbenFreigegeben());
        }
    }

    private function tokenFuer(int $id): string
    {
        $tokenManager = self::getContainer()->get('security.csrf.token_manager');
        self::assertInstanceOf(CsrfTokenManagerInterface::class, $tokenManager);
        $session = $this->client->getRequest()->getSession();
        $anfrage = new Request();
        $anfrage->setSession($session);
        $stapel = self::getContainer()->get(RequestStack::class);
        $stapel->push($anfrage);
        try {
            $token = $tokenManager->getToken('automatisch-bewerben-'.$id)->getValue();
        } finally {
            $stapel->pop();
        }
        $session->save();

        return $token;
    }

    private function frisch(Jobsuchender $jobsuchender): Jobsuchender
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $frisch = $entityManager->find(Jobsuchender::class, $jobsuchender->getId());
        \assert($frisch instanceof Jobsuchender);

        return $frisch;
    }
}
