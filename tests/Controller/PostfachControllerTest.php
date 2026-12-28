<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Jobsuchender;
use App\Service\Postfach\PostfachFehlergrund;
use App\Service\Postfach\Postfachpruefung;
use App\Service\StelleHinzufuegen\Namensaufloesung;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\NamensaufloesungAttrappe;
use App\Tests\PostfachpruefungAttrappe;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/**
 * Eigenes Postfach in den Einstellungen (Konzept § 4.12, #301): nur für freigegebene Konten, Gmail vorausgefüllt mit
 * Anleitung, „Testmail schicken und speichern“, das App-Passwort nie wieder angezeigt, Löschen.
 */
final class PostfachControllerTest extends WebTestCase
{
    use TestzustandZuruecksetzen;
    use JobsuchendeAnlegen;
    use ClockSensitiveTrait;

    private const string PASSWORT = 'abcdwxyzefghstuv';

    private KernelBrowser $client;
    private PostfachpruefungAttrappe $pruefung;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        self::mockTime(new \DateTimeImmutable('2026-12-28 18:00:00'));
        $this->pruefung = new PostfachpruefungAttrappe();
        self::getContainer()->set(Postfachpruefung::class, $this->pruefung);
        self::getContainer()->set(Namensaufloesung::class, new NamensaufloesungAttrappe(['smtp.gmail.com' => '142.250.27.108', 'mail.intern.example' => '10.0.0.5']));
    }

    public function testOhneFreigabeGibtEsDenAbschnittNichtUndDieAktionenErgeben404(): void
    {
        $this->anmelden('anna@example.org', freigegeben: false);

        $crawler = $this->client->request('GET', '/einstellungen');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('#postfach'));

        $this->client->request('POST', '/einstellungen/postfach', ['_token' => $this->csrfToken('postfach-speichern'), 'adresse' => 'anna@gmail.com', 'passwort' => self::PASSWORT, 'server' => 'smtp.gmail.com', 'port' => '465']);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('POST', '/einstellungen/postfach/loeschen', ['_token' => $this->csrfToken('postfach-loeschen')]);
        self::assertResponseStatusCodeSame(404);
        self::assertSame([], $this->pruefung->testmails);
    }

    public function testMitFreigabeIstGmailVorausgefuelltMitAnleitung(): void
    {
        $this->anmelden('anna@example.org');

        $crawler = $this->client->request('GET', '/einstellungen');

        $abschnitt = $crawler->filter('#postfach');
        self::assertCount(1, $abschnitt);
        self::assertStringContainsString('Kein Postfach hinterlegt', $abschnitt->filter('.postfach-stand')->text());
        $formular = $abschnitt->filter('form.postfach-speichern');
        self::assertSame('/einstellungen/postfach', $formular->attr('action'));
        self::assertSame('smtp.gmail.com', $formular->filter('input[name="server"]')->attr('value'));
        self::assertSame('465', $formular->filter('select[name="port"] option[selected]')->attr('value'));
        self::assertSame(['465', '587'], $formular->filter('select[name="port"] option')->each(static fn ($option): string => (string) $option->attr('value')));
        self::assertSame('password', $formular->filter('input[name="passwort"]')->attr('type'));
        self::assertSame('Testmail schicken und speichern', trim($formular->filter('button')->text()));
        $anleitung = $abschnitt->filter('.postfach-anleitung')->text();
        self::assertStringContainsString('Anleitung für Gmail', $anleitung);
        self::assertStringContainsString('App-Passwörter', $anleitung);
        self::assertStringContainsString('Bestätigung in zwei Schritten', $anleitung);
        self::assertCount(0, $abschnitt->filter('form.postfach-loeschen'));
    }

    public function testTestmailSchickenSpeichertUndZeigtDasPasswortNieWieder(): void
    {
        $anna = $this->anmelden('anna@example.org');

        $this->client->request('POST', '/einstellungen/postfach', ['_token' => $this->csrfToken('postfach-speichern'), 'adresse' => 'anna@gmail.com', 'passwort' => self::PASSWORT, 'server' => 'smtp.gmail.com', 'port' => '465']);

        self::assertResponseRedirects('/einstellungen#postfach', 303);
        self::assertCount(1, $this->pruefung->testmails);
        self::assertSame('anna@gmail.com', $this->pruefung->testmails[0]['adresse']);
        self::assertSame(1, $this->anzahlPostfaecher($anna));

        $crawler = $this->client->followRedirect();
        $seite = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Die Testmail an anna@gmail.com ist raus', $crawler->text());
        self::assertStringContainsString('Postfach anna@gmail.com über smtp.gmail.com:465', $crawler->filter('#postfach .postfach-stand')->text());
        self::assertSame('', $crawler->filter('#postfach input[name="passwort"]')->attr('value'));
        self::assertSame('Neues App-Passwort', trim($crawler->filter('#postfach label[for="postfach_passwort"]')->text()));
        self::assertStringNotContainsString(self::PASSWORT, $seite);
        self::assertCount(1, $crawler->filter('#postfach form.postfach-loeschen'));
    }

    public function testScheitertDieTestmailWirdNichtsGespeichert(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->pruefung->scheitertMit = PostfachFehlergrund::AnmeldungAbgelehnt;

        $this->client->request('POST', '/einstellungen/postfach', ['_token' => $this->csrfToken('postfach-speichern'), 'adresse' => 'anna@gmail.com', 'passwort' => self::PASSWORT, 'server' => 'smtp.gmail.com', 'port' => '465']);
        $crawler = $this->client->followRedirect();

        self::assertSame(0, $this->anzahlPostfaecher($anna));
        self::assertStringContainsString('Der Mailserver hat die Anmeldung abgelehnt', $crawler->text());
        self::assertStringNotContainsString(self::PASSWORT, (string) $this->client->getResponse()->getContent());
    }

    public function testEinInternerServerWirdAbgelehnt(): void
    {
        $anna = $this->anmelden('anna@example.org');

        $this->client->request('POST', '/einstellungen/postfach', ['_token' => $this->csrfToken('postfach-speichern'), 'adresse' => 'anna@example.org', 'passwort' => self::PASSWORT, 'server' => 'mail.intern.example', 'port' => '587']);
        $crawler = $this->client->followRedirect();

        self::assertStringContainsString('nicht im öffentlichen Internet', $crawler->text());
        self::assertSame([], $this->pruefung->testmails);
        self::assertSame(0, $this->anzahlPostfaecher($anna));
    }

    public function testOhneGueltigesCsrfToken403(): void
    {
        $this->anmelden('anna@example.org');

        $this->client->request('POST', '/einstellungen/postfach', ['_token' => 'falsch', 'adresse' => 'anna@gmail.com', 'passwort' => self::PASSWORT, 'server' => 'smtp.gmail.com', 'port' => '465']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/einstellungen/postfach/loeschen', ['_token' => 'falsch']);
        self::assertResponseStatusCodeSame(403);
        self::assertSame([], $this->pruefung->testmails);
    }

    public function testLoeschenEntferntDenZugang(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->client->request('POST', '/einstellungen/postfach', ['_token' => $this->csrfToken('postfach-speichern'), 'adresse' => 'anna@gmail.com', 'passwort' => self::PASSWORT, 'server' => 'smtp.gmail.com', 'port' => '465']);
        self::assertSame(1, $this->anzahlPostfaecher($anna));

        $this->client->request('POST', '/einstellungen/postfach/loeschen', ['_token' => $this->csrfToken('postfach-loeschen')]);

        self::assertResponseRedirects('/einstellungen#postfach', 303);
        self::assertSame(0, $this->anzahlPostfaecher($anna));
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('Das Postfach ist gelöscht', $crawler->text());
        self::assertStringContainsString('Kein Postfach hinterlegt', $crawler->filter('#postfach .postfach-stand')->text());
    }

    private function anmelden(string $email, bool $freigegeben = true): Jobsuchender
    {
        $jobsuchender = $this->jobsuchendenAnlegen($email);
        if ($freigegeben) {
            $jobsuchender->automatischBewerbenFreigeben(new \DateTimeImmutable('2026-12-28 09:00:00'));
            self::getContainer()->get(EntityManagerInterface::class)->flush();
        }
        $this->client->loginUser($jobsuchender);

        return $jobsuchender;
    }

    private function anzahlPostfaecher(Jobsuchender $jobsuchender): int
    {
        return (int) self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM postfach WHERE jobsuchender_id = ?', [$jobsuchender->getId()]);
    }

    /**
     * Ein gültiges CSRF-Token der Sitzung des Test-Clients, auch für Formulare, die die Seite nicht ausgibt (wie in
     * AlertAdresseControllerTest).
     */
    private function csrfToken(string $id): string
    {
        $this->client->request('GET', '/einstellungen');
        $session = $this->client->getRequest()->getSession();
        $anfrage = new Request();
        $anfrage->setSession($session);
        $stapel = self::getContainer()->get(RequestStack::class);
        $stapel->push($anfrage);
        try {
            $tokenManager = self::getContainer()->get('security.csrf.token_manager');
            self::assertInstanceOf(CsrfTokenManagerInterface::class, $tokenManager);
            $token = $tokenManager->getToken($id)->getValue();
        } finally {
            $stapel->pop();
        }
        $session->save();

        return $token;
    }
}
