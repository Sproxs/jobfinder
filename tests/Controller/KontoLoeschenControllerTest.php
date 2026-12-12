<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Jobsuchender;
use App\Message\LoeschmailSenden;
use App\Repository\JobsuchenderRepository;
use App\Service\Konto\Mailversand;
use App\Tests\AsyncNachrichten;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\LoeschmailsVerschicken;
use App\Tests\MailversandAttrappe;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\Mime\Email;

/**
 * „Konto löschen“ in den Einstellungen, die Anmeldung in der Löschfrist und der Link „Löschung abbrechen“
 * (#139, Konzept § 4.1, ADR 0007 E5).
 */
final class KontoLoeschenControllerTest extends WebTestCase
{
    use TestzustandZuruecksetzen;
    use JobsuchendeAnlegen;
    use AsyncNachrichten;
    use LoeschmailsVerschicken;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    private function anmelden(string $email, string $passwort = self::TEST_PASSWORT): void
    {
        $this->client->request('GET', '/anmelden');
        $this->client->submitForm('Anmelden', ['email' => $email, 'passwort' => $passwort]);
    }

    private function kontoLoeschen(string $passwort = self::TEST_PASSWORT): void
    {
        $this->client->request('GET', '/einstellungen/konto-loeschen');
        self::assertResponseIsSuccessful();
        $this->client->submitForm('Ja, Konto löschen', ['passwort' => $passwort]);
    }

    private function konto(string $email): Jobsuchender
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $jobsuchender = self::getContainer()->get(JobsuchenderRepository::class)->findeMitEmail($email);
        self::assertNotNull($jobsuchender);

        return $jobsuchender;
    }

    public function testEinstellungenFuehrenZurRueckfrageMitPasswort(): void
    {
        $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->anmelden('nutzer@example.org');

        $this->client->request('GET', '/einstellungen');
        self::assertSelectorTextContains('#konto-loeschen h2', 'Konto löschen');
        // Kein pauschales Versprechen: Nicht alle Daten verschwinden (Stellen, frühere Suchdaten #182, Backups).
        self::assertSelectorTextNotContains('#konto-loeschen', 'allen deinen Daten');
        self::assertSelectorTextContains('#konto-loeschen', 'was bleibt');
        $this->client->clickLink('Konto löschen …');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Konto löschen');
        self::assertSelectorTextContains('#konto-loeschen', 'Willst du dein Konto wirklich löschen?');
        self::assertSelectorTextContains('#konto-loeschen', '7 Tage');
        // Gelöscht werden die eigenen Anzeigen, nicht die Stellen; die Rückfrage nennt, was bleibt.
        self::assertSelectorTextContains('#konto-loeschen', 'die Anzeigen, die du selbst hinzugefügt hast');
        self::assertSelectorTextNotContains('#konto-loeschen', 'die Stellen, die du selbst hinzugefügt hast');
        self::assertSelectorTextContains('#konto-loeschen', 'Was bleibt: die Stellen selbst mit Firma und Titel');
        self::assertSelectorTextContains('#konto-loeschen', 'die du vorher geändert oder gelöscht hast, bleiben vorerst gespeichert');
        self::assertSelectorTextContains('#konto-loeschen', 'In Backups bleiben deine Daten');
        self::assertSelectorExists('form[action="/einstellungen/konto-loeschen"] input[type=password][name=passwort][required]');
        self::assertSelectorExists('form[action="/einstellungen/konto-loeschen"] input[type=hidden][name=_token]');
        self::assertSelectorTextContains('#konto-loeschen a[href="/einstellungen"]', 'Nein');
        // Die Rückfrage allein ändert nichts.
        self::assertFalse($this->konto('nutzer@example.org')->istInLoeschfrist());
    }

    public function testNachDemAntragAbgemeldetMitMailZumLoeschterminUndLinkZumAbbrechen(): void
    {
        $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->anmelden('nutzer@example.org');

        $this->kontoLoeschen();

        self::assertResponseRedirects('/konto-loeschen/beantragt', 303);
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h2', 'Die Löschung deines Kontos ist beantragt');
        self::assertSelectorNotExists('.nutzer');

        // abgemeldet
        $this->client->request('GET', '/einstellungen');
        self::assertResponseRedirects('/anmelden');

        $konto = $this->konto('nutzer@example.org');
        self::assertTrue($konto->istInLoeschfrist());
        $loeschtermin = $konto->getLoeschtermin();
        self::assertNotNull($loeschtermin);

        self::assertCount(1, $this->asyncNachrichten(LoeschmailSenden::class));
        $token = $this->tokenAusLoeschmail();
        $mail = self::getMailerMessages()[0];
        self::assertInstanceOf(Email::class, $mail);
        self::assertSame('nutzer@example.org', $mail->getTo()[0]->getAddress());
        self::assertStringContainsString($loeschtermin->format('d.m.Y'), (string) $mail->getTextBody());
        self::assertStringContainsString('Löschung abbrechen', (string) $mail->getTextBody());
        self::assertStringContainsString('/konto-loeschung-abbrechen/'.$token, (string) $mail->getTextBody());
    }

    public function testFalschesPasswortLoeschtNichts(): void
    {
        $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->anmelden('nutzer@example.org');

        $this->kontoLoeschen('das-falsche-passwort');

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.hinweis.fehler', 'Das Passwort stimmt nicht');
        self::assertFalse($this->konto('nutzer@example.org')->istInLoeschfrist());
        self::assertSame([], $this->asyncNachrichten(LoeschmailSenden::class));
        // weiter angemeldet
        $this->client->request('GET', '/einstellungen');
        self::assertResponseIsSuccessful();
    }

    /**
     * Ohne eingerichteten Mailversand nimmt die Anwendung den Antrag nicht an: Fehlermeldung mit dem Hinweis auf den
     * Admin, das Konto bleibt unverändert und angemeldet (Entscheidung des PO vom 12.12.2026).
     */
    public function testOhneEingerichtetenMailversandWirdDerAntragAbgelehnt(): void
    {
        $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->anmelden('nutzer@example.org');
        $this->client->disableReboot();
        self::getContainer()->set(Mailversand::class, new MailversandAttrappe(eingerichtet: false));

        // Die Rückfrage sagt es gleich und zeigt kein Formular.
        $this->client->request('GET', '/einstellungen/konto-loeschen');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.hinweis.fehler', 'Der Mailversand ist auf diesem Jobfinder nicht eingerichtet');
        self::assertSelectorTextContains('.hinweis.fehler', 'wende dich an den Admin');
        self::assertSelectorNotExists('form[action="/einstellungen/konto-loeschen"]');

        // Auch am Formular vorbei wird nichts beantragt.
        $this->client->request('GET', '/einstellungen');
        $csrf = $this->csrfToken('konto-loeschen');
        $this->client->request('POST', '/einstellungen/konto-loeschen', ['_token' => $csrf, 'passwort' => self::TEST_PASSWORT]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.hinweis.fehler', 'Der Mailversand ist auf diesem Jobfinder nicht eingerichtet');
        self::assertSelectorTextContains('.hinweis.fehler', 'wende dich an den Admin');

        self::assertFalse($this->konto('nutzer@example.org')->istInLoeschfrist());
        self::assertSame([], $this->asyncNachrichten(LoeschmailSenden::class));
        // weiter angemeldet
        $this->client->request('GET', '/einstellungen');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.nutzer');
    }

    public function testKontoLoeschenBrauchtEinGueltigesCsrfToken(): void
    {
        $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->anmelden('nutzer@example.org');

        $this->client->request('POST', '/einstellungen/konto-loeschen', ['_token' => 'falsch', 'passwort' => self::TEST_PASSWORT]);

        self::assertResponseStatusCodeSame(403);
        self::assertFalse($this->konto('nutzer@example.org')->istInLoeschfrist());
    }

    public function testKontoLoeschenGehtNurAngemeldet(): void
    {
        $this->jobsuchendenAnlegen('nutzer@example.org');

        $this->client->request('GET', '/einstellungen/konto-loeschen');
        self::assertResponseRedirects('/anmelden');
        $this->client->request('POST', '/einstellungen/konto-loeschen', ['passwort' => self::TEST_PASSWORT]);
        self::assertResponseRedirects('/anmelden');

        self::assertFalse($this->konto('nutzer@example.org')->istInLoeschfrist());
    }

    /** Mit dem Löschantrag werden alle Sitzungen des Kontos ungültig, auch die auf anderen Geräten. */
    public function testMitDemAntragEndenAuchDieSitzungenAufAnderenGeraeten(): void
    {
        $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->anmelden('nutzer@example.org');
        $this->client->request('GET', '/einstellungen');
        self::assertResponseIsSuccessful();
        $sitzungAnderesGeraet = $this->client->getCookieJar()->get('MOCKSESSID');
        self::assertInstanceOf(Cookie::class, $sitzungAnderesGeraet);

        // zweites Gerät: eigene Sitzung, dort wird gelöscht
        $this->client->getCookieJar()->clear();
        $this->anmelden('nutzer@example.org');
        $this->kontoLoeschen();
        self::assertResponseRedirects('/konto-loeschen/beantragt', 303);
        $token = $this->tokenAusLoeschmail();

        // erstes Gerät: Die alte Sitzung gilt nicht mehr.
        $this->client->getCookieJar()->clear();
        $this->client->getCookieJar()->set($sitzungAnderesGeraet);
        $this->client->request('GET', '/einstellungen');
        self::assertResponseRedirects('/anmelden');

        // Auch nach dem Abbrechen lebt sie nicht wieder auf.
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/konto-loeschung-abbrechen/'.$token);
        $this->client->submitForm('Löschung abbrechen');
        $this->client->getCookieJar()->clear();
        $this->client->getCookieJar()->set($sitzungAnderesGeraet);
        $this->client->request('GET', '/einstellungen');
        self::assertResponseRedirects('/anmelden');
    }

    public function testInDerLoeschfristGehtAnmeldenNichtMitHinweisAufDieMail(): void
    {
        $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->anmelden('nutzer@example.org');
        $this->kontoLoeschen();
        $loeschtermin = $this->konto('nutzer@example.org')->getLoeschtermin();
        self::assertNotNull($loeschtermin);

        $this->anmelden('Nutzer@Example.org');

        self::assertResponseRedirects('/anmelden');
        $this->client->followRedirect();
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.hinweis.fehler', 'Für dieses Konto ist die Löschung beantragt');
        self::assertSelectorTextContains('.hinweis.fehler', $loeschtermin->format('d.m.Y'));
        self::assertSelectorTextContains('.hinweis.fehler', 'Link „Löschung abbrechen“ aus der Mail');
        self::assertSelectorNotExists('.nutzer');

        $this->client->request('GET', '/');
        self::assertResponseRedirects('/anmelden');
    }

    /** Den Hinweis gibt es nur nach richtigem Passwort, sonst dieselbe Meldung wie bei falschen Zugangsdaten. */
    public function testInDerLoeschfristSiehtEinFalschesPasswortAusWieFalscheZugangsdaten(): void
    {
        $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->anmelden('nutzer@example.org');
        $this->kontoLoeschen();

        $this->anmelden('nutzer@example.org', 'ein-falsches-passwort');
        $this->client->followRedirect();
        $inLoeschfrist = $this->client->getCrawler()->filter('.hinweis.fehler')->text();

        $this->anmelden('niemand@example.org', 'ein-falsches-passwort');
        $this->client->followRedirect();
        $ohneKonto = $this->client->getCrawler()->filter('.hinweis.fehler')->text();

        self::assertSame($ohneKonto, $inLoeschfrist);
        self::assertStringNotContainsString('Löschung', $inLoeschfrist);
    }

    public function testDerLinkBrichtDieLoeschungErstMitDemKnopfAbDanachGehtAnmeldenWieder(): void
    {
        $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->anmelden('nutzer@example.org');
        $this->kontoLoeschen();
        $token = $this->tokenAusLoeschmail();

        // Der Abruf des Links (auch durch den Link-Scanner eines Postfachs) bricht nichts ab.
        $this->client->request('GET', '/konto-loeschung-abbrechen/'.$token);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h2', 'Löschung abbrechen');
        self::assertTrue($this->konto('nutzer@example.org')->istInLoeschfrist());

        $this->client->submitForm('Löschung abbrechen');

        self::assertResponseRedirects('/anmelden', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.erfolg', 'Die Löschung ist abgebrochen');
        self::assertFalse($this->konto('nutzer@example.org')->istInLoeschfrist());

        $this->anmelden('nutzer@example.org');
        self::assertResponseRedirects('/');

        // Der Link gilt nur einmal.
        $this->client->request('GET', '/konto-loeschung-abbrechen/'.$token);
        self::assertResponseStatusCodeSame(410);
        self::assertSelectorTextContains('.hinweis.fehler', 'schon benutzt oder abgelaufen');
    }

    public function testEinUnbekannterLinkIstUngueltig(): void
    {
        $this->client->request('GET', '/konto-loeschung-abbrechen/gibt-es-nicht');

        self::assertResponseStatusCodeSame(410);
    }

    public function testLoeschungAbbrechenBrauchtEinGueltigesCsrfToken(): void
    {
        $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->anmelden('nutzer@example.org');
        $this->kontoLoeschen();
        $token = $this->tokenAusLoeschmail();

        $this->client->request('POST', '/konto-loeschung-abbrechen/'.$token, ['_token' => 'falsch']);

        self::assertResponseStatusCodeSame(403);
        self::assertTrue($this->konto('nutzer@example.org')->istInLoeschfrist());
    }

    public function testDerLetzteAdminKannSeinKontoNichtLoeschen(): void
    {
        $this->jobsuchendenAnlegen('admin@example.org', istAdmin: true);
        $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->anmelden('admin@example.org');

        $this->client->request('GET', '/einstellungen');
        self::assertSelectorTextContains('#konto-loeschen', 'einzige Admin');
        self::assertSelectorNotExists('#konto-loeschen a[href="/einstellungen/konto-loeschen"]');

        $crawler = $this->client->request('GET', '/einstellungen/konto-loeschen');
        self::assertSelectorTextContains('.hinweis.fehler', 'einzige Admin');
        self::assertCount(0, $crawler->filter('form[action="/einstellungen/konto-loeschen"]'));

        // Auch am Formular vorbei geht es nicht.
        $this->client->request('GET', '/einstellungen');
        $csrf = $this->csrfToken('konto-loeschen');
        $this->client->request('POST', '/einstellungen/konto-loeschen', ['_token' => $csrf, 'passwort' => self::TEST_PASSWORT]);

        self::assertResponseStatusCodeSame(422);
        self::assertFalse($this->konto('admin@example.org')->istInLoeschfrist());
        self::assertSame([], $this->asyncNachrichten(LoeschmailSenden::class));
        $this->client->request('GET', '/einstellungen');
        self::assertResponseIsSuccessful();
    }

    public function testEinAdminNebenEinemAnderenKannSeinKontoLoeschen(): void
    {
        $this->jobsuchendenAnlegen('erster@example.org', istAdmin: true);
        $this->jobsuchendenAnlegen('zweiter@example.org', istAdmin: true);
        $this->anmelden('erster@example.org');

        $this->kontoLoeschen();

        self::assertResponseRedirects('/konto-loeschen/beantragt', 303);
        self::assertTrue($this->konto('erster@example.org')->istInLoeschfrist());
    }

    /**
     * Ein gültiges CSRF-Token der laufenden Sitzung, für Anfragen am Formular vorbei.
     */
    private function csrfToken(string $id): string
    {
        // Der letzte Admin bekommt kein Formular, aus dem sich das Token lesen ließe.
        $session = $this->client->getRequest()->getSession();
        $token = bin2hex(random_bytes(16));
        $session->set('_csrf/'.$id, $token);
        $session->save();

        return $token;
    }
}
