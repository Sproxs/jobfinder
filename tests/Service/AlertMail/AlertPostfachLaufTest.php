<?php

declare(strict_types=1);

namespace App\Tests\Service\AlertMail;

use App\Entity\Jobsuchender;
use App\Entity\QuellenLauf;
use App\Entity\QuellenLaufArt;
use App\Repository\QuellenLaufRepository;
use App\Repository\UnverarbeiteteMailRepository;
use App\Service\AlertMail\AlertAdressen;
use App\Service\AlertMail\AlertPostfach;
use App\Service\AlertMail\AlertPostfachLauf;
use App\Service\AlertMail\AlertPostfachZugang;
use App\Service\AlertMail\AnzeigenAusMail;
use App\Service\AlertMail\NichtErkannteMailEintrag;
use App\Service\AlertMail\NichtErkannteMails;
use App\Service\Llm\ApiKeyVerschluesselung;
use App\Tests\AlertPostfachAttrappe;
use App\Tests\Fixtures\AlertMailFixturesTest;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Lauf über das Alert-Postfach (Konzept § 4.3, #250): Mails über `X-Original-To` zuordnen, nicht erkannte Mails
 * verschlüsselt aufheben, alles andere löschen, ohne etwas zu speichern; Grenzen je Mail und Lauf; eine Mail verlässt
 * das Postfach erst, wenn sie verarbeitet ist; nichts aus den Mails im Log.
 */
final class AlertPostfachLaufTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use JobsuchendeAnlegen;
    use TestzustandZuruecksetzen;

    private const string JETZT = '2026-12-25 10:30:00';

    private AlertPostfachAttrappe $postfach;
    private Jobsuchender $anna;
    private string $adresse;

    private LogSammler $logger;

    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime(new \DateTimeImmutable(self::JETZT));
        $this->postfach = new AlertPostfachAttrappe();
        $this->logger = new LogSammler();
        self::getContainer()->set(AlertPostfach::class, $this->postfach);
        $this->anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->adresse = self::getContainer()->get(AlertAdressen::class)->adresseVon($this->anna);
    }

    public function testMailAnEineAlertAdresseWirdVerschluesseltAufgehobenUndAusDemPostfachGeloescht(): void
    {
        $uid = $this->postfach->einliefern(self::mail($this->adresse, betreff: 'Bitte Weiterleitung bestätigen', text: "Bestätigungscode: 123456789\nhttps://mail.google.example/bestaetigen?code=geheim"));

        $lauf = $this->lauf()->lesen();

        self::assertInstanceOf(QuellenLauf::class, $lauf);
        self::assertSame([$uid], $this->postfach->geloescht);
        $mails = self::getContainer()->get(NichtErkannteMails::class)->von($this->frisch($this->anna));
        self::assertCount(1, $mails);
        self::assertSame('forwarding-noreply@google.example', $mails[0]->absender);
        self::assertSame('Bitte Weiterleitung bestätigen', $mails[0]->betreff);
        self::assertStringContainsString('Bestätigungscode: 123456789', (string) $mails[0]->text);
        self::assertSame(AlertPostfachLauf::HINWEIS_KEIN_PARSER, $mails[0]->fehler);
        self::assertEquals(new \DateTimeImmutable(self::JETZT), $mails[0]->empfangenAm);
        self::assertEquals(new \DateTimeImmutable(self::JETZT), $this->frisch($this->anna)->getAlertMailZuletztAm());

        $zeile = $this->db()->fetchAssociative('SELECT * FROM unverarbeitete_mail');
        self::assertIsArray($zeile);
        $roh = implode("\n", array_map(static fn (mixed $wert): string => \is_scalar($wert) ? (string) $wert : '', $zeile));
        foreach (['forwarding-noreply', 'google', 'Weiterleitung', '123456789'] as $klartext) {
            self::assertStringNotContainsString($klartext, $roh);
        }
        $verschluesselung = self::getContainer()->get(ApiKeyVerschluesselung::class);
        self::assertIsString($zeile['text']);
        self::assertStringContainsString('123456789', $verschluesselung->entschluesseln($zeile['text']));
    }

    public function testEchteMailsOhneStelleLandenAlsNichtErkannteMailsBeimEmpfaenger(): void
    {
        $uids = [];
        foreach (['linkedin', 'stepstone', 'indeed'] as $portal) {
            $roh = str_replace(AlertMailFixturesTest::ALERT_ADRESSE, $this->adresse, AlertMailFixturesTest::roh($portal));
            $uids[] = $this->postfach->einliefern($roh);
        }

        $this->lauf()->lesen();

        self::assertSame($uids, $this->postfach->geloescht);
        $mails = self::getContainer()->get(NichtErkannteMails::class)->von($this->frisch($this->anna));
        $absender = array_map(static fn (NichtErkannteMailEintrag $mail): string => $mail->absender, $mails);
        sort($absender);
        self::assertSame(['info@email.stepstone.de', 'jobs-noreply@linkedin.com', 'no-reply@indeed.com'], $absender);
        foreach ($mails as $mail) {
            // Für LinkedIn (#251) und StepStone (#252) gibt es einen Parser, er findet in diesen Mails nur keine Stelle.
            self::assertSame('no-reply@indeed.com' === $mail->absender ? AlertPostfachLauf::HINWEIS_KEIN_PARSER : AlertPostfachLauf::HINWEIS_KEINE_STELLE, $mail->fehler);
            self::assertNotSame('', trim((string) $mail->text));
            self::assertStringNotContainsString('<img', (string) $mail->text);
        }
    }

    public function testJederLaufIstEinQuellenLauf(): void
    {
        $this->postfach->einliefern(self::mail($this->adresse));
        $this->postfach->einliefern(self::mail('unbekannt@alert.example.org'));

        $this->lauf()->lesen();

        $laeufe = self::getContainer()->get(QuellenLaufRepository::class)->findAll();
        self::assertCount(1, $laeufe);
        self::assertSame('alert-postfach', $laeufe[0]->getQuelle());
        self::assertSame(QuellenLaufArt::Regulaer, $laeufe[0]->getArt());
        self::assertNull($laeufe[0]->getAbfrage());
        self::assertSame(2, $laeufe[0]->getAbgerufen());
        self::assertSame(1, $laeufe[0]->getUebersprungen());
        self::assertSame(0, $laeufe[0]->getNeu());
        self::assertTrue($laeufe[0]->istVollstaendig());
        self::assertNull($laeufe[0]->getFehler());
        self::assertEquals(new \DateTimeImmutable(self::JETZT), $laeufe[0]->getBeendet());
        self::assertSame(1, $this->postfach->geschlossen);
    }

    public function testMailAnEineUnbekannteAdresseWirdGeloeschtOhneEtwasZuSpeichern(): void
    {
        $uid = $this->postfach->einliefern(self::mail('raten123@alert.example.org'));

        $this->lauf()->lesen();

        self::assertSame([$uid], $this->postfach->geloescht);
        self::assertSame([], $this->postfach->inhaltGeholt);
        self::assertSame(0, $this->anzahlNichtErkannte());
    }

    public function testMailAnDieAlteAdresseNachDemNeuErzeugenWirdGeloescht(): void
    {
        self::getContainer()->get(AlertAdressen::class)->neuErzeugen($this->frisch($this->anna));
        $uid = $this->postfach->einliefern(self::mail($this->adresse));

        $this->lauf()->lesen();

        self::assertSame([$uid], $this->postfach->geloescht);
        self::assertSame(0, $this->anzahlNichtErkannte());
        self::assertNull($this->frisch($this->anna)->getAlertMailZuletztAm());
    }

    public function testMailAnEinWartendesKontoWirdGeloeschtOhneEtwasZuSpeichern(): void
    {
        $bernd = $this->jobsuchendenAnlegen('bernd@example.org', zugelassen: false);
        $adresse = self::getContainer()->get(AlertAdressen::class)->adresseVon($bernd);
        $uid = $this->postfach->einliefern(self::mail($adresse));

        $this->lauf()->lesen();

        self::assertSame([$uid], $this->postfach->geloescht);
        self::assertSame([], $this->postfach->inhaltGeholt);
        self::assertSame(0, $this->anzahlNichtErkannte());
        self::assertNull($this->frisch($bernd)->getAlertMailZuletztAm());
    }

    public function testMailAnEinKontoInDerLoeschfristWirdGeloeschtOhneEtwasZuSpeichern(): void
    {
        $anna = $this->frisch($this->anna);
        $anna->loeschungBeantragen(new \DateTimeImmutable('2026-12-24'));
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $uid = $this->postfach->einliefern(self::mail($this->adresse));

        $this->lauf()->lesen();

        self::assertSame([$uid], $this->postfach->geloescht);
        self::assertSame(0, $this->anzahlNichtErkannte());
    }

    public function testNurXOriginalToZaehlt(): void
    {
        $roh = "From: jobs@portal.example\r\nTo: {$this->adresse}\r\nDelivered-To: {$this->adresse}\r\nSubject: x\r\n\r\nText";
        $this->postfach->einliefern($roh);

        $this->lauf()->lesen();

        self::assertSame(0, $this->anzahlNichtErkannte());
        self::assertCount(1, $this->postfach->geloescht);
    }

    public function testAdresseEinerAnderenDomainZaehltNicht(): void
    {
        $fremd = str_replace('@alert.example.org', '@andere.example.org', $this->adresse);
        $this->postfach->einliefern(self::mail($fremd));

        $this->lauf()->lesen();

        self::assertSame(0, $this->anzahlNichtErkannte());
        self::assertCount(1, $this->postfach->geloescht);
    }

    public function testEineMailUeber2MbWirdNichtGelesenNurAbsenderUndBetreffBleiben(): void
    {
        $uid = $this->postfach->einliefern(self::mail($this->adresse, betreff: 'Riesig', text: 'Inhalt'), groesse: AlertPostfachLauf::MAX_GROESSE + 1);

        $this->lauf()->lesen();

        self::assertSame([], $this->postfach->inhaltGeholt);
        self::assertSame([$uid], $this->postfach->geloescht);
        $mails = self::getContainer()->get(NichtErkannteMails::class)->von($this->frisch($this->anna));
        self::assertCount(1, $mails);
        self::assertSame('Riesig', $mails[0]->betreff);
        self::assertSame('forwarding-noreply@google.example', $mails[0]->absender);
        self::assertNull($mails[0]->text);
        self::assertSame(AlertPostfachLauf::HINWEIS_ZU_GROSS, $mails[0]->fehler);
    }

    public function testHoechstens100MailsJeLaufDerRestBleibtImPostfach(): void
    {
        for ($i = 0; $i < AlertPostfachLauf::MAX_MAILS + 5; ++$i) {
            $this->postfach->einliefern(self::mail('unbekannt@alert.example.org'));
        }

        $lauf = $this->lauf()->lesen();

        self::assertInstanceOf(QuellenLauf::class, $lauf);
        self::assertCount(AlertPostfachLauf::MAX_MAILS, $this->postfach->geloescht);
        self::assertCount(5, $this->postfach->mails);
        self::assertSame(AlertPostfachLauf::MAX_MAILS, $lauf->getAbgerufen());
        self::assertFalse($lauf->istVollstaendig());
        self::assertNull($lauf->getFehler());
    }

    public function testEineKaputteMailHaeltDenLaufNichtAufUndBleibtImPostfach(): void
    {
        $kaputt = $this->postfach->einliefern(self::mail($this->adresse, betreff: 'Kaputt'));
        $gut = $this->postfach->einliefern(self::mail($this->adresse, betreff: 'Gut'));
        $this->postfach->inhaltScheitert = [$kaputt];

        $lauf = $this->lauf()->lesen();

        self::assertInstanceOf(QuellenLauf::class, $lauf);
        self::assertSame([$gut], $this->postfach->geloescht);
        self::assertArrayHasKey($kaputt, $this->postfach->mails);
        $mails = self::getContainer()->get(NichtErkannteMails::class)->von($this->frisch($this->anna));
        self::assertSame(['Gut'], array_map(static fn ($m): string => $m->betreff, $mails));
        self::assertSame('1 von 2 Mails nicht verarbeitet, sie bleiben im Postfach.', $lauf->getFehler());
        self::assertFalse($lauf->istVollstaendig());
    }

    public function testOhneServerSchluesselBleibtDieMailImPostfachUndGiltNichtAlsAngekommen(): void
    {
        $uid = $this->postfach->einliefern(self::mail($this->adresse));
        $container = self::getContainer();
        $ohneSchluessel = new NichtErkannteMails(
            $container->get(UnverarbeiteteMailRepository::class),
            new ApiKeyVerschluesselung(''),
            $container->get(EntityManagerInterface::class),
            $container->get(ClockInterface::class),
        );

        $lauf = $this->lauf(nichtErkannteMails: $ohneSchluessel)->lesen();

        self::assertInstanceOf(QuellenLauf::class, $lauf);
        self::assertSame([], $this->postfach->geloescht);
        self::assertArrayHasKey($uid, $this->postfach->mails);
        self::assertSame('1 von 1 Mails nicht verarbeitet, sie bleiben im Postfach.', $lauf->getFehler());
        self::assertSame(0, $this->anzahlNichtErkannte());
        self::assertNull($this->frisch($this->anna)->getAlertMailZuletztAm());
    }

    public function testEineUnlesbareMailWirdMitHinweisAufgehoben(): void
    {
        $this->postfach->einliefern("X-Original-To: {$this->adresse}\r\nContent-Type: multipart/mixed; boundary=\"x\"\r\n\r\n\xff\xfe--x\r\nkaputt");

        $lauf = $this->lauf()->lesen();

        self::assertInstanceOf(QuellenLauf::class, $lauf);
        self::assertNull($lauf->getFehler());
        self::assertSame(1, $this->anzahlNichtErkannte());
        self::assertCount(1, $this->postfach->geloescht);
    }

    public function testHtmlMailWirdZuTextOhneBilderUndTags(): void
    {
        $html = '<html><body><h1>Neue Jobs</h1><p>Entwickler <b>(m/w/d)</b></p><img src="https://tracker.example/pixel.gif"><script>alert(1)</script></body></html>';
        $roh = "X-Original-To: {$this->adresse}\r\nFrom: Portal <jobs@portal.example>\r\nSubject: Jobs\r\nMIME-Version: 1.0\r\nContent-Type: text/html; charset=UTF-8\r\n\r\n{$html}";
        $this->postfach->einliefern($roh);

        $this->lauf()->lesen();

        $mails = self::getContainer()->get(NichtErkannteMails::class)->von($this->frisch($this->anna));
        self::assertCount(1, $mails);
        $text = (string) $mails[0]->text;
        self::assertStringContainsString('Neue Jobs', $text);
        self::assertStringContainsString('Entwickler (m/w/d)', $text);
        self::assertStringNotContainsString('<', $text);
        self::assertStringNotContainsString('tracker.example', $text);
        self::assertStringNotContainsString('alert(1)', $text);
    }

    public function testPostfachNichtErreichbarBeendetDenLaufMitFehler(): void
    {
        $this->postfach->nichtErreichbar = true;

        $lauf = $this->lauf()->lesen();

        self::assertInstanceOf(QuellenLauf::class, $lauf);
        self::assertSame('Postfach nicht erreichbar: IMAP-Fehler (ImapConnectionFailedException)', $lauf->getFehler());
        self::assertTrue($lauf->istBeendet());
        self::assertFalse($lauf->istVollstaendig());
    }

    public function testOhneZugangsdatenLiestDerLaufNichts(): void
    {
        $this->postfach->einliefern(self::mail($this->adresse));

        $lauf = $this->lauf(new AlertPostfachZugang('', 993, '', '', ''))->lesen();

        self::assertNull($lauf);
        self::assertSame([], $this->postfach->geloescht);
        self::assertSame([], self::getContainer()->get(QuellenLaufRepository::class)->findAll());
    }

    public function testImLogStehenWederAdressenNochInhalte(): void
    {
        $this->postfach->einliefern(self::mail($this->adresse, betreff: 'Geheimer Betreff', text: 'Geheimer Inhalt'));
        $kaputt = $this->postfach->einliefern(self::mail($this->adresse, betreff: 'Kaputter Betreff'));
        $this->postfach->einliefern(self::mail('unbekannt@alert.example.org'));
        $this->postfach->inhaltScheitert = [$kaputt];

        $this->lauf()->lesen();

        self::assertNotEmpty($this->logger->eintraege);
        $log = implode("\n", $this->logger->eintraege);
        foreach (['@', 'Geheim', 'Kaputter', 'forwarding', 'unbekannt'] as $verboten) {
            self::assertStringNotContainsString($verboten, $log);
        }
        self::assertStringContainsString('Alert-Mail '.$kaputt.' nicht verarbeitet (PostfachNichtErreichbar)', $log);
    }

    public function testZweiterLaufZugleichEndetSofort(): void
    {
        $this->postfach->einliefern(self::mail($this->adresse));
        $andere = self::getContainer()->get(ManagerRegistry::class)->getConnection();
        \assert($andere instanceof Connection);
        // Die Sperre hält eine zweite Verbindung, wie ein gleichzeitiger Lauf in einem anderen Prozess
        $zweite = \Doctrine\DBAL\DriverManager::getConnection($andere->getParams()); // @phpstan-ignore argument.type
        $zweite->fetchOne('SELECT pg_advisory_lock(250001)');
        try {
            self::assertNull($this->lauf()->lesen());
        } finally {
            $zweite->fetchOne('SELECT pg_advisory_unlock(250001)');
            $zweite->close();
        }
        self::assertSame([], $this->postfach->geloescht);
    }

    private function lauf(?AlertPostfachZugang $zugang = null, ?NichtErkannteMails $nichtErkannteMails = null): AlertPostfachLauf
    {
        $container = self::getContainer();
        $zugang ??= $container->get(AlertPostfachZugang::class);
        $nichtErkannteMails ??= $container->get(NichtErkannteMails::class);

        return new AlertPostfachLauf(
            $this->postfach,
            $zugang,
            $container->get(AlertAdressen::class),
            $nichtErkannteMails,
            $container->get(AnzeigenAusMail::class),
            $container->get(EntityManagerInterface::class),
            $container->get(ManagerRegistry::class),
            $container->get(ClockInterface::class),
            $this->logger,
        );
    }

    private static function mail(string $an, string $betreff = 'Bitte bestätigen', string $text = 'Hallo'): string
    {
        return "Delivered-To: postfach@alert.example.org\r\nX-Original-To: {$an}\r\nFrom: Gmail-Team <forwarding-noreply@google.example>\r\nTo: anna@gmail.example\r\nSubject: =?UTF-8?Q?".str_replace(' ', '_', quoted_printable_encode($betreff))."?=\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\n\r\n{$text}\r\n";
    }

    private function frisch(Jobsuchender $jobsuchender): Jobsuchender
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $frisch = $entityManager->find(Jobsuchender::class, $jobsuchender->getId());
        \assert($frisch instanceof Jobsuchender);

        return $frisch;
    }

    private function anzahlNichtErkannte(): int
    {
        return \count(self::getContainer()->get(UnverarbeiteteMailRepository::class)->findAll());
    }

    private function db(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
