<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Repository\JobsuchenderRepository;
use App\Repository\KontoLinkRepository;
use App\Service\Konto\PasswortZuruecksetzung;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * „Passwort ändern“ in den Einstellungen (#138, Konzept § 4.1, ADR 0007 E3).
 */
final class EinstellungenPasswortTest extends WebTestCase
{
    use TestzustandZuruecksetzen;
    use JobsuchendeAnlegen;

    private const string NEUES_PASSWORT = 'das-neue-passwort';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    private function anmelden(string $email, string $passwort): void
    {
        $this->client->request('GET', '/anmelden');
        $this->client->submitForm('Anmelden', ['email' => $email, 'passwort' => $passwort]);
        self::assertResponseRedirects('/');
    }

    private function passwortGilt(string $email, string $passwort): bool
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $jobsuchender = self::getContainer()->get(JobsuchenderRepository::class)->findeMitEmail($email);
        self::assertNotNull($jobsuchender);

        return self::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($jobsuchender, $passwort);
    }

    /**
     * @param array<string, string> $felder
     */
    private function passwortAendern(array $felder = []): void
    {
        $this->client->request('GET', '/einstellungen');
        $this->client->submitForm('Passwort ändern', $felder + [
            'altes_passwort' => self::TEST_PASSWORT,
            'neues_passwort' => self::NEUES_PASSWORT,
            'neues_passwort_wiederholung' => self::NEUES_PASSWORT,
        ]);
    }

    public function testPasswortAendernMitAltemUndNeuemPasswort(): void
    {
        $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->anmelden('nutzer@example.org', self::TEST_PASSWORT);

        $this->client->request('GET', '/einstellungen');
        self::assertSelectorTextContains('#passwort h2', 'Passwort ändern');
        self::assertSelectorExists('#passwort input[type=password][name=altes_passwort][autocomplete=current-password]');
        self::assertSelectorExists('#passwort input[type=password][name=neues_passwort][autocomplete=new-password]');

        $this->passwortAendern();

        self::assertResponseRedirects('/einstellungen', 303);
        self::assertTrue($this->passwortGilt('nutzer@example.org', self::NEUES_PASSWORT));
        self::assertFalse($this->passwortGilt('nutzer@example.org', self::TEST_PASSWORT));

        // Die eigene Sitzung bleibt angemeldet.
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.hinweis.erfolg', 'Dein Passwort ist geändert');
    }

    public function testPasswortAendernMitFalschemAltenPasswortAendertNichts(): void
    {
        $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->anmelden('nutzer@example.org', self::TEST_PASSWORT);

        $this->passwortAendern(['altes_passwort' => 'das-falsche-passwort']);

        self::assertResponseRedirects('/einstellungen#passwort', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.fehler', 'Das alte Passwort stimmt nicht');
        self::assertTrue($this->passwortGilt('nutzer@example.org', self::TEST_PASSWORT));
    }

    public function testNeuesPasswortBrauchtMindestens12Zeichen(): void
    {
        $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->anmelden('nutzer@example.org', self::TEST_PASSWORT);

        $this->passwortAendern(['neues_passwort' => 'elf-zeichen', 'neues_passwort_wiederholung' => 'elf-zeichen']);

        self::assertResponseRedirects('/einstellungen#passwort', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.fehler', 'mindestens 12 Zeichen');
        self::assertTrue($this->passwortGilt('nutzer@example.org', self::TEST_PASSWORT));
    }

    public function testNeuesPasswortMussZweimalGleichEingegebenWerden(): void
    {
        $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->anmelden('nutzer@example.org', self::TEST_PASSWORT);

        $this->passwortAendern(['neues_passwort_wiederholung' => 'etwas-ganz-anderes']);

        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.fehler', 'stimmen nicht überein');
        self::assertTrue($this->passwortGilt('nutzer@example.org', self::TEST_PASSWORT));
    }

    public function testPasswortAendernBrauchtEinGueltigesCsrfToken(): void
    {
        $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->anmelden('nutzer@example.org', self::TEST_PASSWORT);

        $this->client->request('POST', '/einstellungen/passwort', [
            '_token' => 'falsch',
            'altes_passwort' => self::TEST_PASSWORT,
            'neues_passwort' => self::NEUES_PASSWORT,
            'neues_passwort_wiederholung' => self::NEUES_PASSWORT,
        ]);

        self::assertResponseStatusCodeSame(403);
        self::assertTrue($this->passwortGilt('nutzer@example.org', self::TEST_PASSWORT));
    }

    public function testPasswortAendernGehtNurAngemeldet(): void
    {
        $this->jobsuchendenAnlegen('nutzer@example.org');

        $this->client->request('POST', '/einstellungen/passwort', [
            'altes_passwort' => self::TEST_PASSWORT,
            'neues_passwort' => self::NEUES_PASSWORT,
            'neues_passwort_wiederholung' => self::NEUES_PASSWORT,
        ]);

        self::assertResponseRedirects('/anmelden');
        self::assertTrue($this->passwortGilt('nutzer@example.org', self::TEST_PASSWORT));
    }

    /** Geändert wird nur das eigene Passwort. */
    public function testPasswortAendernLaesstAndereKontenUnberuehrt(): void
    {
        $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->jobsuchendenAnlegen('andere@example.org');
        $this->anmelden('nutzer@example.org', self::TEST_PASSWORT);

        $this->passwortAendern();

        self::assertTrue($this->passwortGilt('andere@example.org', self::TEST_PASSWORT));
    }

    /** Sitzungen auf anderen Geräten enden mit dem neuen Passwort, die eigene bleibt. */
    public function testPasswortAendernBeendetAndereSitzungenDesKontos(): void
    {
        $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->anmelden('nutzer@example.org', self::TEST_PASSWORT);
        $andereSitzung = $this->client->getCookieJar()->all();
        $this->client->getCookieJar()->clear();
        $this->anmelden('nutzer@example.org', self::TEST_PASSWORT);

        $this->passwortAendern();
        $this->client->request('GET', '/einstellungen');
        self::assertResponseIsSuccessful();

        $this->client->getCookieJar()->clear();
        foreach ($andereSitzung as $cookie) {
            $this->client->getCookieJar()->set($cookie);
        }
        $this->client->request('GET', '/einstellungen');
        self::assertResponseRedirects('/anmelden');
    }

    /** Ein offener Link „Passwort zurücksetzen“ gilt nach dem Ändern nicht mehr. */
    public function testPasswortAendernMachtOffeneLinksZumZuruecksetzenUngueltig(): void
    {
        $this->jobsuchendenAnlegen('nutzer@example.org');
        self::getContainer()->get(PasswortZuruecksetzung::class)->anfragen('nutzer@example.org');
        self::assertSame(1, self::getContainer()->get(KontoLinkRepository::class)->count());
        $this->anmelden('nutzer@example.org', self::TEST_PASSWORT);

        $this->passwortAendern();

        self::assertSame(0, self::getContainer()->get(KontoLinkRepository::class)->count());
    }
}
