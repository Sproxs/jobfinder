<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Anzeige;
use App\Entity\QuellenLauf;
use App\Entity\QuellenLaufArt;
use App\Entity\Stelle;
use App\Entity\Suchprofil;
use App\Message\Heartbeat;
use App\Repository\EinstellungRepository;
use App\Service\Status\Speicherplatz;
use App\Service\Suchprofil\SuchprofilAngaben;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\SpeicherplatzAttrappe;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Auslastung auf der Statusseite (#136, Konzept § 4.7, ADR 0007, E7): Ampel oben, darunter Warteschlange, BA-Läufe,
 * Umfang und Speicherplatz.
 */
final class StatusAuslastungTest extends WebTestCase
{
    use TestzustandZuruecksetzen;
    use JobsuchendeAnlegen;
    use ClockSensitiveTrait;

    private const int GB = 1024 * 1024 * 1024;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        // in der Zeitzone von PHP, wie die Zeitpunkte der Läufe; so laufen die Tests in jeder Zeitzone gleich
        self::mockTime(new \DateTimeImmutable('2026-11-25 10:00:00'));
    }

    private function statusseite(?int $frei = 50 * self::GB, bool $mitHeartbeat = true): Crawler
    {
        if ($mitHeartbeat) {
            self::getContainer()->get(EinstellungRepository::class)->setzen(Heartbeat::EINSTELLUNG, (new \DateTimeImmutable('2026-11-25 09:57:00'))->format(\DATE_ATOM));
        }
        $this->client->loginUser($this->jobsuchendenAnlegen('admin@example.org', istAdmin: true));
        self::getContainer()->set(Speicherplatz::class, new SpeicherplatzAttrappe($frei));

        $crawler = $this->client->request('GET', '/status');
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    /**
     * Der Doctrine-Transport speichert seine Zeitpunkte in UTC; die Angabe hier ist Ortszeit (Zeitzone von PHP).
     */
    private function messageAnlegen(string $faelligAb, ?string $inArbeitSeit = null): void
    {
        $utc = new \DateTimeZone('UTC');
        $faelligAbUtc = (new \DateTimeImmutable($faelligAb))->setTimezone($utc)->format('Y-m-d H:i:s');
        self::getContainer()->get(Connection::class)->insert('messenger_messages', [
            'body' => '{}',
            'headers' => '{}',
            'queue_name' => 'default',
            'created_at' => $faelligAbUtc,
            'available_at' => $faelligAbUtc,
            'delivered_at' => null === $inArbeitSeit ? null : (new \DateTimeImmutable($inArbeitSeit))->setTimezone($utc)->format('Y-m-d H:i:s'),
        ]);
    }

    private function laufAnlegen(string $gestartet, ?string $beendet, QuellenLaufArt $art = QuellenLaufArt::Regulaer): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $lauf = new QuellenLauf('ba', $art, 'was=PHP', new \DateTimeImmutable($gestartet), 'schluessel');
        if (null !== $beendet) {
            $lauf->beenden(new \DateTimeImmutable($beendet), abgerufen: 1, neu: 0, aktualisiert: 1, vollstaendig: true);
        }
        $em->persist($lauf);
        $em->flush();
    }

    private static function text(Crawler $crawler, string $selektor): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $crawler->filter($selektor)->text()));
    }

    public function testAmpelStehtObenUndIstOhneAuffaelligkeitenGruen(): void
    {
        $crawler = $this->statusseite();

        self::assertCount(1, $crawler->filter('h1 + #ampel'), 'die Ampel folgt direkt auf die Überschrift');
        self::assertSelectorExists('#ampel[data-ampel="gruen"].hinweis.erfolg');
        self::assertSelectorTextContains('#ampel .ampel-stand', 'Auslastung: Grün');
        self::assertSelectorNotExists('#ampel .ampel-gruende');
        self::assertSelectorExists('#ampel a[href="#auslastung"]');
    }

    public function testOhneHeartbeatIstDieAmpelRot(): void
    {
        $this->statusseite(mitHeartbeat: false);

        self::assertSelectorExists('#ampel[data-ampel="rot"].hinweis.fehler');
        self::assertSelectorTextContains('#ampel .ampel-stand', 'Auslastung: Rot');
        self::assertSelectorTextContains('#ampel .ampel-gruende li[data-ampel="rot"]', 'Heartbeat überfällig');
    }

    public function testWarteschlangeZeigtWartendeAlterUndMessagesFuerSpaeterGetrennt(): void
    {
        $this->messageAnlegen('2026-11-25 09:40:00');
        $this->messageAnlegen('2026-11-25 09:59:00');
        // wartet am Tageslimit bis 00:00
        $this->messageAnlegen('2026-11-26 00:00:00');

        $crawler = $this->statusseite();

        $zeile = '#warteschlange tr[data-transport="async"]';
        self::assertSame('async', self::text($crawler, $zeile.' td:first-child'));
        self::assertSame('2', self::text($crawler, $zeile.' .wartend'));
        self::assertSame('20 Min.', self::text($crawler, $zeile.' .aelteste'));
        self::assertSame('1', self::text($crawler, $zeile.' .spaeter'));
        self::assertSame('26.11.2026 00:00', self::text($crawler, $zeile.' .naechste'));
        self::assertSelectorExists('#ampel[data-ampel="gelb"].hinweis.warnung');
        self::assertSelectorTextContains('#ampel .ampel-gruende li[data-ampel="gelb"]', 'Die älteste wartende Message wartet seit 20 Min.');
    }

    public function testMessageInArbeitStehtGetrenntUndIstKeinStau(): void
    {
        // der Worker arbeitet seit 08:01 an einer einzigen langen Message, sonst wartet nichts
        $this->messageAnlegen('2026-11-25 08:00:00', inArbeitSeit: '2026-11-25 08:01:00');

        $crawler = $this->statusseite();

        $zeile = '#warteschlange tr[data-transport="async"]';
        self::assertSame('0', self::text($crawler, $zeile.' .wartend'));
        self::assertSame('–', self::text($crawler, $zeile.' .aelteste'));
        self::assertSame('1', self::text($crawler, $zeile.' .in-arbeit'));
        self::assertSame('1 Std. 59 Min.', self::text($crawler, $zeile.' .in-arbeit-seit'));
        self::assertSelectorExists('#ampel[data-ampel="gruen"]');
        self::assertSelectorNotExists('#ampel .ampel-gruende');
    }

    public function testOhneMessageInArbeitStehtKeineDauer(): void
    {
        $this->messageAnlegen('2026-11-25 09:59:00');

        $crawler = $this->statusseite();

        self::assertSame('0', self::text($crawler, '#warteschlange .in-arbeit'));
        self::assertSame('–', self::text($crawler, '#warteschlange .in-arbeit-seit'));
    }

    public function testMessagesFuerSpaeterSindKeinStau(): void
    {
        $this->messageAnlegen('2026-11-26 00:00:00');

        $crawler = $this->statusseite();

        self::assertSame('0', self::text($crawler, '#warteschlange .wartend'));
        self::assertSame('–', self::text($crawler, '#warteschlange .aelteste'));
        self::assertSame('1', self::text($crawler, '#warteschlange .spaeter'));
        self::assertSelectorExists('#ampel[data-ampel="gruen"]');
    }

    public function testBaLaeufeMitLaufzeitTaktUndZahlDerAbfragen(): void
    {
        $this->laufAnlegen('2026-11-25 04:30:00', '2026-11-25 04:40:00');
        $this->laufAnlegen('2026-11-25 04:30:00', '2026-11-25 05:18:00');
        $this->laufAnlegen('2026-11-21 03:00:00', '2026-11-21 05:30:00', QuellenLaufArt::VollAbgleich);

        $crawler = $this->statusseite();

        self::assertSame('alle 4 Std.', self::text($crawler, '#ba-laeufe .takt'));
        self::assertSame('gestartet 25.11.2026 04:30 Uhr, 2 Abfragen, Laufzeit 48 Min. (20 % des Takts)', self::text($crawler, '#ba-laeufe .regulaer'));
        self::assertSame('gestartet 21.11.2026 03:00 Uhr, 1 Abfrage, Laufzeit 2 Std. 30 Min.', self::text($crawler, '#ba-laeufe .voll-abgleich'));
        self::assertSelectorNotExists('#ba-laeufe .regulaer-offen');
        self::assertSelectorNotExists('#ba-laeufe .voll-abgleich-offen');
        self::assertSelectorExists('#ampel[data-ampel="gruen"]');
    }

    public function testEinOffenerLaufStehtEigensUndZaehltFuerDieAmpel(): void
    {
        $this->laufAnlegen('2026-11-25 00:30:00', '2026-11-25 00:40:00');
        $this->laufAnlegen('2026-11-25 04:30:00', '2026-11-25 04:31:00');
        $this->laufAnlegen('2026-11-25 04:30:00', null);

        $crawler = $this->statusseite();

        self::assertSame('gestartet 25.11.2026 00:30 Uhr, 1 Abfrage, Laufzeit 10 Min. (4 % des Takts)', self::text($crawler, '#ba-laeufe .regulaer'));
        self::assertSame('gestartet 25.11.2026 04:30 Uhr, 1 von 2 Abfragen fertig, bisher 5 Std. 30 Min. (138 % des Takts)', self::text($crawler, '#ba-laeufe .regulaer-offen'));
        self::assertSelectorTextContains('#ampel[data-ampel="rot"] .ampel-gruende', 'länger als der Takt (4 Std.)');
    }

    public function testOhneLaeufeStehtDasDa(): void
    {
        $crawler = $this->statusseite();

        self::assertSame('noch keiner abgeschlossen', self::text($crawler, '#ba-laeufe .regulaer'));
        self::assertSame('noch keiner abgeschlossen', self::text($crawler, '#ba-laeufe .voll-abgleich'));
    }

    public function testUmfangUndSpeicherplatz(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $nutzer = $this->jobsuchendenAnlegen('nutzer@example.org');
        $am = new \DateTimeImmutable('2026-11-20 10:00:00');
        $angaben = new SuchprofilAngaben();
        $angaben->name = 'Profil';
        $angaben->aktiv = true;
        $angaben->keywords = ['PHP', 'Symfony', 'Laravel'];
        $angaben->umkreisKm = 25;
        $suchprofil = new Suchprofil($nutzer, $am);
        $suchprofil->aendern($angaben, $am);
        $nutzer->setWohnort('München', 48.137, 11.575);
        $em->persist($suchprofil);
        $stelle = new Stelle('Muster GmbH', 'Entwicklerin', $am);
        $em->persist($stelle);
        $em->persist(new Anzeige($stelle, 'ba', 'A-1', $am));
        $em->flush();

        $crawler = $this->statusseite(frei: 12 * self::GB);

        self::assertSame('2', self::text($crawler, '#umfang .jobsuchende'), 'der Admin zählt mit');
        self::assertSame('1', self::text($crawler, '#umfang .suchprofile'));
        self::assertSame('3', self::text($crawler, '#umfang .ba-abfragen'));
        self::assertSame('1', self::text($crawler, '#umfang .stellen'));
        self::assertSelectorTextContains('#umfang', 'Stellen mit aktiver Anzeige');
        self::assertSame('12,0 GB', self::text($crawler, '#speicherplatz .frei'));
        self::assertMatchesRegularExpression('/^\d+,\d (MB|GB)$/', self::text($crawler, '#speicherplatz .datenbank'));
    }

    public function testWenigSpeicherplatzIstRot(): void
    {
        $crawler = $this->statusseite(frei: self::GB);

        self::assertSame('1,0 GB', self::text($crawler, '#speicherplatz .frei'));
        self::assertSelectorTextContains('#ampel[data-ampel="rot"] .ampel-gruende', 'Nur noch 1,0 GB frei');
    }

    public function testNichtMessbarerSpeicherplatzIstGelb(): void
    {
        $crawler = $this->statusseite(frei: null);

        self::assertSame('nicht messbar', self::text($crawler, '#speicherplatz .frei'));
        self::assertSelectorExists('#ampel[data-ampel="gelb"]');
    }
}
