<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Jobsuchender;
use App\Service\Konto\Mailversand;
use App\Service\Tagesmail\Tagesmailversand;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\MailversandAttrappe;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Mime\Email;

/**
 * Tagesmail in den Einstellungen (Konzept § 4.8, #260, #261): ein/aus, Standard aus, Stunde, Wochentage und
 * Mindest-Score wählen, „zuletzt geprüft“ und „letzte Tagesmail am“, Hinweis ohne eingerichteten Mailversand; der
 * Hinweis in der Trefferliste, solange sie aus ist, und wieder nach dem Ende bei ungenutzten Konten (#266).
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
        self::assertSelectorExists('#tagesmail_stunde option[value="7"][selected]');
        self::assertSelectorCount(24, '#tagesmail_stunde option');
        self::assertSelectorCount(7, '#tagesmail input[name="wochentage[]"][checked]');
        self::assertSelectorExists('#tagesmail_mindest_score[value="70"]');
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

    public function testDieEinstellungenErklaerenDenMindestScore(): void
    {
        $this->client->loginUser($this->jobsuchendenAnlegen('anna@example.org'));

        $this->client->request('GET', '/einstellungen');

        self::assertSelectorTextContains('#tagesmail .tagesmail-mindest-score-hinweis', 'gilt für künftige Treffer');
        self::assertSelectorTextContains('#tagesmail .tagesmail-mindest-score-hinweis', 'Ohne KI');
        self::assertSelectorTextContains('#tagesmail .tagesmail-mindest-score-hinweis', 'Treffer ohne Score');
    }

    /**
     * #268: Sind alle aktiven Suchprofile von der Tagesmail ausgenommen, sagen die Einstellungen, dass keine Treffer
     * kommen; inaktive Suchprofile zählen nicht, ohne aktives Suchprofil gibt es den Hinweis nicht.
     */
    public function testSindAlleAktivenSuchprofileAusgenommenSagenDieEinstellungenDass(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->client->loginUser($anna);

        $this->client->request('GET', '/einstellungen');
        self::assertSelectorNotExists('#tagesmail .tagesmail-keine-suchprofile', 'ohne Suchprofil kein Hinweis');

        $this->suchprofilDirektAnlegen($anna, 'Ausgenommen', inTagesmail: false);
        $this->suchprofilDirektAnlegen($anna, 'Inaktiv mit Häkchen', aktiv: false);
        $this->client->request('GET', '/einstellungen');
        self::assertSelectorTextContains('#tagesmail .tagesmail-keine-suchprofile', 'Alle deine aktiven Suchprofile sind von der Tagesmail ausgenommen');
        self::assertSelectorTextContains('#tagesmail .tagesmail-keine-suchprofile', 'keine Treffer');
        self::assertSelectorTextContains('#tagesmail .tagesmail-keine-suchprofile', 'auch kein Hinweis, wenn Treffer auf ihre KI-Bewertung warten');
        self::assertSelectorTextContains('#tagesmail .tagesmail-keine-suchprofile', 'Termine und der Beginn einer Funkstille kommen weiter');
        self::assertSelectorExists('#tagesmail .tagesmail-keine-suchprofile a[href="/suchprofile"]');

        $this->suchprofilDirektAnlegen($anna, 'Mit Häkchen');
        $this->client->request('GET', '/einstellungen');
        self::assertSelectorNotExists('#tagesmail .tagesmail-keine-suchprofile');
    }

    /**
     * Wer die Tagesmail schon nutzt, behält 7 Uhr, alle Tage und 70; das Speichern ändert nur die drei Werte.
     */
    public function testStundeWochentageUndMindestScoreSpeichern(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $anna->tagesmailEinschalten(new \DateTimeImmutable('2026-12-20 10:00:00'));
        $this->em()->flush();
        $anna = $this->neuGeladen($anna);
        self::assertSame(7, $anna->getTagesmailStunde());
        self::assertSame([1, 2, 3, 4, 5, 6, 7], $anna->getTagesmailWochentage());
        self::assertSame(70, $anna->getTagesmailMindestScore());
        $this->client->loginUser($anna);

        $this->speichern(['stunde' => '18', 'wochentage' => ['3', '1'], 'mindest_score' => '55']);

        self::assertResponseRedirects('/einstellungen#tagesmail', 303);
        $anna = $this->neuGeladen($anna);
        self::assertSame(18, $anna->getTagesmailStunde());
        self::assertSame([1, 3], $anna->getTagesmailWochentage());
        self::assertSame(55, $anna->getTagesmailMindestScore());
        self::assertEquals(new \DateTimeImmutable('2026-12-20 10:00:00'), $anna->getTagesmailEingeschaltetAm());
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.erfolg', 'Gespeichert');
        self::assertSelectorTextContains('.hinweis.erfolg', '18 Uhr');
        self::assertSelectorTextContains('.hinweis.erfolg', 'Mo, Mi');
        self::assertSelectorTextContains('.hinweis.erfolg', 'Mindest-Score 55');
        self::assertSelectorExists('#tagesmail_stunde option[value="18"][selected]');
        self::assertSelectorCount(2, '#tagesmail input[name="wochentage[]"][checked]');
        self::assertSelectorExists('#tagesmail input[name="wochentage[]"][value="1"][checked]');
        self::assertSelectorExists('#tagesmail input[name="wochentage[]"][value="3"][checked]');
        self::assertSelectorExists('#tagesmail_mindest_score[value="55"]');
    }

    public function testGrenzwerteWerdenAngenommen(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->client->loginUser($anna);

        $this->speichern(['stunde' => '0', 'wochentage' => ['7'], 'mindest_score' => '0']);
        $anna = $this->neuGeladen($anna);
        self::assertSame([0, [7], 0], [$anna->getTagesmailStunde(), $anna->getTagesmailWochentage(), $anna->getTagesmailMindestScore()]);

        $this->speichern(['stunde' => '23', 'wochentage' => ['1', '2', '3', '4', '5', '6', '7', '7'], 'mindest_score' => '100']);
        $anna = $this->neuGeladen($anna);
        self::assertSame([23, [1, 2, 3, 4, 5, 6, 7], 100], [$anna->getTagesmailStunde(), $anna->getTagesmailWochentage(), $anna->getTagesmailMindestScore()]);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function ungueltigeWerte(): iterable
    {
        $gueltig = ['stunde' => '18', 'wochentage' => ['1'], 'mindest_score' => '55'];

        yield 'Stunde 24' => [['stunde' => '24'] + $gueltig, 'Stunde'];
        yield 'Stunde negativ' => [['stunde' => '-1'] + $gueltig, 'Stunde'];
        yield 'Stunde leer' => [['stunde' => ''] + $gueltig, 'Stunde'];
        yield 'Stunde keine Zahl' => [['stunde' => '7 Uhr'] + $gueltig, 'Stunde'];
        yield 'kein Wochentag' => [['wochentage' => []] + $gueltig, 'mindestens einen Wochentag'];
        yield 'Wochentage fehlen' => [['stunde' => '18', 'mindest_score' => '55'], 'mindestens einen Wochentag'];
        yield 'Wochentag 8' => [['wochentage' => ['1', '8']] + $gueltig, 'Wochentag'];
        yield 'Wochentag 0' => [['wochentage' => ['0']] + $gueltig, 'Wochentag'];
        yield 'Wochentage kein Array' => [['wochentage' => '1'] + $gueltig, 'Wochentag'];
        yield 'Mindest-Score 101' => [['mindest_score' => '101'] + $gueltig, 'Mindest-Score'];
        yield 'Mindest-Score negativ' => [['mindest_score' => '-5'] + $gueltig, 'Mindest-Score'];
        yield 'Mindest-Score leer' => [['mindest_score' => ''] + $gueltig, 'Mindest-Score'];
        yield 'Mindest-Score Kommazahl' => [['mindest_score' => '70.5'] + $gueltig, 'Mindest-Score'];
    }

    /**
     * @param array<string, mixed> $werte
     */
    #[DataProvider('ungueltigeWerte')]
    public function testUngueltigeWerteWerdenMitHinweisAbgelehnt(array $werte, string $hinweis): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->client->loginUser($anna);

        $this->speichern($werte);

        self::assertResponseRedirects('/einstellungen#tagesmail', 303);
        $anna = $this->neuGeladen($anna);
        self::assertSame([7, [1, 2, 3, 4, 5, 6, 7], 70], [$anna->getTagesmailStunde(), $anna->getTagesmailWochentage(), $anna->getTagesmailMindestScore()]);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.fehler', $hinweis);
        self::assertSelectorTextContains('.hinweis.fehler', 'Nichts geändert');
    }

    public function testOhneGueltigesTokenWirdNichtsGespeichert(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->client->loginUser($anna);

        $this->client->request('POST', '/einstellungen/tagesmail/zeitplan', ['_token' => 'falsch', 'stunde' => '18', 'wochentage' => ['1'], 'mindest_score' => '55']);

        self::assertResponseStatusCodeSame(403);
        self::assertSame(7, $this->neuGeladen($anna)->getTagesmailStunde());
    }

    /**
     * Der 25.12.2026 ist ein Freitag: Mit nur montags kommt die erste am Montag, 28.12.
     */
    public function testBeimEinschaltenNenntDerHinweisDenNaechstenGewaehltenTagUndDieStunde(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $anna->tagesmailEinstellen(6, [1], 70);
        $this->em()->flush();
        $this->client->loginUser($anna);
        $this->client->request('GET', '/einstellungen');

        $this->client->submitForm('Tagesmail einschalten');
        $this->client->followRedirect();

        self::assertSelectorTextContains('.hinweis.erfolg', 'frühestens am Montag, 28.12.2026, um 6 Uhr');
    }

    public function testTrefferlisteZeigtDenHinweisSolangeDieTagesmailAusIst(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->client->loginUser($anna);

        $this->client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#tagesmail-hinweis', 'Tagesmail');
        self::assertSelectorExists('#tagesmail-hinweis a[href="/einstellungen#tagesmail"]');

        $anna->tagesmailEinschalten(new \DateTimeImmutable('2026-12-25 09:00:00'));
        $this->em()->flush();
        $this->client->request('GET', '/');
        self::assertSelectorNotExists('#tagesmail-hinweis');
    }

    public function testDerHinweisInDerTrefferlisteLaesstSichDauerhaftAusblenden(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->client->loginUser($anna);
        $this->client->request('GET', '/');

        $this->client->submitForm('Hinweis zur Tagesmail ausblenden');

        self::assertResponseRedirects('/', 303);
        self::assertEquals(new \DateTimeImmutable('2026-12-25 09:30:00'), $this->neuGeladen($anna)->getTagesmailHinweisAusgeblendetAm());
        $this->client->followRedirect();
        self::assertSelectorNotExists('#tagesmail-hinweis');

        // Auch nach Ein- und Ausschalten bleibt er weg
        $anna = $this->neuGeladen($anna);
        $anna->tagesmailEinschalten(new \DateTimeImmutable('2026-12-25 10:00:00'));
        $anna->tagesmailAusschalten();
        $this->em()->flush();
        $this->client->request('GET', '/');
        self::assertSelectorNotExists('#tagesmail-hinweis');
        // Die Einstellungen sind davon unberührt
        $this->client->request('GET', '/einstellungen');
        self::assertSelectorExists('#tagesmail button:contains("Tagesmail einschalten")');
    }

    /**
     * Ungenutzte Konten (#266): Nach der letzten Tagesmail zählt erst eine angemeldete Anfrage als aktiv, auch über den
     * Link aus der Mail; der Abbestell-Link ohne Anmeldung nicht. Wer wiederkommt, sieht den Hinweis zum Einschalten
     * wieder, auch wenn er ihn früher ausgeblendet hatte.
     */
    public function testNachDerLetztenTagesmailZaehltNurDieAngemeldeteAnfrageAlsAktivUndDerHinweisIstWiederDa(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $anna->tagesmailEinschalten(new \DateTimeImmutable('2026-09-01 10:00:00'));
        $anna->alsAktivVermerken(new \DateTimeImmutable('2026-10-20 10:00:00'));
        $anna->tagesmailHinweisAusblenden(new \DateTimeImmutable('2026-09-01 10:00:00'));
        $this->em()->flush();

        self::mockTime(new \DateTimeImmutable('2026-12-25 07:00:00'));
        self::getContainer()->get(Tagesmailversand::class)->durchlaufen((int) $anna->getId());
        $mails = self::getMailerMessages();
        self::assertCount(1, $mails);
        $mail = $mails[0];
        self::assertInstanceOf(Email::class, $mail);
        self::assertSame('Jobfinder: letzte Tagesmail', $mail->getSubject());
        preg_match('~^Tagesmail abbestellen: http://localhost:8080(\S+)$~m', (string) $mail->getTextBody(), $treffer);
        $abbestellen = $treffer[1] ?? self::fail('Abbestell-Link fehlt');
        preg_match('~wieder ein:\Rhttp://localhost:8080(/einstellungen)#tagesmail$~m', (string) $mail->getTextBody(), $treffer);
        $einstellungen = $treffer[1] ?? self::fail('Link zum Wiedereinschalten fehlt');

        self::mockTime(new \DateTimeImmutable('2026-12-25 09:30:00'));
        $this->client->request('GET', $abbestellen);
        self::assertResponseIsSuccessful();
        self::assertEquals(new \DateTimeImmutable('2026-10-20'), $this->neuGeladen($anna)->getZuletztAktiv(), 'der Abbestell-Link meldet nicht an');

        $this->client->request('GET', $einstellungen);
        self::assertResponseRedirects('/anmelden', message: 'ohne Anmeldung zählt auch der Link zu den Einstellungen nicht');
        self::assertEquals(new \DateTimeImmutable('2026-10-20'), $this->neuGeladen($anna)->getZuletztAktiv());

        $anna = $this->neuGeladen($anna);
        $this->client->loginUser($anna);
        $this->client->request('GET', $einstellungen);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#tagesmail button:contains("Tagesmail einschalten")');
        self::assertEquals(new \DateTimeImmutable('2026-12-25'), $this->neuGeladen($anna)->getZuletztAktiv());

        $this->client->request('GET', '/');
        self::assertSelectorExists('#tagesmail-hinweis a[href="/einstellungen#tagesmail"]');
    }

    public function testHinweisAusblendenOhneGueltigesTokenGeht403(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->client->loginUser($anna);

        $this->client->request('POST', '/einstellungen/tagesmail/hinweis-ausblenden', ['_token' => 'falsch']);

        self::assertResponseStatusCodeSame(403);
        self::assertNull($this->neuGeladen($anna)->getTagesmailHinweisAusgeblendetAm());
    }

    public function testOhneGueltigesTokenWirdNichtsGeschaltet(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->client->loginUser($anna);

        $this->client->request('POST', '/einstellungen/tagesmail', ['_token' => 'falsch', 'eingeschaltet' => '1']);

        self::assertResponseStatusCodeSame(403);
        self::assertNull($this->neuGeladen($anna)->getTagesmailEingeschaltetAm());
    }

    /**
     * @param array<string, mixed> $werte
     */
    private function speichern(array $werte): void
    {
        $this->client->request('GET', '/einstellungen');
        $token = $this->client->getCrawler()->filter('#tagesmail-zeitplan input[name="_token"]')->attr('value');
        $this->client->request('POST', '/einstellungen/tagesmail/zeitplan', ['_token' => $token] + $werte);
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
