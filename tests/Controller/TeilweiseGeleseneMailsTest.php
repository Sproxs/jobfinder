<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Jobsuchender;
use App\Entity\QuellenLauf;
use App\Service\AlertMail\AlertAdressen;
use App\Service\AlertMail\AlertPostfach;
use App\Service\AlertMail\AlertPostfachLauf;
use App\Service\AlertMail\AlertPostfachZugang;
use App\Service\AlertMail\Mailinhalt;
use App\Service\AlertMail\NichtErkannteMails;
use App\Tests\AlertPostfachAttrappe;
use App\Tests\Fixtures\AlertMailFixturesTest;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Teilweise gelesene Mails in der Trefferliste (Konzept § 4.3, § 4.7, #292): Je Mail, aus der der Jobfinder nur einen
 * Teil der Stellen lesen konnte, steht für ihren Empfänger eine Zeile mit Link zur Mail in den Einstellungen, bis die
 * Mail gelöscht wird (von Hand oder nach 30 Tagen).
 */
final class TeilweiseGeleseneMailsTest extends WebTestCase
{
    use TestzustandZuruecksetzen;
    use JobsuchendeAnlegen;
    use ClockSensitiveTrait;

    private const string JETZT = '2026-12-26 10:30:00';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        self::mockTime(new \DateTimeImmutable(self::JETZT));
    }

    public function testDieTrefferlisteZeigtJeTeilweiseGeleseneMailEineZeileMitLink(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $id = $this->aufheben($anna, 'Neue Jobs für Webentwickler', AlertPostfachLauf::hinweisTeilweiseGelesen(2, 6), true);

        $crawler = $this->client->request('GET', '/');

        self::assertResponseIsSuccessful();
        $zeilen = $crawler->filter('#teilweise-gelesene-mails .teilweise-gelesene-mail');
        self::assertCount(1, $zeilen);
        self::assertStringContainsString('2 von 6 Stellen nicht gelesen', $zeilen->text());
        self::assertStringContainsString('Neue Jobs für Webentwickler', $zeilen->text());
        self::assertStringContainsString('jobalerts-noreply@linkedin.com', $zeilen->text());
        self::assertSame('/einstellungen#nicht-erkannte-mail-'.$id, $zeilen->filter('a')->attr('href'));

        // Das Ziel des Links: die Mail unter „Nicht erkannte Mails“ in den Einstellungen, mit demselben Hinweis
        $crawler = $this->client->request('GET', '/einstellungen');
        self::assertStringContainsString('2 von 6 Stellen nicht gelesen', $crawler->filter('#nicht-erkannte-mail-'.$id)->text());
    }

    /**
     * Über den ganzen Lauf: die echten Mails ohne Stelle der drei Portale und eine LinkedIn-Mail, deren einziger Block
     * nicht lesbar ist (Ort zu lang). Sie landen wie bisher mit „keine Stelle erkannt“ unter „nicht erkannt“, nicht als
     * teilweise gelesen, und erzeugen keine Zeile in der Trefferliste.
     */
    public function testMailsGanzOhneErkannteStelleErzeugenKeineZeile(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $postfach = new AlertPostfachAttrappe();
        self::getContainer()->set(AlertPostfach::class, $postfach);
        $adresse = self::getContainer()->get(AlertAdressen::class)->adresseVon($anna);
        foreach (['linkedin', 'stepstone', 'indeed'] as $portal) {
            $postfach->einliefern(str_replace(AlertMailFixturesTest::ALERT_ADRESSE, $adresse, AlertMailFixturesTest::roh($portal, 'ohne-stelle')));
        }
        $postfach->einliefern('X-Original-To: '.$adresse."\r\nFrom: LinkedIn <jobalerts-noreply@linkedin.com>\r\nSubject: Neue Jobs\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\n"
            ."Java-Entwickler\r\nMuster AG\r\n".str_repeat('Lang', 64)."stadt\r\nJobangebot ansehen: https://www.linkedin.com/comm/jobs/view/12/\r\n");

        $lauf = self::getContainer()->get(AlertPostfachLauf::class)->lesen();

        self::assertInstanceOf(QuellenLauf::class, $lauf);
        self::assertNull($lauf->getFehler());
        self::assertCount(4, $postfach->geloescht);
        $mails = self::getContainer()->get(NichtErkannteMails::class)->von($anna);
        self::assertSame(
            array_fill(0, 4, [AlertPostfachLauf::HINWEIS_KEINE_STELLE, false]),
            array_map(static fn ($mail): array => [$mail->fehler, $mail->teilweiseGelesen], $mails),
        );

        $crawler = $this->client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('#teilweise-gelesene-mails'));
        // In den Einstellungen stehen sie wie bisher, ohne den Zusatz „teilweise gelesen“
        $crawler = $this->client->request('GET', '/einstellungen');
        self::assertCount(4, $crawler->filter('#nicht-erkannte-mails .nicht-erkannte-mail'));
        self::assertCount(0, $crawler->filter('#nicht-erkannte-mails .nicht-erkannte-mail-teilweise'));
    }

    public function testDieZeileVerschwindetMitDerVonHandGeloeschtenMail(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $id = $this->aufheben($anna, 'Neue Jobs', AlertPostfachLauf::hinweisTeilweiseGelesen(1, 6), true);
        $crawler = $this->client->request('GET', '/einstellungen');

        $this->client->submit($crawler->filter('#nicht-erkannte-mail-'.$id.' form.nicht-erkannte-mail-loeschen')->form());
        self::assertResponseRedirects('/einstellungen#nicht-erkannte-mails', 303);

        $crawler = $this->client->request('GET', '/');
        self::assertCount(0, $crawler->filter('#teilweise-gelesene-mails'));
    }

    public function testDieZeileVerschwindetNachDreissigTagen(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->aufheben($anna, 'Neue Jobs', AlertPostfachLauf::hinweisTeilweiseGelesen(1, 6), true);

        self::mockTime(new \DateTimeImmutable('2027-01-25 10:29:00'));
        $crawler = $this->client->request('GET', '/');
        self::assertCount(1, $crawler->filter('#teilweise-gelesene-mails .teilweise-gelesene-mail'), 'Noch keine 30 Tage');

        self::mockTime(new \DateTimeImmutable('2027-01-25 10:31:00'));
        $crawler = $this->client->request('GET', '/');
        self::assertCount(0, $crawler->filter('#teilweise-gelesene-mails'), 'Auch bevor der Lauf sie löscht');

        self::getContainer()->get(NichtErkannteMails::class)->abgelaufeneLoeschen();
        self::assertSame(0, self::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchOne('SELECT COUNT(*) FROM unverarbeitete_mail'));
    }

    public function testAndereJobsuchendeUndAdminsSehenDieZeileNicht(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->aufheben($anna, 'Annas Betreff', AlertPostfachLauf::hinweisTeilweiseGelesen(1, 6), true);
        $bernd = $this->jobsuchendenAnlegen('bernd@example.org');
        $admin = $this->jobsuchendenAnlegen('admin@example.org', istAdmin: true);

        foreach ([$bernd, $admin] as $anderer) {
            $this->client->loginUser($anderer);
            $crawler = $this->client->request('GET', '/');
            self::assertResponseIsSuccessful();
            self::assertCount(0, $crawler->filter('#teilweise-gelesene-mails'));
            self::assertStringNotContainsString('Annas Betreff', (string) $this->client->getResponse()->getContent());
        }
    }

    public function testOhneEingerichtetesPostfachKeineZeile(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->aufheben($anna, 'Neue Jobs', AlertPostfachLauf::hinweisTeilweiseGelesen(1, 6), true);
        self::getContainer()->set(AlertPostfachZugang::class, new AlertPostfachZugang('', 993, '', '', ''));

        $crawler = $this->client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('#teilweise-gelesene-mails'));
    }

    private function anmelden(string $email): Jobsuchender
    {
        $jobsuchender = $this->jobsuchendenAnlegen($email);
        $this->client->loginUser($jobsuchender);

        return $jobsuchender;
    }

    private function aufheben(Jobsuchender $jobsuchender, string $betreff, string $hinweis, bool $teilweiseGelesen): int
    {
        $roh = "From: LinkedIn <jobalerts-noreply@linkedin.com>\r\nSubject: {$betreff}\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\nText der Mail";
        self::getContainer()->get(NichtErkannteMails::class)->aufheben($jobsuchender, Mailinhalt::ausRoh($roh), $hinweis, new \DateTimeImmutable(self::JETZT), $teilweiseGelesen);
        $id = self::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchOne('SELECT MAX(id) FROM unverarbeitete_mail');
        \assert(\is_int($id));

        return $id;
    }
}
