<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Jobsuchender;
use App\Entity\LlmVerbrauch;
use App\Entity\LlmZweck;
use App\Repository\JobsuchenderRepository;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\LlmBauen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Kontenliste für Admins (#195, Konzept § 4.7): alle bestätigten Konten außerhalb der Löschfrist mit Zustand des
 * API-Keys, LLM-Calls und „zuletzt aktiv“.
 */
final class KontenControllerTest extends WebTestCase
{
    use TestzustandZuruecksetzen;
    use JobsuchendeAnlegen;
    use LlmBauen;
    use ClockSensitiveTrait;

    private const string JETZT = '2026-12-14 10:00:00';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        self::mockTime(new \DateTimeImmutable(self::JETZT, new \DateTimeZone('Europe/Berlin')));
    }

    public function testOhneAnmeldungGehtEsZurAnmeldung(): void
    {
        $this->client->request('GET', '/konten');

        self::assertResponseRedirects('/anmelden');
    }

    public function testOhneAdminRolleGibtEs403(): void
    {
        $this->client->loginUser($this->jobsuchendenAnlegen('nutzer@example.org'));

        $this->client->request('GET', '/konten');

        self::assertResponseStatusCodeSame(403);
    }

    public function testNavigationVerlinktDieKontenlisteNurFuerAdmins(): void
    {
        $this->client->loginUser($this->jobsuchendenAnlegen('nutzer@example.org'));
        $this->client->request('GET', '/');
        self::assertSelectorNotExists('.navigation a[href="/konten"]');

        $this->client->loginUser($this->jobsuchendenAnlegen('admin@example.org', istAdmin: true));
        $this->client->request('GET', '/');
        $this->client->clickLink('Konten');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Konten');
    }

    public function testListetBestaetigteKontenAusserhalbDerLoeschfristMitKeyZustandUndCalls(): void
    {
        $admin = $this->jobsuchendenAnlegen('admin@example.org', istAdmin: true);
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $bert = $this->jobsuchendenAnlegen('bert@example.org');
        $carl = $this->jobsuchendenAnlegen('carl@example.org');
        $dora = $this->jobsuchendenAnlegen('dora@example.org');
        $emil = $this->jobsuchendenAnlegen('emil@example.org');

        $this->apiKeyHinterlegen($anna);
        $this->apiKeyHinterlegen($carl);
        $this->apiKeyAlsUngueltigMarkieren($carl, new \DateTimeImmutable('2026-12-13 12:00'));
        $this->apiKeyHinterlegen($emil);

        $em = self::getContainer()->get(EntityManagerInterface::class);
        // Frida ist unbestätigt, Dora und Emil sind in der Löschfrist: beide erscheinen nicht.
        $unbestaetigt = new Jobsuchender('frida@example.org', new \DateTimeImmutable('2026-12-13 09:00'));
        $em->persist($unbestaetigt);
        $emil->loeschungBeantragen(new \DateTimeImmutable('2026-12-12 10:00'));
        $dora->loeschungBeantragen(new \DateTimeImmutable('2026-12-13 10:00'));
        $anna->alsAktivVermerken(new \DateTimeImmutable('2026-12-10 18:00', new \DateTimeZone('Europe/Berlin')));
        $em->flush();

        // Anna: 2 Calls heute, 1 vor 20 Tagen, 1 vor 40 Tagen; Carl: 1 vor 3 Tagen; Emil: 1 heute
        $this->call($anna, '2026-12-14 08:00');
        $this->call($anna, '2026-12-14 00:10');
        $this->call($anna, '2026-11-24 12:00');
        $this->call($anna, '2026-11-04 12:00');
        $this->call($carl, '2026-12-11 12:00');
        $this->call($emil, '2026-12-14 09:00');

        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/konten');

        self::assertResponseIsSuccessful();
        self::assertSame(
            ['admin@example.org', 'anna@example.org', 'bert@example.org', 'carl@example.org'],
            $crawler->filter('#konten tbody tr')->each(static fn (Crawler $zeile): string => trim($zeile->filter('.email')->text())),
        );

        $zeile = static fn (string $email): Crawler => $crawler->filter(\sprintf('#konten tbody tr[data-email="%s"]', $email));

        self::assertSame('ja', trim($zeile('admin@example.org')->filter('.admin')->text()));
        self::assertSame('nein', trim($zeile('anna@example.org')->filter('.admin')->text()));

        self::assertSame('hinterlegt', trim($zeile('anna@example.org')->filter('.api-key')->text()));
        self::assertSame('fehlt', trim($zeile('bert@example.org')->filter('.api-key')->text()));
        self::assertSame('ungültig', trim($zeile('carl@example.org')->filter('.api-key')->text()));

        self::assertSame('2', trim($zeile('anna@example.org')->filter('.calls-heute')->text()));
        self::assertSame('3', trim($zeile('anna@example.org')->filter('.calls-30-tage')->text()));
        self::assertSame('0', trim($zeile('carl@example.org')->filter('.calls-heute')->text()));
        self::assertSame('1', trim($zeile('carl@example.org')->filter('.calls-30-tage')->text()));
        self::assertSame('0', trim($zeile('bert@example.org')->filter('.calls-30-tage')->text()));

        self::assertSame('10.12.2026', trim($zeile('anna@example.org')->filter('.zuletzt-aktiv')->text()));
        self::assertSame('unbekannt', trim($zeile('bert@example.org')->filter('.zuletzt-aktiv')->text()));
        // Der Admin hat gerade die Seite geöffnet.
        self::assertSame('14.12.2026', trim($zeile('admin@example.org')->filter('.zuletzt-aktiv')->text()));

        self::assertSame($anna->getRegistriertAm()->format('d.m.Y'), trim($zeile('anna@example.org')->filter('.registriert')->text()));

        // Nie der Key, auch nicht seine letzten 4 Zeichen
        $inhalt = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString(self::TEST_API_KEY, $inhalt);
        self::assertStringNotContainsString(substr(self::TEST_API_KEY, -4), $inhalt);
    }

    public function testJedeAngemeldeteAnfrageSetztZuletztAktivHoechstensEinmalAmTag(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        self::assertNull($anna->getZuletztAktiv());
        $id = (int) $anna->getId();

        $this->client->loginUser($anna);
        $this->client->request('GET', '/einstellungen');
        self::assertResponseIsSuccessful();

        self::assertSame('2026-12-14', $this->zuletztAktivInDerDatenbank($id));
        $stand = $this->zeilenversion($id);

        // Weitere Anfragen am selben Tag schreiben die Zeile nicht noch einmal.
        self::mockTime(new \DateTimeImmutable('2026-12-14 23:59:00', new \DateTimeZone('Europe/Berlin')));
        $this->client->request('GET', '/einstellungen');
        $this->client->request('GET', '/suchprofile');
        self::assertSame($stand, $this->zeilenversion($id));

        // Am nächsten Tag (Europe/Berlin) wieder genau einmal.
        self::mockTime(new \DateTimeImmutable('2026-12-14 23:30:00', new \DateTimeZone('UTC')));
        $this->client->request('GET', '/einstellungen');
        self::assertSame('2026-12-15', $this->zuletztAktivInDerDatenbank($id));
        $stand = $this->zeilenversion($id);
        $this->client->request('GET', '/einstellungen');
        self::assertSame($stand, $this->zeilenversion($id));
    }

    public function testAbgemeldeteAnfragenSetzenNichts(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');

        $this->client->request('GET', '/anmelden');

        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertNull(self::getContainer()->get(JobsuchenderRepository::class)->find($anna->getId())?->getZuletztAktiv());
    }

    private function call(Jobsuchender $jobsuchender, string $berlinerZeit): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist(new LlmVerbrauch($jobsuchender, LlmZweck::Bewerten, 'claude-haiku-5-5', 100, 10, new \DateTimeImmutable($berlinerZeit, new \DateTimeZone('Europe/Berlin'))));
        $em->flush();
    }

    private function zuletztAktivInDerDatenbank(int $id): ?string
    {
        $wert = self::getContainer()->get(EntityManagerInterface::class)->getConnection()
            ->fetchOne('SELECT zuletzt_aktiv FROM jobsuchender WHERE id = ?', [$id]);

        if (false === $wert || null === $wert) {
            return null;
        }
        self::assertIsString($wert);

        return $wert;
    }

    /**
     * `xmin` ändert sich in PostgreSQL mit jedem UPDATE der Zeile, auch wenn sich kein Wert ändert.
     */
    private function zeilenversion(int $id): string
    {
        $wert = self::getContainer()->get(EntityManagerInterface::class)->getConnection()
            ->fetchOne('SELECT xmin::text FROM jobsuchender WHERE id = ?', [$id]);
        self::assertIsString($wert);

        return $wert;
    }
}
