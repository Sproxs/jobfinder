<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Message\PasswortMailSenden;
use App\Repository\JobsuchenderRepository;
use App\Repository\KontoLinkRepository;
use App\Tests\AsyncNachrichten;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\PasswortMailsVerschicken;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * „Passwort vergessen?“ (#138, Konzept § 4.1, ADR 0007 E3).
 */
final class PasswortVergessenControllerTest extends WebTestCase
{
    use TestzustandZuruecksetzen;
    use JobsuchendeAnlegen;
    use AsyncNachrichten;
    use PasswortMailsVerschicken;
    use ClockSensitiveTrait;

    private const string NEUES_PASSWORT = 'das-neue-passwort';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    private function anfragen(string $email): void
    {
        $this->client->request('GET', '/passwort-vergessen');
        $this->client->submitForm('Link senden', ['email' => $email]);
    }

    /**
     * Fragt einen Link an und liefert seinen Pfad aus der Mail.
     */
    private function linkAnfragen(string $email): string
    {
        $this->anfragen($email);

        return '/passwort-zuruecksetzen/'.$this->tokenAusPasswortMail();
    }

    private function anmelden(string $email, string $passwort): void
    {
        $this->client->request('GET', '/anmelden');
        $this->client->submitForm('Anmelden', ['email' => $email, 'passwort' => $passwort]);
    }

    private function passwortGilt(string $email, string $passwort): bool
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $jobsuchender = self::getContainer()->get(JobsuchenderRepository::class)->findeMitEmail($email);
        self::assertNotNull($jobsuchender);

        return self::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($jobsuchender, $passwort);
    }

    /**
     * Antwort auf eine Anfrage, so wie der Browser sie nach der Weiterleitung sieht: Status, Ziel und Seite.
     *
     * @return array{int, string|null, string}
     */
    private function antwortAuf(string $email): array
    {
        $this->anfragen($email);
        $status = $this->client->getResponse()->getStatusCode();
        $ziel = $this->client->getResponse()->headers->get('Location');
        $seite = $this->client->followRedirect()->filter('main')->text();

        return [$status, $ziel, $seite];
    }

    public function testAnmeldeseiteVerlinktPasswortVergessen(): void
    {
        $this->client->request('GET', '/anmelden');

        $this->client->clickLink('Passwort vergessen?');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h2', 'Passwort vergessen');
        self::assertSelectorExists('input[type=email][name=email]');
    }

    public function testDieSeitenSindOhneAnmeldungErreichbar(): void
    {
        $this->client->request('GET', '/passwort-vergessen');
        self::assertResponseIsSuccessful();

        $this->client->request('GET', '/passwort-vergessen/gesendet');
        self::assertResponseIsSuccessful();
    }

    public function testDieAntwortIstImmerDieselbeEgalObEsDasKontoGibt(): void
    {
        $this->jobsuchendenAnlegen('nutzer@example.org');

        $mitKonto = $this->antwortAuf('nutzer@example.org');
        $ohneKonto = $this->antwortAuf('niemand@example.org');

        // Die Seite nennt die eingegebene Adresse; abgesehen davon ist sie für beide gleich.
        self::assertStringContainsString('nutzer@example.org', $mitKonto[2]);
        self::assertStringContainsString('niemand@example.org', $ohneKonto[2]);
        $mitKonto[2] = str_replace('nutzer@example.org', '…', $mitKonto[2]);
        $ohneKonto[2] = str_replace('niemand@example.org', '…', $ohneKonto[2]);

        self::assertSame($mitKonto, $ohneKonto);
        self::assertSame(302, $mitKonto[0]);
        self::assertSame('/passwort-vergessen/gesendet', $mitKonto[1]);
        self::assertStringContainsString('Gibt es zu … ein Konto', $mitKonto[2]);

        // Nur für das Konto, das es gibt, entsteht eine Mail.
        self::assertCount(1, $this->asyncNachrichten(PasswortMailSenden::class));
        self::assertSame(1, self::getContainer()->get(KontoLinkRepository::class)->count());
    }

    /** Die Seite „gesendet“ nennt die eingegebene Adresse, damit man einen Tippfehler bemerkt. */
    public function testGesendetZeigtDieEingegebeneAdresse(): void
    {
        $this->anfragen(' Nutzer@Example.org ');
        $this->client->followRedirect();

        self::assertSelectorTextContains('main', 'Gibt es zu nutzer@example.org ein Konto');
        self::assertSelectorExists('main a[href="/passwort-vergessen"]');

        // Ohne vorherige Anfrage (oder beim erneuten Aufruf) bleibt der allgemeine Text.
        $this->client->request('GET', '/passwort-vergessen/gesendet');
        self::assertSelectorTextContains('main', 'Gibt es zu dieser Adresse ein Konto');
    }

    public function testAnfrageBrauchtEinGueltigesCsrfToken(): void
    {
        $this->jobsuchendenAnlegen('nutzer@example.org');

        $this->client->request('POST', '/passwort-vergessen', ['email' => 'nutzer@example.org', '_token' => 'falsch']);

        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, self::getContainer()->get(KontoLinkRepository::class)->count());
    }

    public function testLeereOderUngueltigeAdresseZeigtDasFormularErneut(): void
    {
        $this->client->request('GET', '/passwort-vergessen');
        $this->client->submitForm('Link senden', ['email' => 'keine-adresse']);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.hinweis.fehler', 'gültige E-Mail-Adresse');
    }

    /** Drossel pro Adresse: 3 Anfragen pro Stunde, egal von welchem Anschluss und egal ob es das Konto gibt. */
    public function testAnfragenSindProAdresseGedrosselt(): void
    {
        $this->jobsuchendenAnlegen('nutzer@example.org');

        foreach (['192.0.2.1', '192.0.2.2', '192.0.2.3'] as $ip) {
            $this->client->setServerParameter('REMOTE_ADDR', $ip);
            $this->anfragen('nutzer@example.org');
            self::assertResponseRedirects('/passwort-vergessen/gesendet');
        }

        $this->client->setServerParameter('REMOTE_ADDR', '192.0.2.4');
        // Groß/klein und Leerraum ergeben dieselbe Adresse.
        $this->anfragen(' Nutzer@Example.org ');
        self::assertResponseStatusCodeSame(429);
        self::assertSelectorTextContains('.hinweis.fehler', 'Zu viele Anfragen');
        self::assertCount(3, $this->asyncNachrichten(PasswortMailSenden::class));

        // Dieselbe Drossel für eine Adresse ohne Konto: Die Antwort verrät nichts.
        foreach (['192.0.2.5', '192.0.2.6', '192.0.2.7'] as $ip) {
            $this->client->setServerParameter('REMOTE_ADDR', $ip);
            $this->anfragen('niemand@example.org');
            self::assertResponseRedirects('/passwort-vergessen/gesendet');
        }
        $this->client->setServerParameter('REMOTE_ADDR', '192.0.2.8');
        $this->anfragen('niemand@example.org');
        self::assertResponseStatusCodeSame(429);

        // Eine andere Adresse geht weiter.
        $this->jobsuchendenAnlegen('andere@example.org');
        $this->anfragen('andere@example.org');
        self::assertResponseRedirects('/passwort-vergessen/gesendet');
    }

    /** Drossel pro IP: 5 Anfragen pro Stunde, egal für welche Adresse. */
    public function testAnfragenSindProIpGedrosselt(): void
    {
        $this->jobsuchendenAnlegen('nutzer@example.org');

        for ($i = 1; $i <= 5; ++$i) {
            $this->anfragen(\sprintf('adresse%d@example.org', $i));
            self::assertResponseRedirects('/passwort-vergessen/gesendet');
        }

        $this->anfragen('nutzer@example.org');
        self::assertResponseStatusCodeSame(429);
        self::assertSelectorTextContains('.hinweis.fehler', 'Zu viele Anfragen');
        self::assertCount(0, $this->asyncNachrichten(PasswortMailSenden::class));

        // Von einem anderen Anschluss geht es weiter.
        $this->client->setServerParameter('REMOTE_ADDR', '192.0.2.7');
        $this->anfragen('nutzer@example.org');
        self::assertResponseRedirects('/passwort-vergessen/gesendet');
        self::assertCount(1, $this->asyncNachrichten(PasswortMailSenden::class));
    }

    public function testLinkAusDerMailSetztDasPasswortZurueck(): void
    {
        $this->jobsuchendenAnlegen('nutzer@example.org');
        $link = $this->linkAnfragen('nutzer@example.org');

        // Der Abruf allein ändert nichts.
        $this->client->request('GET', $link);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h2', 'Neues Passwort');
        self::assertTrue($this->passwortGilt('nutzer@example.org', self::TEST_PASSWORT));

        $this->client->submitForm('Passwort speichern', ['passwort' => self::NEUES_PASSWORT, 'passwort_wiederholung' => self::NEUES_PASSWORT]);

        self::assertResponseRedirects('/anmelden');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.erfolg', 'Dein Passwort ist geändert');
        self::assertTrue($this->passwortGilt('nutzer@example.org', self::NEUES_PASSWORT));
        self::assertFalse($this->passwortGilt('nutzer@example.org', self::TEST_PASSWORT));

        // Angemeldet ist danach niemand; das alte Passwort gilt nicht mehr, das neue schon.
        $this->client->request('GET', '/');
        self::assertResponseRedirects('/anmelden');
        $this->anmelden('nutzer@example.org', self::TEST_PASSWORT);
        self::assertResponseRedirects('/anmelden');
        $this->anmelden('nutzer@example.org', self::NEUES_PASSWORT);
        self::assertResponseRedirects('/');
    }

    public function testDerLinkIstNurEinmalNutzbar(): void
    {
        $this->jobsuchendenAnlegen('nutzer@example.org');
        $link = $this->linkAnfragen('nutzer@example.org');
        $this->client->request('GET', $link);
        $this->client->submitForm('Passwort speichern', ['passwort' => self::NEUES_PASSWORT, 'passwort_wiederholung' => self::NEUES_PASSWORT]);
        self::assertResponseRedirects('/anmelden');

        $this->client->request('GET', $link);

        self::assertResponseStatusCodeSame(410);
        self::assertSelectorTextContains('h2', 'Dieser Link gilt nicht mehr');
        self::assertSelectorNotExists('input[name=passwort]');
    }

    /** Das Formular war noch offen, als der Link eingelöst wurde: Das zweite Absenden ändert nichts. */
    public function testZweitesAbsendenDesselbenLinksAendertNichts(): void
    {
        $this->jobsuchendenAnlegen('nutzer@example.org');
        $link = $this->linkAnfragen('nutzer@example.org');
        $formular = $this->client->request('GET', $link)->selectButton('Passwort speichern')->form();
        $this->client->submit($formular, ['passwort' => self::NEUES_PASSWORT, 'passwort_wiederholung' => self::NEUES_PASSWORT]);
        self::assertResponseRedirects('/anmelden');

        $this->client->submit($formular, ['passwort' => 'ein-ganz-anderes-passwort', 'passwort_wiederholung' => 'ein-ganz-anderes-passwort']);

        self::assertResponseStatusCodeSame(410);
        self::assertTrue($this->passwortGilt('nutzer@example.org', self::NEUES_PASSWORT));
    }

    public function testDerLinkGiltEineStunde(): void
    {
        self::mockTime('2026-12-12 10:00:00');
        $this->jobsuchendenAnlegen('nutzer@example.org');
        $link = $this->linkAnfragen('nutzer@example.org');
        // Das Formular wird vor dem Ablauf geladen, sein CSRF-Token ist also gültig.
        $formular = $this->client->request('GET', $link)->selectButton('Passwort speichern')->form();
        self::assertResponseIsSuccessful();

        self::mockTime('2026-12-12 11:00:01');
        $this->client->request('GET', $link);
        self::assertResponseStatusCodeSame(410);

        // Auch das Speichern scheitert am Ablauf, nicht am CSRF-Token.
        $this->client->submit($formular, ['passwort' => self::NEUES_PASSWORT, 'passwort_wiederholung' => self::NEUES_PASSWORT]);
        self::assertResponseStatusCodeSame(410);
        self::assertTrue($this->passwortGilt('nutzer@example.org', self::TEST_PASSWORT));
    }

    public function testEinNeuerLinkMachtDenAelterenUngueltig(): void
    {
        $this->jobsuchendenAnlegen('nutzer@example.org');
        $alt = $this->linkAnfragen('nutzer@example.org');
        $neu = $this->linkAnfragen('nutzer@example.org');

        $this->client->request('GET', $alt);
        self::assertResponseStatusCodeSame(410);

        $this->client->request('GET', $neu);
        self::assertResponseIsSuccessful();
    }

    public function testUnbekanntesTokenIstUngueltig(): void
    {
        $this->client->request('GET', '/passwort-zuruecksetzen/gibt-es-nicht');

        self::assertResponseStatusCodeSame(410);
    }

    public function testNeuesPasswortBrauchtMindestens12Zeichen(): void
    {
        $this->jobsuchendenAnlegen('nutzer@example.org');
        $link = $this->linkAnfragen('nutzer@example.org');
        $this->client->request('GET', $link);

        $this->client->submitForm('Passwort speichern', ['passwort' => 'elf-zeichen', 'passwort_wiederholung' => 'elf-zeichen']);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.hinweis.fehler', 'mindestens 12 Zeichen');
        self::assertTrue($this->passwortGilt('nutzer@example.org', self::TEST_PASSWORT));

        // Der Link ist dadurch nicht verbraucht.
        $this->client->submitForm('Passwort speichern', ['passwort' => 'zwoelfzeiche', 'passwort_wiederholung' => 'zwoelfzeiche']);
        self::assertResponseRedirects('/anmelden');
        self::assertTrue($this->passwortGilt('nutzer@example.org', 'zwoelfzeiche'));
    }

    public function testWiederholungMussUebereinstimmen(): void
    {
        $this->jobsuchendenAnlegen('nutzer@example.org');
        $link = $this->linkAnfragen('nutzer@example.org');
        $this->client->request('GET', $link);

        $this->client->submitForm('Passwort speichern', ['passwort' => self::NEUES_PASSWORT, 'passwort_wiederholung' => 'etwas-ganz-anderes']);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.hinweis.fehler', 'stimmen nicht überein');
        self::assertTrue($this->passwortGilt('nutzer@example.org', self::TEST_PASSWORT));
    }

    public function testZuruecksetzenBrauchtEinGueltigesCsrfToken(): void
    {
        $this->jobsuchendenAnlegen('nutzer@example.org');
        $link = $this->linkAnfragen('nutzer@example.org');

        $this->client->request('POST', $link, ['passwort' => self::NEUES_PASSWORT, 'passwort_wiederholung' => self::NEUES_PASSWORT, '_token' => 'falsch']);

        self::assertResponseStatusCodeSame(403);
        self::assertTrue($this->passwortGilt('nutzer@example.org', self::TEST_PASSWORT));
    }

    /** Wer auf einem anderen Gerät angemeldet ist, ist es nach dem Zurücksetzen nicht mehr. */
    public function testNachDemZuruecksetzenSindBestehendeSitzungenUngueltig(): void
    {
        $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->anmelden('nutzer@example.org', self::TEST_PASSWORT);
        $this->client->request('GET', '/einstellungen');
        self::assertResponseIsSuccessful();
        $sitzung = $this->client->getCookieJar()->all();
        self::assertNotEmpty($sitzung);

        // Ein anderer Browser ohne diese Sitzung setzt das Passwort zurück.
        $this->client->getCookieJar()->clear();
        $link = $this->linkAnfragen('nutzer@example.org');
        $this->client->request('GET', $link);
        $this->client->submitForm('Passwort speichern', ['passwort' => self::NEUES_PASSWORT, 'passwort_wiederholung' => self::NEUES_PASSWORT]);
        self::assertResponseRedirects('/anmelden');

        // Zurück in der alten Sitzung
        $this->client->getCookieJar()->clear();
        foreach ($sitzung as $cookie) {
            $this->client->getCookieJar()->set($cookie);
        }
        $this->client->request('GET', '/einstellungen');

        self::assertResponseRedirects('/anmelden');
    }

    /** Die Sitzungen anderer Konten bleiben. */
    public function testSitzungenAndererKontenBleiben(): void
    {
        $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->jobsuchendenAnlegen('andere@example.org');
        $this->anmelden('andere@example.org', self::TEST_PASSWORT);
        $sitzung = $this->client->getCookieJar()->all();

        $this->client->getCookieJar()->clear();
        $link = $this->linkAnfragen('nutzer@example.org');
        $this->client->request('GET', $link);
        $this->client->submitForm('Passwort speichern', ['passwort' => self::NEUES_PASSWORT, 'passwort_wiederholung' => self::NEUES_PASSWORT]);

        $this->client->getCookieJar()->clear();
        foreach ($sitzung as $cookie) {
            $this->client->getCookieJar()->set($cookie);
        }
        $this->client->request('GET', '/einstellungen');

        self::assertResponseIsSuccessful();
    }
}
