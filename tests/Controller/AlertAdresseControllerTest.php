<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Jobsuchender;
use App\Repository\UnverarbeiteteMailRepository;
use App\Service\AlertMail\AlertPostfachZugang;
use App\Service\AlertMail\Mailinhalt;
use App\Service\AlertMail\NichtErkannteMails;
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
 * Alert-Adresse und nicht erkannte Mails in den Einstellungen (Konzept § 4.1, § 4.3, #250).
 */
final class AlertAdresseControllerTest extends WebTestCase
{
    use TestzustandZuruecksetzen;
    use JobsuchendeAnlegen;
    use ClockSensitiveTrait;

    private const string JETZT = '2026-12-25 10:30:00';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        self::mockTime(new \DateTimeImmutable(self::JETZT));
    }

    public function testDieEinstellungenZeigenDieAlertAdresseMitKopierenUndNeuErzeugen(): void
    {
        $anna = $this->anmelden('anna@example.org');

        $crawler = $this->client->request('GET', '/einstellungen');

        self::assertResponseIsSuccessful();
        $adresse = $this->frisch($anna)->getAlertAdresse();
        self::assertIsString($adresse);
        self::assertMatchesRegularExpression('/^[a-km-np-z2-9]{16}@alert\.example\.org$/', $adresse);
        $feld = $crawler->filter('#alert-adresse input.alert-adresse');
        self::assertSame($adresse, $feld->attr('value'));
        self::assertNotNull($feld->attr('readonly'));
        self::assertSame('kopieren', $crawler->filter('#alert-adresse [data-controller="kopieren"]')->first()->attr('data-controller'));
        self::assertSame('Kopieren', trim($crawler->filter('#alert-adresse .alert-adresse-kopieren')->text()));
        $neu = $crawler->filter('#alert-adresse form.alert-adresse-neu');
        self::assertSame('/einstellungen/alert-adresse/neu', $neu->attr('action'));
        self::assertStringContainsString('Die bisherige gilt dann nicht mehr', (string) $neu->attr('data-turbo-confirm'));

        // Beim nächsten Aufruf bleibt es dieselbe Adresse
        $crawler = $this->client->request('GET', '/einstellungen');
        self::assertSame($adresse, $crawler->filter('#alert-adresse input.alert-adresse')->attr('value'));
    }

    public function testDieAnleitungFuerGmailMitFiltertextUndHinweisFuerAndereAnbieter(): void
    {
        $this->anmelden('anna@example.org');

        $crawler = $this->client->request('GET', '/einstellungen');

        $anleitung = $crawler->filter('#alert-anleitung');
        self::assertStringContainsString('Weiterleitungsadresse hinzufügen', $anleitung->text());
        self::assertStringContainsString('Google fragt zweimal nach einer Bestätigung', $anleitung->text());
        self::assertStringContainsString('Bestätigungsmail öffnen', $anleitung->text());
        self::assertStringContainsString('Nicht erkannte Mails', $anleitung->text());
        self::assertStringContainsString('Filter erstellen', $anleitung->text());
        self::assertSame(
            'from:(jobs-noreply@linkedin.com OR jobalerts-noreply@linkedin.com OR stepstone.de OR indeed.com)',
            $anleitung->filter('input.alert-filtertext')->attr('value'),
        );
        self::assertCount(1, $anleitung->filter('[data-controller="kopieren"] input.alert-filtertext'));
        self::assertStringContainsString('Andere Mailanbieter', $crawler->filter('#alert-anleitung-andere')->text());
    }

    public function testDieEinstellungenZeigenObUndWannZuletztEineMailAnkam(): void
    {
        $anna = $this->anmelden('anna@example.org');

        $crawler = $this->client->request('GET', '/einstellungen');
        self::assertStringContainsString('An diese Adresse ist noch keine Mail angekommen.', $crawler->filter('#alert-mail-stand')->text());

        $this->frisch($anna)->alertMailEmpfangen(new \DateTimeImmutable('2026-12-25 09:45:00'));
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $crawler = $this->client->request('GET', '/einstellungen');
        self::assertStringContainsString('Letzte Mail angekommen am 25.12.2026 um 09:45 Uhr.', $crawler->filter('#alert-mail-stand')->text());
    }

    public function testNeueAdresseErzeugenErsetztDieAlte(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $crawler = $this->client->request('GET', '/einstellungen');
        $alt = $crawler->filter('#alert-adresse input.alert-adresse')->attr('value');
        $this->frisch($anna)->alertMailEmpfangen(new \DateTimeImmutable('2026-12-25 09:45:00'));
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $this->client->submit($crawler->filter('form.alert-adresse-neu')->form());

        self::assertResponseRedirects('/einstellungen#alert-adresse', 303);
        $neu = $this->frisch($anna)->getAlertAdresse();
        self::assertNotSame($alt, $neu);
        self::assertNull($this->frisch($anna)->getAlertMailZuletztAm());
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.erfolg', 'Deine neue Alert-Adresse ist '.$neu);
        self::assertSame($neu, $crawler->filter('#alert-adresse input.alert-adresse')->attr('value'));
    }

    public function testNeueAdresseOhneGueltigesCsrfTokenIst403(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->client->request('GET', '/einstellungen');
        $alt = $this->frisch($anna)->getAlertAdresse();

        $this->client->request('POST', '/einstellungen/alert-adresse/neu', ['_token' => 'falsch']);

        self::assertResponseStatusCodeSame(403);
        self::assertSame($alt, $this->frisch($anna)->getAlertAdresse());
    }

    public function testNichtErkannteMailsStehenAlsReinerTextOhneHtmlUndBilder(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->aufheben($anna, '<b>Fett</b> <img src="https://tracker.example/p.gif"> <script>alert(1)</script>', 'Betreff <i>kursiv</i>');

        $crawler = $this->client->request('GET', '/einstellungen');

        $liste = $crawler->filter('#nicht-erkannte-mails .nicht-erkannte-mail');
        self::assertCount(1, $liste);
        self::assertSame('Betreff <i>kursiv</i>', trim($liste->filter('.nicht-erkannte-mail-betreff')->text()));
        self::assertSame('forwarding-noreply@google.example', trim($liste->filter('.nicht-erkannte-mail-absender')->text()));
        self::assertSame('<b>Fett</b> <img src="https://tracker.example/p.gif"> <script>alert(1)</script>', $liste->filter('pre.nicht-erkannte-mail-text')->text());
        self::assertCount(0, $crawler->filter('#nicht-erkannte-mails img, #nicht-erkannte-mails script, #nicht-erkannte-mails b, #nicht-erkannte-mails i'));
        self::assertStringContainsString('nach 30 Tagen automatisch gelöscht', $crawler->filter('#nicht-erkannte-mails')->text());
    }

    public function testNichtErkannteMailsNachDreissigTagenNichtMehrSichtbarUndGeloescht(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->aufheben($anna, 'alt', 'Alt', new \DateTimeImmutable('2026-11-25 10:00:00'));
        $this->aufheben($anna, 'neu', 'Neu', new \DateTimeImmutable('2026-11-25 11:00:00'));

        $crawler = $this->client->request('GET', '/einstellungen');
        self::assertSame(['Neu'], $crawler->filter('.nicht-erkannte-mail-betreff')->each(static fn ($k): string => trim($k->text())));

        self::assertSame(1, self::getContainer()->get(NichtErkannteMails::class)->abgelaufeneLoeschen());
        self::assertCount(1, self::getContainer()->get(UnverarbeiteteMailRepository::class)->findAll());
    }

    public function testEigeneNichtErkannteMailEinzelnLoeschen(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->aufheben($anna, 'eins', 'Eins');
        $this->aufheben($anna, 'zwei', 'Zwei');
        $crawler = $this->client->request('GET', '/einstellungen');

        $form = $crawler->filter('.nicht-erkannte-mail')->first()->filter('form.nicht-erkannte-mail-loeschen');
        self::assertSame('Diese Mail löschen?', $form->attr('data-turbo-confirm'));
        $this->client->submit($form->form());

        self::assertResponseRedirects('/einstellungen#nicht-erkannte-mails', 303);
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.erfolg', 'Die nicht erkannte Mail ist gelöscht.');
        self::assertCount(1, $crawler->filter('.nicht-erkannte-mail'));
        self::assertCount(1, self::getContainer()->get(UnverarbeiteteMailRepository::class)->findAll());
    }

    public function testNurDerEmpfaengerSiehtUndLoeschtSeineNichtErkanntenMails(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $id = $this->aufheben($anna, 'Geheimer Inhalt von Anna', 'Annas Betreff');
        $bernd = $this->anmelden('bernd@example.org');
        $admin = $this->jobsuchendenAnlegen('admin@example.org', istAdmin: true);

        foreach ([$bernd, $admin] as $anderer) {
            $this->client->loginUser($anderer);
            $crawler = $this->client->request('GET', '/einstellungen');
            self::assertResponseIsSuccessful();
            self::assertStringNotContainsString('Annas Betreff', (string) $this->client->getResponse()->getContent());
            self::assertCount(0, $crawler->filter('.nicht-erkannte-mail'));
            if ($anderer->istAdmin()) {
                $this->client->request('GET', '/status');
                self::assertResponseIsSuccessful();
                self::assertStringNotContainsString('Annas Betreff', (string) $this->client->getResponse()->getContent());
            }

            $this->client->request('POST', '/einstellungen/nicht-erkannte-mails/'.$id.'/loeschen', [
                '_token' => $this->csrfToken('nicht_erkannte_mail_loeschen_'.$id),
            ]);
            self::assertResponseStatusCodeSame(404);
        }
        self::assertCount(1, self::getContainer()->get(UnverarbeiteteMailRepository::class)->findAll());
    }

    public function testWartendesKontoSiehtDassMailsNochNichtGelesenWerden(): void
    {
        $wartend = $this->jobsuchendenAnlegen('wartend@example.org', zugelassen: false);
        $this->client->loginUser($wartend);

        $crawler = $this->client->request('GET', '/einstellungen');

        self::assertStringContainsString('Solange dein Konto auf die Zulassung wartet', $crawler->filter('#alert-adresse-ruht')->text());
    }

    public function testKontoInDerLoeschfristSiehtDassMailsNichtGelesenWerden(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $anna->loeschungBeantragen(new \DateTimeImmutable());
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $crawler = $this->client->request('GET', '/einstellungen');

        $hinweis = $crawler->filter('#alert-adresse-ruht')->text();
        self::assertStringContainsString('Dein Konto ist zur Löschung vorgemerkt', $hinweis);
        self::assertStringNotContainsString('Zulassung', $hinweis);
    }

    public function testZugelassenesKontoSiehtKeinenHinweisAufRuhendeMails(): void
    {
        $this->anmelden('anna@example.org');

        $crawler = $this->client->request('GET', '/einstellungen');

        self::assertCount(1, $crawler->filter('#alert-adresse'));
        self::assertCount(0, $crawler->filter('#alert-adresse-ruht'));
    }

    public function testOhneZugangsdatenZeigenDieEinstellungenKeineAlertAdresse(): void
    {
        self::getContainer()->set(AlertPostfachZugang::class, new AlertPostfachZugang('', 993, '', '', ''));
        $anna = $this->anmelden('anna@example.org');

        $crawler = $this->client->request('GET', '/einstellungen');

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('#alert-adresse'));
        self::assertCount(0, $crawler->filter('#nicht-erkannte-mails'));
        self::assertStringNotContainsString('Alert-Adresse', (string) $this->client->getResponse()->getContent());
        self::assertNull($this->frisch($anna)->getAlertAdresse());

        $this->client->request('POST', '/einstellungen/alert-adresse/neu', ['_token' => $this->csrfToken('alert_adresse_neu')]);
        self::assertResponseStatusCodeSame(404);
    }

    public function testMitDemKontoVerschwindenSeineNichtErkanntenMails(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->aufheben($anna, 'x', 'y');

        self::getContainer()->get(EntityManagerInterface::class)->getConnection()->executeStatement('DELETE FROM jobsuchender WHERE id = ?', [$anna->getId()]);

        self::assertSame(0, self::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchOne('SELECT COUNT(*) FROM unverarbeitete_mail'));
    }

    private function anmelden(string $email): Jobsuchender
    {
        $jobsuchender = $this->jobsuchendenAnlegen($email);
        $this->client->loginUser($jobsuchender);

        return $jobsuchender;
    }

    private function aufheben(Jobsuchender $jobsuchender, string $text, string $betreff, ?\DateTimeImmutable $am = null): int
    {
        $roh = "From: forwarding-noreply@google.example\r\nSubject: {$betreff}\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\n{$text}";
        self::getContainer()->get(NichtErkannteMails::class)->aufheben($jobsuchender, Mailinhalt::ausRoh($roh), 'Grund', $am ?? new \DateTimeImmutable(self::JETZT));
        $id = self::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchOne('SELECT MAX(id) FROM unverarbeitete_mail');
        \assert(\is_int($id));

        return $id;
    }

    /**
     * Ein gültiges CSRF-Token der Sitzung des Test-Clients, auch für Formulare, die die Seite nicht ausgibt (wie in
     * AnschreibenControllerTest).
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

    private function frisch(Jobsuchender $jobsuchender): Jobsuchender
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $frisch = $entityManager->find(Jobsuchender::class, $jobsuchender->getId());
        \assert($frisch instanceof Jobsuchender);

        return $frisch;
    }
}
