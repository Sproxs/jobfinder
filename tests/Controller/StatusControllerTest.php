<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\BackupLauf;
use App\Entity\Jobsuchender;
use App\Entity\LlmVerbrauch;
use App\Entity\LlmZweck;
use App\Entity\QuellenLauf;
use App\Entity\QuellenLaufArt;
use App\Message\Heartbeat;
use App\Repository\EinstellungRepository;
use App\Service\Backup\DriveSpiegel;
use App\Service\Heartbeat\HeartbeatPing;
use App\Service\Llm\LlmAnbieter;
use App\Service\Status\Laufversion;
use App\Tests\DriveSpiegelAttrappe;
use App\Tests\HeartbeatPingAttrappe;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\LlmAnbieterAttrappe;
use App\Tests\LlmBauen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\TransportInterface;

final class StatusControllerTest extends WebTestCase
{
    use TestzustandZuruecksetzen;
    use JobsuchendeAnlegen;
    use LlmBauen;
    use ClockSensitiveTrait;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        self::mockTime(new \DateTimeImmutable('2026-11-25 10:00:00', new \DateTimeZone('Europe/Berlin')));
    }

    public function testOhneAnmeldungGehtEsZurAnmeldung(): void
    {
        $this->client->request('GET', '/status');

        self::assertResponseRedirects('/anmelden');
    }

    public function testOhneAdminRolleGibtEs403(): void
    {
        $this->client->loginUser($this->jobsuchendenAnlegen('nutzer@example.org'));

        $this->client->request('GET', '/status');

        self::assertResponseStatusCodeSame(403);
    }

    public function testNavigationVerlinktDieStatusseiteFuerAdmins(): void
    {
        $this->client->loginUser($this->jobsuchendenAnlegen('admin@example.org', istAdmin: true));

        $this->client->request('GET', '/');
        $this->client->clickLink('Status');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Status');
    }

    public function testNavigationZeigtDenLinkNurAdmins(): void
    {
        $this->client->loginUser($this->jobsuchendenAnlegen('nutzer@example.org'));

        $this->client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.navigation a[href="/einstellungen"]');
        self::assertSelectorNotExists('.navigation a[href="/status"]');
    }

    public function testOhneDatenGibtEsHinweise(): void
    {
        $this->client->loginUser($this->jobsuchendenAnlegen('admin@example.org', istAdmin: true));

        $this->client->request('GET', '/status');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#quellenlaeufe', 'Noch keine Quellenläufe');
        self::assertSelectorTextContains('#fehlgeschlagen', '0');
        self::assertSelectorTextContains('#scheduler', 'Noch kein Heartbeat');
        self::assertSelectorTextContains('#backup', 'Noch kein Backup');
        self::assertSelectorNotExists('#backup .fehler');
    }

    public function testZeigtDasLetzteBackup(): void
    {
        $this->backupAnlegen('2026-11-22 03:00:00', groesse: 3 * 1024 * 1024);
        $this->client->loginUser($this->jobsuchendenAnlegen('admin@example.org', istAdmin: true));

        $this->client->request('GET', '/status');

        self::assertSelectorTextContains('#backup', '22.11.2026 03:00');
        self::assertSelectorTextContains('#backup', 'jobfinder-2026-11-22-030000.dump');
        self::assertSelectorTextContains('#backup', '3,0 MB');
        self::assertSelectorNotExists('#backup .fehler');
    }

    public function testMarkiertEinFehlgeschlagenesBackup(): void
    {
        $this->backupAnlegen('2026-11-15 03:00:00');
        $this->backupAnlegen('2026-11-22 03:00:00', fehler: 'pg_dump: error: connection refused');
        $this->client->loginUser($this->jobsuchendenAnlegen('admin@example.org', istAdmin: true));

        $this->client->request('GET', '/status');

        self::assertSelectorTextContains('#backup .fehler', 'fehlgeschlagen');
        self::assertSelectorTextContains('#backup', 'pg_dump: error: connection refused');
        self::assertSelectorTextContains('#backup', 'Letztes erfolgreiches Backup: 15.11.2026 03:00');
    }

    public function testMarkiertEinBackupAelterAls8Tage(): void
    {
        $this->backupAnlegen('2026-11-15 03:00:00');
        $this->client->loginUser($this->jobsuchendenAnlegen('admin@example.org', istAdmin: true));

        $this->client->request('GET', '/status');

        self::assertSelectorTextContains('#backup .fehler', 'älter als 8 Tage');
    }

    public function testZeigtQuellenlaeufeMitAllenAngaben(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $fertig = new QuellenLauf('ba', QuellenLaufArt::VollAbgleich, 'was=PHP wo=München', new \DateTimeImmutable('2026-11-25 08:00:00'));
        $fertig->beenden(new \DateTimeImmutable('2026-11-25 08:03:00'), abgerufen: 120, neu: 7, aktualisiert: 113, vollstaendig: true);
        $kaputt = new QuellenLauf('arbeitnow', QuellenLaufArt::Regulaer, null, new \DateTimeImmutable('2026-11-25 09:00:00'));
        $kaputt->beenden(new \DateTimeImmutable('2026-11-25 09:00:05'), abgerufen: 0, neu: 0, aktualisiert: 0, vollstaendig: false, fehler: 'HTTP 503');
        $laufend = new QuellenLauf('ba', QuellenLaufArt::Regulaer, null, new \DateTimeImmutable('2026-11-25 09:58:00'));
        $em->persist($fertig);
        $em->persist($kaputt);
        $em->persist($laufend);
        $em->flush();
        $this->client->loginUser($this->jobsuchendenAnlegen('admin@example.org', istAdmin: true));

        $crawler = $this->client->request('GET', '/status');

        $zeilen = $crawler->filter('#quellenlaeufe tbody tr');
        self::assertCount(3, $zeilen);

        $erste = $zeilen->eq(0)->text();
        self::assertStringContainsString('25.11.2026 09:58', $erste);
        self::assertStringContainsString('läuft', $erste);

        $zweite = $zeilen->eq(1)->text();
        self::assertStringContainsString('arbeitnow', $zweite);
        self::assertStringContainsString('regulär', $zweite);
        self::assertStringContainsString('nein', $zweite);
        self::assertStringContainsString('HTTP 503', $zweite);

        $dritte = $zeilen->eq(2)->text();
        self::assertStringContainsString('ba', $dritte);
        self::assertStringContainsString('Voll-Abgleich', $dritte);
        self::assertStringContainsString('was=PHP wo=München', $dritte);
        self::assertStringContainsString('25.11.2026 08:00', $dritte);
        self::assertStringContainsString('08:03', $dritte);
        self::assertStringContainsString('120', $dritte);
        self::assertStringContainsString('113', $dritte);
        self::assertStringContainsString('ja', $dritte);
    }

    /**
     * Arbeitnow-Läufe stehen wie BA-Läufe in der Tabelle (#231), ohne Abfrage, mit übersprungenen und nicht passenden
     * Anzeigen; bei der BA gibt es „nicht passend“ nicht.
     */
    public function testZeigtArbeitnowLaeufeMitUebersprungenenUndNichtPassendenAnzeigen(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $ba = new QuellenLauf('ba', QuellenLaufArt::Regulaer, '„PHP“ in München (25 km)', new \DateTimeImmutable('2026-11-25 08:30:00'), 'php|münchen|25');
        $ba->beenden(new \DateTimeImmutable('2026-11-25 08:31:00'), abgerufen: 30, neu: 3, aktualisiert: 26, vollstaendig: true);
        $arbeitnow = new QuellenLauf('arbeitnow', QuellenLaufArt::Regulaer, null, new \DateTimeImmutable('2026-11-25 07:15:00'));
        $arbeitnow->beenden(new \DateTimeImmutable('2026-11-25 07:16:40'), abgerufen: 600, neu: 9, aktualisiert: 2, vollstaendig: true, uebersprungen: 17);
        $em->persist($ba);
        $em->persist($arbeitnow);
        $em->flush();
        $this->client->loginUser($this->jobsuchendenAnlegen('admin@example.org', istAdmin: true));

        $crawler = $this->client->request('GET', '/status');

        $zeilen = $crawler->filter('#quellenlaeufe tbody tr');
        self::assertCount(2, $zeilen);
        $zelle = static fn (int $zeile, string $spalte): string => $zeilen->eq($zeile)->filter(\sprintf('td[data-spalte="%s"]', $spalte))->text();
        self::assertSame('arbeitnow', $zelle(1, 'Quelle'));
        self::assertSame('–', $zelle(1, 'Abfrage'));
        self::assertSame('600', $zelle(1, 'Abgerufen'));
        self::assertSame('9', $zelle(1, 'Neu'));
        self::assertSame('2', $zelle(1, 'Aktualisiert'));
        self::assertSame('17', $zelle(1, 'Übersprungen'));
        self::assertSame('572', $zelle(1, 'Nicht passend'));
        self::assertSame('ja', $zelle(1, 'Vollständig'));
        self::assertSame('0', $zelle(0, 'Übersprungen'));
        self::assertSame('–', $zelle(0, 'Nicht passend'));
    }

    /**
     * Bei 390 px reicht die Breite weder für die sechs Spalten des LLM-Verbrauchs noch für die zwölf der
     * Quellenläufe. Beide Tabellen sind deshalb als `schmal-gestapelt` ausgezeichnet (unter 40rem jede Zeile als
     * Block, siehe `GestapelteTabellenTest`), und jede Zelle trägt ihren Spaltennamen, der dann vor dem Wert steht.
     */
    public function testAlleTabellenStehenAufSchmalenBildschirmenGestapelt(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $fertig = new QuellenLauf('ba', QuellenLaufArt::VollAbgleich, 'was=PHP wo=München', new \DateTimeImmutable('2026-11-25 08:00:00'));
        $fertig->beenden(new \DateTimeImmutable('2026-11-25 08:03:00'), abgerufen: 120, neu: 7, aktualisiert: 113, vollstaendig: true);
        $kaputt = new QuellenLauf('ba', QuellenLaufArt::Regulaer, null, new \DateTimeImmutable('2026-11-25 09:00:00'));
        $kaputt->beenden(new \DateTimeImmutable('2026-11-25 09:00:05'), abgerufen: 0, neu: 0, aktualisiert: 0, vollstaendig: false, fehler: 'HTTP 503');
        $em->persist($fertig);
        $em->persist($kaputt);
        $em->persist(new QuellenLauf('ba', QuellenLaufArt::Regulaer, null, new \DateTimeImmutable('2026-11-25 09:58:00')));
        $admin = $this->jobsuchendenAnlegen('admin@example.org', istAdmin: true);
        $this->llmCallAnlegen('2026-11-25 09:00:00', LlmZweck::Bewerten, 5000, 600, $admin);
        $this->llmCallAnlegen('2026-11-24 09:00:00', LlmZweck::Probe, 60, 15, $admin, modell: 'claude-sonnet-5-5');
        $this->client->loginUser($admin);

        $crawler = $this->client->request('GET', '/status');

        self::assertCount(4, $crawler->filter('table'), 'Warteschlange, LLM-Verbrauch, LLM über Admin-Keys und Quellenläufe');
        self::assertCount(1, $crawler->filter('#llm-ueber-admins .tabelle-rahmen > table.tabelle.schmal-gestapelt'));
        self::assertCount(1, $crawler->filter('#auslastung .tabelle-rahmen > table.tabelle.schmal-gestapelt'));
        self::assertCount(1, $crawler->filter('#llm .tabelle-rahmen > table.tabelle.schmal-gestapelt'));
        self::assertCount(1, $crawler->filter('#quellenlaeufe .tabelle-rahmen > table.tabelle.schmal-gestapelt'));
        $zellen = $crawler->filter('tbody td, tfoot td');
        self::assertGreaterThan(30, $zellen->count());
        foreach ($zellen as $zelle) {
            self::assertInstanceOf(\DOMElement::class, $zelle);
            self::assertNotSame('', $zelle->getAttribute('data-spalte'), 'Zelle ohne Spaltennamen: '.trim($zelle->textContent));
        }
        // Ein offener Lauf hat eine Zelle statt sieben, ohne Fehler bleibt die Zeile „Fehler“ gestapelt weg
        self::assertSame('Ergebnis', $crawler->filter('#quellenlaeufe tbody tr')->eq(0)->filter('td[colspan]')->attr('data-spalte'));
        self::assertCount(2, $crawler->filter('#quellenlaeufe td.fehlertext.leer'));
        self::assertCount(1, $crawler->filter('#quellenlaeufe td.fehlertext:not(.leer)'));
        self::assertCount(0, $crawler->filter('.inhalt [style]'), 'Keine Breiten oder Umbruchregeln am Element');
    }

    /**
     * Versand der Tagesmails (#269): nur Zahlen, keine Adressen; Probemails und andere Mails zählen nicht, das steht da.
     * Das Zählen selbst prüfen TagesmailversandabfrageTest und TagesmailversandTest.
     */
    public function testZeigtDenVersandDerTagesmailsNurAlsZahlen(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $anna->tagesmailEinschalten(new \DateTimeImmutable('2026-11-20 10:00:00'));
        $anna->tagesmailGeprueft($this->berlin('2026-11-25 07:00:00'), true);
        $bernd = $this->jobsuchendenAnlegen('bernd@example.org');
        $bernd->tagesmailEinschalten(new \DateTimeImmutable('2026-11-20 10:00:00'));
        $bernd->tagesmailGescheitert($this->berlin('2026-11-25 07:00:10'));
        $this->jobsuchendenAnlegen('carla@example.org')->tagesmailEinschalten(new \DateTimeImmutable('2026-11-20 10:00:00'));
        $em->flush();
        $this->client->loginUser($this->jobsuchendenAnlegen('admin@example.org', istAdmin: true));

        $crawler = $this->client->request('GET', '/status');

        self::assertResponseIsSuccessful();
        $abschnitt = $crawler->filter('#tagesmail');
        self::assertSame('3', $abschnitt->filter('.mit-tagesmail')->text());
        self::assertSame('1', $abschnitt->filter('.verschickt')->text());
        self::assertSame('1', $abschnitt->filter('.gescheitert')->text());
        self::assertCount(1, $abschnitt->filter('.gescheitert.fehler'));
        self::assertStringContainsString('Probemails, Vorschauen und andere Mails zählen nicht mit', $abschnitt->text());
        self::assertStringContainsString('auch wartende, unbestätigte und solche in der Löschfrist', $abschnitt->text());
        foreach (['anna', 'bernd', 'carla', '@'] as $verboten) {
            self::assertStringNotContainsString($verboten, $abschnitt->text());
        }
    }

    public function testZeigtDieZahlDerFehlgeschlagenenMessages(): void
    {
        /** @var TransportInterface $failed */
        $failed = self::getContainer()->get('messenger.transport.failed');
        $failed->send(new Envelope(new Heartbeat()));
        $failed->send(new Envelope(new Heartbeat()));
        $failed->send(new Envelope(new Heartbeat()));
        $this->client->loginUser($this->jobsuchendenAnlegen('admin@example.org', istAdmin: true));

        $this->client->request('GET', '/status');

        self::assertSelectorTextContains('#fehlgeschlagen', '3');
        self::assertSelectorTextContains('#fehlgeschlagen', 'messenger:failed:show');
    }

    public function testZeigtDenLetztenHeartbeatUndWarntWennErAusbleibt(): void
    {
        $einstellungen = self::getContainer()->get(EinstellungRepository::class);
        $einstellungen->setzen(Heartbeat::EINSTELLUNG, '2026-11-25T09:57:00+01:00');
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $this->client->loginUser($this->jobsuchendenAnlegen('admin@example.org', istAdmin: true));

        $this->client->request('GET', '/status');
        self::assertSelectorTextContains('#scheduler', '25.11.2026 09:57');
        self::assertSelectorNotExists('#scheduler .fehler');

        self::mockTime(new \DateTimeImmutable('2026-11-25 10:30:00', new \DateTimeZone('Europe/Berlin')));
        $this->client->request('GET', '/status');
        self::assertSelectorExists('#scheduler .fehler');
    }

    public function testZeigtObDerPingAnHealthchecksEingerichtetIst(): void
    {
        self::getContainer()->set(HeartbeatPing::class, new HeartbeatPingAttrappe(eingerichtet: true));
        $this->client->loginUser($this->jobsuchendenAnlegen('admin@example.org', istAdmin: true));

        $this->client->request('GET', '/status');

        self::assertSelectorTextContains('#scheduler .ping', 'Ping an healthchecks.io: eingerichtet');
    }

    public function testZeigtWennDerPingAnHealthchecksNichtEingerichtetIst(): void
    {
        self::getContainer()->set(HeartbeatPing::class, new HeartbeatPingAttrappe(eingerichtet: false));
        $this->client->loginUser($this->jobsuchendenAnlegen('admin@example.org', istAdmin: true));

        $this->client->request('GET', '/status');

        self::assertSelectorTextContains('#scheduler .ping', 'Ping an healthchecks.io: nicht eingerichtet');
        self::assertSelectorTextContains('#scheduler .ping', 'HEARTBEAT_PING_URL');
    }

    public function testOhnePingUrlInDerUmgebungIstDerPingNichtEingerichtet(): void
    {
        $this->client->loginUser($this->jobsuchendenAnlegen('admin@example.org', istAdmin: true));

        $this->client->request('GET', '/status');

        self::assertSelectorTextContains('#scheduler .ping', 'nicht eingerichtet');
    }

    public function testOhneDriveWerteInDerUmgebungIstGoogleDriveNichtEingerichtet(): void
    {
        $this->client->loginUser($this->jobsuchendenAnlegen('admin@example.org', istAdmin: true));

        $this->client->request('GET', '/status');

        self::assertSelectorTextContains('#backup .drive', 'Google Drive nicht eingerichtet');
        self::assertSelectorNotExists('#backup .drive .fehler');
    }

    public function testZeigtDenLetztenUploadNachGoogleDrive(): void
    {
        self::getContainer()->set(DriveSpiegel::class, new DriveSpiegelAttrappe());
        $this->client->loginUser($this->jobsuchendenAnlegen('admin@example.org', istAdmin: true));
        $this->backupAnlegen('2026-11-22 03:00:00', driveHochgeladen: '2026-11-22 03:04:00');

        $this->client->request('GET', '/status');

        self::assertSelectorTextContains('#backup .drive', 'Google Drive: zuletzt hochgeladen am 22.11.2026 03:04');
        self::assertSelectorNotExists('#backup .drive .fehler');
    }

    public function testEingerichtetOhneUploadGibtEinenHinweis(): void
    {
        self::getContainer()->set(DriveSpiegel::class, new DriveSpiegelAttrappe());
        $this->client->loginUser($this->jobsuchendenAnlegen('admin@example.org', istAdmin: true));

        $this->client->request('GET', '/status');

        self::assertSelectorTextContains('#backup .drive', 'noch nichts hochgeladen');
        self::assertSelectorNotExists('#backup .drive .fehler');
    }

    public function testEinFehlgeschlagenerUploadStehtRotMitDemLetztenErfolgreichen(): void
    {
        self::getContainer()->set(DriveSpiegel::class, new DriveSpiegelAttrappe());
        $this->client->loginUser($this->jobsuchendenAnlegen('admin@example.org', istAdmin: true));
        $this->backupAnlegen('2026-11-15 03:00:00', driveHochgeladen: '2026-11-15 03:04:00');
        $this->backupAnlegen('2026-11-22 03:00:00', driveFehler: 'googleapi: Error 401: Invalid Credentials');

        $this->client->request('GET', '/status');

        self::assertSelectorTextContains('#backup .drive .fehler', 'Upload nach Google Drive nach dem Backup vom 22.11.2026 03:00 Uhr fehlgeschlagen');
        self::assertSelectorTextContains('#backup .drive', 'googleapi: Error 401: Invalid Credentials');
        self::assertSelectorTextContains('#backup .drive', 'Letzter erfolgreicher Upload: 15.11.2026 03:04');
        // das Backup selbst ist in Ordnung
        self::assertSelectorNotExists('#backup > .fehler');
    }

    public function testEinFehlgeschlagenerUploadOhneFruehereUploads(): void
    {
        self::getContainer()->set(DriveSpiegel::class, new DriveSpiegelAttrappe());
        $this->client->loginUser($this->jobsuchendenAnlegen('admin@example.org', istAdmin: true));
        $this->backupAnlegen('2026-11-22 03:00:00', driveFehler: 'kaputt');

        $this->client->request('GET', '/status');

        self::assertSelectorExists('#backup .drive .fehler');
        self::assertSelectorTextContains('#backup .drive', 'Noch kein erfolgreicher Upload nach Google Drive');
    }

    public function testZeigtDenLaufendenImageTagUndCommit(): void
    {
        self::getContainer()->set(Laufversion::class, new Laufversion('sha-abc1234', 'abc1234def5678901234567890abcdef12345678'));
        $this->client->loginUser($this->jobsuchendenAnlegen('admin@example.org', istAdmin: true));

        $this->client->request('GET', '/status');

        self::assertSelectorTextContains('#version', 'sha-abc1234');
        self::assertSelectorTextContains('#version', 'abc1234');
        self::assertSelectorExists('#version a[href="https://github.com/Sproxs/jobfinder/commit/abc1234def5678901234567890abcdef12345678"]');
    }

    public function testZeigtDenCommitAuchBeimTagMain(): void
    {
        self::getContainer()->set(Laufversion::class, new Laufversion('main', 'fedcba9876543210fedcba9876543210fedcba98'));
        $this->client->loginUser($this->jobsuchendenAnlegen('admin@example.org', istAdmin: true));

        $this->client->request('GET', '/status');

        self::assertSelectorTextContains('#version', 'main');
        self::assertSelectorTextContains('#version a', 'fedcba9');
    }

    public function testOhneImageTagUndCommitLaeuftKeinProduktionsImage(): void
    {
        $this->client->loginUser($this->jobsuchendenAnlegen('admin@example.org', istAdmin: true));

        $this->client->request('GET', '/status');

        self::assertSelectorTextContains('#version', 'Kein Produktions-Image');
        self::assertSelectorNotExists('#version a');
    }

    public function testOhneLlmCallsGibtEsEinenHinweisUndNichtsZumEigenenKonto(): void
    {
        $this->client->loginUser($this->jobsuchendenAnlegen('admin@example.org', istAdmin: true));

        $this->client->request('GET', '/status');

        self::assertSelectorTextContains('#llm .modell', 'claude-haiku-5-5');
        self::assertSelectorTextContains('#llm', 'Keine LLM-Calls in den letzten 30 Tagen');
        // Key, Tageslimit und eigene Calls stehen in den Einstellungen (ADR 0007, E4)
        self::assertSelectorNotExists('#llm .nicht-eingerichtet');
        self::assertSelectorNotExists('#llm .limit');
        self::assertSelectorTextNotContains('#llm', 'Tageslimit erreicht');
    }

    public function testZeigtAnschreibenAlsEigenenZweckGetrenntVomBewerten(): void
    {
        $admin = $this->jobsuchendenAnlegen('admin@example.org', istAdmin: true);
        $andere = $this->jobsuchendenAnlegen('andere@example.org');
        $this->llmCallAnlegen('2026-11-25 09:00:00', LlmZweck::Bewerten, 5000, 600, $andere);
        $this->llmCallAnlegen('2026-11-25 09:30:00', LlmZweck::Anschreiben, 3000, 900, $andere, modell: 'claude-sonnet-5-5');
        $this->llmCallAnlegen('2026-11-24 12:00:00', LlmZweck::Anschreiben, 2000, 800, $admin, modell: 'claude-sonnet-5-5');
        $this->client->loginUser($admin);

        $crawler = $this->client->request('GET', '/status');

        $zeilen = $crawler->filter('#llm tbody tr');
        self::assertCount(2, $zeilen);
        self::assertSame(
            ['Bewerten', 'claude-haiku-5-5', '1', '5.000 / 600', '1', '5.000 / 600'],
            $zeilen->eq(0)->filter('td')->each(static fn ($zelle): string => trim($zelle->text())),
        );
        self::assertSame(
            ['Anschreiben', 'claude-sonnet-5-5', '1', '3.000 / 900', '2', '5.000 / 1.700'],
            $zeilen->eq(1)->filter('td')->each(static fn ($zelle): string => trim($zelle->text())),
        );
    }

    public function testZeigtDenVerbrauchAllerJobsuchendenAlsSummenOhneDenEigenen(): void
    {
        self::getContainer()->set(LlmAnbieter::class, new LlmAnbieterAttrappe(modell: 'claude-opus-5-5'));
        $admin = $this->jobsuchendenAnlegen('admin@example.org', istAdmin: true);
        $this->apiKeyHinterlegen($admin);
        $admin->setTageslimit(2);
        $andere = $this->jobsuchendenAnlegen('andere@example.org');
        // jetzt: 25.11.2026 10:00 in Berlin; LLM_MODELL hat in den 30 Tagen von Haiku auf Sonnet gewechselt
        $this->llmCallAnlegen('2026-11-25 09:00:00', LlmZweck::Bewerten, 5000, 600, $admin, modell: 'claude-sonnet-5-5');
        $this->llmCallAnlegen('2026-11-25 00:05:00', LlmZweck::Bewerten, 4000, 500, $andere, modell: 'claude-sonnet-5-5');
        $this->llmCallAnlegen('2026-11-24 23:55:00', LlmZweck::Bewerten, 3000, 400, $admin, modell: 'claude-sonnet-5-5');
        $this->llmCallAnlegen('2026-10-27 00:00:00', LlmZweck::Bewerten, 2000, 300, $andere);
        $this->llmCallAnlegen('2026-10-26 23:59:00', LlmZweck::Bewerten, 99999, 9999, $andere);
        $this->llmCallAnlegen('2026-11-20 12:00:00', LlmZweck::Probe, 60, 15, $andere);
        $this->client->loginUser($admin);

        $crawler = $this->client->request('GET', '/status');

        // Über der Tabelle steht die aktuelle Einstellung, in der Tabelle das Modell der Calls
        self::assertSelectorTextContains('#llm .modell', 'Eingestelltes Modell');
        self::assertSelectorTextContains('#llm .modell', 'claude-opus-5-5');
        self::assertSelectorTextNotContains('#llm table', 'claude-opus-5-5');
        self::assertSelectorTextContains('#llm .alle-jobsuchenden', 'aller Jobsuchenden');
        // Das eigene Tageslimit (2, mit 1 Call heute) erscheint hier nicht mehr
        self::assertSelectorNotExists('#llm .limit');
        self::assertSelectorNotExists('#llm .fehler');
        self::assertSelectorTextNotContains('#llm', 'von 2 Calls');
        self::assertSelectorExists('#llm a[href="/einstellungen#konto"]');

        $zeilen = $crawler->filter('#llm tbody tr');
        self::assertCount(3, $zeilen);
        self::assertSame(
            ['Bewerten', 'claude-haiku-5-5', '0', '0 / 0', '1', '2.000 / 300'],
            $zeilen->eq(0)->filter('td')->each(static fn ($zelle): string => trim($zelle->text())),
        );
        self::assertSame(
            ['Bewerten', 'claude-sonnet-5-5', '2', '9.000 / 1.100', '3', '12.000 / 1.500'],
            $zeilen->eq(1)->filter('td')->each(static fn ($zelle): string => trim($zelle->text())),
        );
        self::assertSame(
            ['Testanfrage', 'claude-haiku-5-5', '0', '0 / 0', '1', '60 / 15'],
            $zeilen->eq(2)->filter('td')->each(static fn ($zelle): string => trim($zelle->text())),
        );
        self::assertSame(
            ['2', '9.000 / 1.100', '5', '14.060 / 1.815'],
            $crawler->filter('#llm tfoot td')->each(static fn ($zelle): string => trim($zelle->text())),
        );
    }

    /**
     * Ein Zeitpunkt in Berliner Zeit in der Zeitzone von PHP, wie Doctrine ihn speichert.
     */
    private function berlin(string $zeit): \DateTimeImmutable
    {
        return (new \DateTimeImmutable($zeit, new \DateTimeZone('Europe/Berlin')))->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }

    private function llmCallAnlegen(string $berlinerZeit, LlmZweck $zweck, int $input, int $output, Jobsuchender $jobsuchender, bool $flush = true, string $modell = 'claude-haiku-5-5'): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist(new LlmVerbrauch($jobsuchender, $zweck, $modell, $input, $output, new \DateTimeImmutable($berlinerZeit, new \DateTimeZone('Europe/Berlin'))));
        if ($flush) {
            $em->flush();
        }
    }

    private function backupAnlegen(string $gestartet, int $groesse = 1024, ?string $fehler = null, ?string $driveHochgeladen = null, ?string $driveFehler = null): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $start = new \DateTimeImmutable($gestartet);
        $lauf = new BackupLauf($start, 'jobfinder-'.$start->format('Y-m-d-His').'.dump');
        if (null === $fehler) {
            $lauf->erfolgreichBeenden($start->modify('+1 minute'), $groesse);
        } else {
            $lauf->fehlgeschlagenBeenden($start->modify('+1 minute'), $fehler);
        }
        if (null !== $driveHochgeladen) {
            $lauf->driveHochgeladen(new \DateTimeImmutable($driveHochgeladen));
        }
        if (null !== $driveFehler) {
            $lauf->driveFehlgeschlagen($driveFehler);
        }
        $em->persist($lauf);
        $em->flush();
    }
}
