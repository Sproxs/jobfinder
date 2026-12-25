<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Jobsuchender;
use App\Service\Konto\Mailversand;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\MailversandAttrappe;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Tagesmail in den Einstellungen (Konzept § 4.8, #260): ein/aus, Standard aus, feste Uhrzeit, Tage und Mindest-Score,
 * „zuletzt geprüft“ und „letzte Tagesmail am“, Hinweis ohne eingerichteten Mailversand.
 */
final class TagesmailEinstellungControllerTest extends WebTestCase
{
    use TestzustandZuruecksetzen;
    use JobsuchendeAnlegen;
    use ClockSensitiveTrait;

    private KernelBrowser $client;

    /** Zeitzone von PHP vor dem Test; die CI läuft in UTC, Container und Server in Europe/Berlin (docker/php/php.ini) */
    private string $zeitzoneVorher;

    protected function setUp(): void
    {
        // Die Tagesmail rechnet in Europe/Berlin, die Zeitpunkte in der Datenbank stehen in der Zeitzone von PHP: wie
        // in Produktion beides Europe/Berlin, damit die Uhrzeiten der Tests eindeutig sind.
        $this->zeitzoneVorher = date_default_timezone_get();
        date_default_timezone_set('Europe/Berlin');
        $this->client = static::createClient();
        $this->client->disableReboot();
        self::mockTime(new \DateTimeImmutable('2026-12-25 09:30:00'));
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        date_default_timezone_set($this->zeitzoneVorher);
    }

    public function testStandardIstAusMitFestenWertenUndOhnePruefung(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        self::assertFalse($anna->istTagesmailEingeschaltet());
        $this->client->loginUser($anna);

        $this->client->request('GET', '/einstellungen');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#tagesmail .tagesmail-aus', 'Tagesmail aus');
        self::assertSelectorTextContains('#tagesmail', '7 Uhr');
        self::assertSelectorTextContains('#tagesmail', 'Tage alle');
        self::assertSelectorTextContains('#tagesmail', 'Mindest-Score 70');
        self::assertSelectorTextContains('#tagesmail .tagesmail-zuletzt-geprueft', 'noch nie');
        self::assertSelectorTextContains('#tagesmail .letzte-tagesmail', 'noch keine');
        self::assertSelectorNotExists('#tagesmail .tagesmail-ohne-mailversand');
        self::assertSelectorExists('#tagesmail button:contains("Tagesmail einschalten")');
    }

    public function testEinUndAusschalten(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->client->loginUser($anna);
        $this->client->request('GET', '/einstellungen');

        $this->client->submitForm('Tagesmail einschalten');

        self::assertResponseRedirects('/einstellungen#tagesmail', 303);
        self::assertEquals(new \DateTimeImmutable('2026-12-25 09:30:00'), $this->neuGeladen($anna)->getTagesmailEingeschaltetAm());
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.erfolg', 'frühestens morgen um 7 Uhr');
        self::assertSelectorTextContains('#tagesmail .tagesmail-an', 'eingeschaltet seit 25.12.2026, 09:30 Uhr');

        self::mockTime(new \DateTimeImmutable('2026-12-25 10:00:00'));
        $this->client->submitForm('Tagesmail ausschalten');

        self::assertResponseRedirects('/einstellungen#tagesmail', 303);
        self::assertNull($this->neuGeladen($anna)->getTagesmailEingeschaltetAm());
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.erfolg', 'Tagesmail ausgeschaltet');
        self::assertSelectorTextContains('#tagesmail .tagesmail-aus', 'Tagesmail aus');
    }

    public function testVorSiebenUhrEingeschaltetKommtDieErsteHeute(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-12-25 06:15:00'));
        $this->client->loginUser($this->jobsuchendenAnlegen('anna@example.org'));
        $this->client->request('GET', '/einstellungen');

        $this->client->submitForm('Tagesmail einschalten');
        $this->client->followRedirect();

        self::assertSelectorTextContains('.hinweis.erfolg', 'frühestens heute um 7 Uhr');
    }

    /**
     * Erneutes Einschalten (etwa aus einem zweiten Tab) verschiebt den Zeitpunkt nicht: Sonst gingen Treffer verloren.
     */
    public function testErneutesEinschaltenBehaeltDenZeitpunkt(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->client->loginUser($anna);
        $this->client->request('GET', '/einstellungen');
        $formular = $this->client->getCrawler()->selectButton('Tagesmail einschalten')->form();
        $this->client->submit($formular);
        $this->client->followRedirect();

        self::mockTime(new \DateTimeImmutable('2026-12-25 11:00:00'));
        $this->client->submit($formular);

        self::assertEquals(new \DateTimeImmutable('2026-12-25 09:30:00'), $this->neuGeladen($anna)->getTagesmailEingeschaltetAm());
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.erfolg', 'schon eingeschaltet');
    }

    public function testZeigtZuletztGeprueftUndLetzteTagesmail(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $anna->tagesmailEinschalten(new \DateTimeImmutable('2026-12-20 10:00:00'));
        $anna->tagesmailGeprueft(new \DateTimeImmutable('2026-12-24 07:00:12'), true);
        $anna->tagesmailGeprueft(new \DateTimeImmutable('2026-12-25 07:00:08'), false);
        $this->em()->flush();
        $this->client->loginUser($anna);

        $this->client->request('GET', '/einstellungen');

        self::assertSelectorTextContains('#tagesmail .tagesmail-zuletzt-geprueft', '25.12.2026, 07:00 Uhr');
        self::assertSelectorTextContains('#tagesmail .letzte-tagesmail', '24.12.2026, 07:00 Uhr');
    }

    public function testOhneMailversandSagenDieEinstellungenDas(): void
    {
        self::getContainer()->set(Mailversand::class, new MailversandAttrappe(false));
        $this->client->loginUser($this->jobsuchendenAnlegen('anna@example.org'));

        $this->client->request('GET', '/einstellungen');

        self::assertSelectorTextContains('#tagesmail .tagesmail-ohne-mailversand', 'Mailversand ist auf diesem Jobfinder nicht eingerichtet');
    }

    public function testOhneGueltigesTokenWirdNichtsGeschaltet(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->client->loginUser($anna);

        $this->client->request('POST', '/einstellungen/tagesmail', ['_token' => 'falsch', 'eingeschaltet' => '1']);

        self::assertResponseStatusCodeSame(403);
        self::assertNull($this->neuGeladen($anna)->getTagesmailEingeschaltetAm());
    }

    private function neuGeladen(Jobsuchender $jobsuchender): Jobsuchender
    {
        $this->em()->clear();
        $neu = $this->em()->find(Jobsuchender::class, $jobsuchender->getId());
        self::assertNotNull($neu);

        return $neu;
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
