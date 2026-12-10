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

    public function testNavigationVerlinktDieStatusseite(): void
    {
        $this->client->loginUser($this->jobsuchendenAnlegen('nutzer@example.org'));

        $this->client->request('GET', '/');
        $this->client->clickLink('Status');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Status');
    }

    public function testOhneDatenGibtEsHinweise(): void
    {
        $this->client->loginUser($this->jobsuchendenAnlegen('nutzer@example.org'));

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
        $this->client->loginUser($this->jobsuchendenAnlegen('nutzer@example.org'));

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
        $this->client->loginUser($this->jobsuchendenAnlegen('nutzer@example.org'));

        $this->client->request('GET', '/status');

        self::assertSelectorTextContains('#backup .fehler', 'fehlgeschlagen');
        self::assertSelectorTextContains('#backup', 'pg_dump: error: connection refused');
        self::assertSelectorTextContains('#backup', 'Letztes erfolgreiches Backup: 15.11.2026 03:00');
    }

    public function testMarkiertEinBackupAelterAls8Tage(): void
    {
        $this->backupAnlegen('2026-11-15 03:00:00');
        $this->client->loginUser($this->jobsuchendenAnlegen('nutzer@example.org'));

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
        $this->client->loginUser($this->jobsuchendenAnlegen('nutzer@example.org'));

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

    public function testZeigtDieZahlDerFehlgeschlagenenMessages(): void
    {
        /** @var TransportInterface $failed */
        $failed = self::getContainer()->get('messenger.transport.failed');
        $failed->send(new Envelope(new Heartbeat()));
        $failed->send(new Envelope(new Heartbeat()));
        $failed->send(new Envelope(new Heartbeat()));
        $this->client->loginUser($this->jobsuchendenAnlegen('nutzer@example.org'));

        $this->client->request('GET', '/status');

        self::assertSelectorTextContains('#fehlgeschlagen', '3');
        self::assertSelectorTextContains('#fehlgeschlagen', 'messenger:failed:show');
    }

    public function testZeigtDenLetztenHeartbeatUndWarntWennErAusbleibt(): void
    {
        $einstellungen = self::getContainer()->get(EinstellungRepository::class);
        $einstellungen->setzen(Heartbeat::EINSTELLUNG, '2026-11-25T09:57:00+01:00');
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $this->client->loginUser($this->jobsuchendenAnlegen('nutzer@example.org'));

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
        $this->client->loginUser($this->jobsuchendenAnlegen('nutzer@example.org'));

        $this->client->request('GET', '/status');

        self::assertSelectorTextContains('#scheduler .ping', 'Ping an healthchecks.io: eingerichtet');
    }

    public function testZeigtWennDerPingAnHealthchecksNichtEingerichtetIst(): void
    {
        self::getContainer()->set(HeartbeatPing::class, new HeartbeatPingAttrappe(eingerichtet: false));
        $this->client->loginUser($this->jobsuchendenAnlegen('nutzer@example.org'));

        $this->client->request('GET', '/status');

        self::assertSelectorTextContains('#scheduler .ping', 'Ping an healthchecks.io: nicht eingerichtet');
        self::assertSelectorTextContains('#scheduler .ping', 'HEARTBEAT_PING_URL');
    }

    public function testOhnePingUrlInDerUmgebungIstDerPingNichtEingerichtet(): void
    {
        $this->client->loginUser($this->jobsuchendenAnlegen('nutzer@example.org'));

        $this->client->request('GET', '/status');

        self::assertSelectorTextContains('#scheduler .ping', 'nicht eingerichtet');
    }

    public function testOhneDriveWerteInDerUmgebungIstGoogleDriveNichtEingerichtet(): void
    {
        $this->client->loginUser($this->jobsuchendenAnlegen('nutzer@example.org'));

        $this->client->request('GET', '/status');

        self::assertSelectorTextContains('#backup .drive', 'Google Drive nicht eingerichtet');
        self::assertSelectorNotExists('#backup .drive .fehler');
    }

    public function testZeigtDenLetztenUploadNachGoogleDrive(): void
    {
        self::getContainer()->set(DriveSpiegel::class, new DriveSpiegelAttrappe());
        $this->client->loginUser($this->jobsuchendenAnlegen('nutzer@example.org'));
        $this->backupAnlegen('2026-11-22 03:00:00', driveHochgeladen: '2026-11-22 03:04:00');

        $this->client->request('GET', '/status');

        self::assertSelectorTextContains('#backup .drive', 'Google Drive: zuletzt hochgeladen am 22.11.2026 03:04');
        self::assertSelectorNotExists('#backup .drive .fehler');
    }

    public function testEingerichtetOhneUploadGibtEinenHinweis(): void
    {
        self::getContainer()->set(DriveSpiegel::class, new DriveSpiegelAttrappe());
        $this->client->loginUser($this->jobsuchendenAnlegen('nutzer@example.org'));

        $this->client->request('GET', '/status');

        self::assertSelectorTextContains('#backup .drive', 'noch nichts hochgeladen');
        self::assertSelectorNotExists('#backup .drive .fehler');
    }

    public function testEinFehlgeschlagenerUploadStehtRotMitDemLetztenErfolgreichen(): void
    {
        self::getContainer()->set(DriveSpiegel::class, new DriveSpiegelAttrappe());
        $this->client->loginUser($this->jobsuchendenAnlegen('nutzer@example.org'));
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
        $this->client->loginUser($this->jobsuchendenAnlegen('nutzer@example.org'));
        $this->backupAnlegen('2026-11-22 03:00:00', driveFehler: 'kaputt');

        $this->client->request('GET', '/status');

        self::assertSelectorExists('#backup .drive .fehler');
        self::assertSelectorTextContains('#backup .drive', 'Noch kein erfolgreicher Upload nach Google Drive');
    }

    public function testZeigtDenLaufendenImageTagUndCommit(): void
    {
        self::getContainer()->set(Laufversion::class, new Laufversion('sha-abc1234', 'abc1234def5678901234567890abcdef12345678'));
        $this->client->loginUser($this->jobsuchendenAnlegen('nutzer@example.org'));

        $this->client->request('GET', '/status');

        self::assertSelectorTextContains('#version', 'sha-abc1234');
        self::assertSelectorTextContains('#version', 'abc1234');
        self::assertSelectorExists('#version a[href="https://github.com/Sproxs/jobfinder/commit/abc1234def5678901234567890abcdef12345678"]');
    }

    public function testZeigtDenCommitAuchBeimTagMain(): void
    {
        self::getContainer()->set(Laufversion::class, new Laufversion('main', 'fedcba9876543210fedcba9876543210fedcba98'));
        $this->client->loginUser($this->jobsuchendenAnlegen('nutzer@example.org'));

        $this->client->request('GET', '/status');

        self::assertSelectorTextContains('#version', 'main');
        self::assertSelectorTextContains('#version a', 'fedcba9');
    }

    public function testOhneImageTagUndCommitLaeuftKeinProduktionsImage(): void
    {
        $this->client->loginUser($this->jobsuchendenAnlegen('nutzer@example.org'));

        $this->client->request('GET', '/status');

        self::assertSelectorTextContains('#version', 'Kein Produktions-Image');
        self::assertSelectorNotExists('#version a');
    }

    public function testOhneApiKeyIstDasLlmFuerDenAngemeldetenNichtEingerichtet(): void
    {
        $this->client->loginUser($this->jobsuchendenAnlegen('nutzer@example.org'));

        $this->client->request('GET', '/status');

        self::assertSelectorTextContains('#llm .nicht-eingerichtet', 'LLM nicht eingerichtet');
        self::assertSelectorTextContains('#llm .nicht-eingerichtet', 'Kein API-Key hinterlegt');
        self::assertSelectorExists('#llm .nicht-eingerichtet a[href="/einstellungen"]');
        self::assertSelectorTextNotContains('#llm', 'ANTHROPIC_API_KEY');
        self::assertSelectorTextContains('#llm .modell', 'claude-haiku-5-5');
        self::assertSelectorTextContains('#llm .limit', 'Heute 0 von 300 Calls');
        self::assertSelectorTextContains('#llm', 'Keine LLM-Calls in den letzten 30 Tagen');
    }

    public function testMitUngueltigemApiKeySagtDieSeiteEs(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->apiKeyHinterlegen($jobsuchender);
        $jobsuchender->apiKeyUngueltigMarkieren(new \DateTimeImmutable('2026-11-24 10:00:00'));
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $this->client->loginUser($jobsuchender);

        $this->client->request('GET', '/status');

        self::assertSelectorTextContains('#llm .nicht-eingerichtet', 'API-Key ungültig');
    }

    public function testDasLimitIstDasEigeneDesAngemeldeten(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->apiKeyHinterlegen($jobsuchender);
        $jobsuchender->setTageslimit(2);
        $andere = $this->jobsuchendenAnlegen('andere@example.org');
        // jetzt: 25.11.2026 10:00 in Berlin
        $this->llmCallAnlegen('2026-11-25 09:00:00', LlmZweck::Bewerten, 10, 1, $jobsuchender);
        $this->llmCallAnlegen('2026-11-25 09:00:00', LlmZweck::Bewerten, 10, 1, $andere);
        $this->llmCallAnlegen('2026-11-25 09:30:00', LlmZweck::Bewerten, 10, 1, $andere);
        $this->client->loginUser($jobsuchender);

        $this->client->request('GET', '/status');

        self::assertSelectorNotExists('#llm .nicht-eingerichtet');
        self::assertSelectorTextContains('#llm .limit', 'Heute 1 von 2 Calls');
        self::assertSelectorNotExists('#llm .fehler');
    }

    public function testZeigtCallsUndTokensHeuteUndIn30TagenJeZweckMitLimitUndModell(): void
    {
        self::getContainer()->set(LlmAnbieter::class, new LlmAnbieterAttrappe(modell: 'claude-sonnet-5-5'));
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->apiKeyHinterlegen($jobsuchender);
        // jetzt: 25.11.2026 10:00 in Berlin
        $this->llmCallAnlegen('2026-11-25 09:00:00', LlmZweck::Bewerten, 5000, 600, $jobsuchender);
        $this->llmCallAnlegen('2026-11-25 00:05:00', LlmZweck::Bewerten, 4000, 500, $jobsuchender);
        $this->llmCallAnlegen('2026-11-24 23:55:00', LlmZweck::Bewerten, 3000, 400, $jobsuchender);
        $this->llmCallAnlegen('2026-10-27 00:00:00', LlmZweck::Bewerten, 2000, 300, $jobsuchender);
        $this->llmCallAnlegen('2026-10-26 23:59:00', LlmZweck::Bewerten, 99999, 9999, $jobsuchender);
        $this->llmCallAnlegen('2026-11-20 12:00:00', LlmZweck::Probe, 60, 15, $jobsuchender);
        $this->client->loginUser($jobsuchender);

        $crawler = $this->client->request('GET', '/status');

        self::assertSelectorNotExists('#llm .nicht-eingerichtet');
        self::assertSelectorTextContains('#llm .modell', 'claude-sonnet-5-5');
        self::assertSelectorTextContains('#llm .limit', 'Heute 2 von 300 Calls');
        self::assertSelectorNotExists('#llm .fehler');

        $zeilen = $crawler->filter('#llm tbody tr');
        self::assertCount(2, $zeilen);
        self::assertSame(
            ['Bewerten', '2', '9.000 / 1.100', '4', '14.000 / 1.800'],
            $zeilen->eq(0)->filter('td')->each(static fn ($zelle): string => trim($zelle->text())),
        );
        self::assertSame(
            ['Testanfrage', '0', '0 / 0', '1', '60 / 15'],
            $zeilen->eq(1)->filter('td')->each(static fn ($zelle): string => trim($zelle->text())),
        );
        self::assertSame(
            ['2', '9.000 / 1.100', '5', '14.060 / 1.815'],
            $crawler->filter('#llm tfoot td')->each(static fn ($zelle): string => trim($zelle->text())),
        );
    }

    public function testWarntWennDasTageslimitErreichtIst(): void
    {
        self::getContainer()->set(LlmAnbieter::class, new LlmAnbieterAttrappe());
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');
        for ($i = 0; $i < 300; ++$i) {
            $this->llmCallAnlegen('2026-11-25 08:00:00', LlmZweck::Bewerten, 1, 1, $jobsuchender, flush: false);
        }
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $this->client->loginUser($jobsuchender);

        $this->client->request('GET', '/status');

        self::assertSelectorTextContains('#llm .limit', 'Heute 300 von 300 Calls');
        self::assertSelectorTextContains('#llm .fehler', 'Tageslimit erreicht');
    }

    private function llmCallAnlegen(string $berlinerZeit, LlmZweck $zweck, int $input, int $output, Jobsuchender $jobsuchender, bool $flush = true): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist(new LlmVerbrauch($jobsuchender, $zweck, 'claude-haiku-5-5', $input, $output, new \DateTimeImmutable($berlinerZeit, new \DateTimeZone('Europe/Berlin'))));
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
