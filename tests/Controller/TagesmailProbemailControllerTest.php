<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Anzeige;
use App\Entity\Bewertung;
use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Service\Bewertung\Bewertungsantwort;
use App\Service\Konto\Mailversand;
use App\Service\Sichtung\Sichtungsergebnis;
use App\Service\Tagesmail\Tagesmailversand;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\MailversandAttrappe;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Mime\Email;

/**
 * Probemail aus den Einstellungen (Konzept § 4.8, #267): Treffer der letzten 24 Stunden an die Adresse des Kontos,
 * als Probemail erkennbar, auch ohne Treffer, höchstens 3 pro Stunde, ändert nichts, geht auch bei ausgeschalteter
 * Tagesmail, fehlt bei wartenden Konten und ohne Mailversand, nur per POST mit CSRF-Token.
 */
final class TagesmailProbemailControllerTest extends WebTestCase
{
    use TestzustandZuruecksetzen;
    use JobsuchendeAnlegen;
    use ClockSensitiveTrait;

    /** DEFAULT_URI der Testumgebung (.env) */
    private const string BASIS = 'http://localhost:8080';

    private KernelBrowser $client;

    /** Zeitzone von PHP vor dem Test; die CI läuft in UTC, Container und Server in Europe/Berlin (docker/php/php.ini) */
    private string $zeitzoneVorher;

    protected function setUp(): void
    {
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

    public function testSchicktDieTrefferDerLetzten24StundenAnDieAdresseDesKontosAlsProbemail(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $neu = $this->treffer($anna, 'PHP-Entwickler (m/w/d)', 'Muster GmbH', '2026-12-24 20:00:00');
        $this->bewerten($neu, 85);
        $this->bewerten($this->treffer($anna, 'Vor 25 Stunden', 'Muster GmbH', '2026-12-24 08:00:00'), 90);
        // Ein anderer Jobsuchender und sein Treffer bleiben außen vor.
        $bernd = $this->jobsuchendenAnlegen('bernd@example.org');
        $this->bewerten($this->treffer($bernd, 'Treffer von Bernd', 'Andere GmbH', '2026-12-24 20:00:00'), 95);
        $this->client->loginUser($anna);
        $this->client->request('GET', '/einstellungen');

        $this->client->submitForm('Probemail schicken');

        self::assertResponseRedirects('/einstellungen#tagesmail', 303);
        $mail = $this->einzigeMail();
        self::assertCount(1, $mail->getTo());
        self::assertSame('anna@example.org', $mail->getTo()[0]->getAddress());
        self::assertSame([], $mail->getCc());
        self::assertSame([], $mail->getBcc());
        self::assertSame('Jobfinder: Probemail, 1 neuer Treffer', $mail->getSubject());
        foreach ([$this->html($mail), $this->text($mail)] as $fassung) {
            self::assertStringContainsString('Das ist eine Probemail', $fassung);
            self::assertStringContainsString('PHP-Entwickler (m/w/d)', $fassung);
            self::assertStringContainsString(self::BASIS.'/treffer/'.$neu->getId(), $fassung);
            self::assertStringNotContainsString('Vor 25 Stunden', $fassung);
            self::assertStringNotContainsString('Treffer von Bernd', $fassung);
        }
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.erfolg', 'Probemail an anna@example.org verschickt');
    }

    /**
     * Die Adresse kommt nur aus dem Konto; ein mitgeschicktes Feld ändert sie nicht.
     */
    public function testGehtNieAnEineAndereAdresse(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->client->loginUser($anna);
        $crawler = $this->client->request('GET', '/einstellungen');
        $token = $crawler->filter('form.tagesmail-probemail input[name="_token"]')->attr('value');

        $this->client->request('POST', '/einstellungen/tagesmail/probemail', ['_token' => $token, 'email' => 'fremd@example.org', 'an' => 'fremd@example.org']);

        self::assertResponseRedirects('/einstellungen#tagesmail', 303);
        $mail = $this->einzigeMail();
        self::assertSame(['anna@example.org'], array_map(static fn ($adresse): string => $adresse->getAddress(), $mail->getTo()));
    }

    public function testOhnePassendeTrefferKommtSieTrotzdemUndSagtDas(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        // Unter dem Mindest-Score (Standard 70): passt nicht.
        $this->bewerten($this->treffer($anna, 'Zu niedrig bewertet', 'Muster GmbH', '2026-12-24 20:00:00'), 40);
        $this->client->loginUser($anna);
        $this->client->request('GET', '/einstellungen');

        $this->client->submitForm('Probemail schicken');

        $mail = $this->einzigeMail();
        self::assertSame('Jobfinder: Probemail, keine neuen Treffer', $mail->getSubject());
        foreach ([$this->html($mail), $this->text($mail)] as $fassung) {
            self::assertStringContainsString('Das ist eine Probemail', $fassung);
            self::assertStringContainsString('In den letzten 24 Stunden gibt es keine neuen Treffer, die in die Tagesmail kämen.', $fassung);
            self::assertStringNotContainsString('Zu niedrig bewertet', $fassung);
            self::assertStringContainsString('Tagesmail abbestellen', $fassung);
        }
    }

    public function testHoechstensDreiProStundeDanachSagtDieSeiteWannEsWiederGeht(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->client->loginUser($anna);

        for ($nummer = 1; $nummer <= 3; ++$nummer) {
            $this->client->request('GET', '/einstellungen');
            $this->client->submitForm('Probemail schicken');
            self::assertResponseRedirects('/einstellungen#tagesmail', 303);
            self::assertCount(1, self::getMailerMessages(), 'Probemail '.$nummer);
        }

        $this->client->request('GET', '/einstellungen');
        $this->client->submitForm('Probemail schicken');

        self::assertResponseRedirects('/einstellungen#tagesmail', 303);
        self::assertCount(0, self::getMailerMessages());
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.fehler', 'Höchstens 3 Probemails pro Stunde');
        self::assertMatchesRegularExpression('~Die nächste geht ab \d{2}:\d{2} Uhr\.~', $this->client->getCrawler()->filter('.hinweis.fehler')->text());

        // Ein anderes Konto hat seine eigenen 3.
        $this->client->loginUser($this->jobsuchendenAnlegen('bernd@example.org'));
        $this->client->request('GET', '/einstellungen');
        $this->client->submitForm('Probemail schicken');
        self::assertCount(1, self::getMailerMessages());
    }

    /**
     * Die Probemail vermerkt nichts: Kein Treffer gilt als geprüft, keine Funkstille als gemeldet, „zuletzt geprüft“
     * und „letzte Tagesmail am“ bleiben; die nächste Tagesmail meldet denselben Treffer.
     */
    public function testAendertNichtsUndDieNaechsteTagesmailBleibtGleich(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $anna->tagesmailEinschalten(new \DateTimeImmutable('2026-12-20 10:00:00'));
        $this->em()->flush();
        $sichtung = $this->treffer($anna, 'PHP-Entwickler (m/w/d)', 'Muster GmbH', '2026-12-24 20:00:00');
        $this->bewerten($sichtung, 85);
        $this->client->loginUser($anna);
        $this->client->request('GET', '/einstellungen');
        // Erst nach der ersten Anfrage: Sie setzt „zuletzt aktiv“.
        $vorher = $this->datenbankstand();

        $this->client->submitForm('Probemail schicken');

        self::assertResponseRedirects('/einstellungen#tagesmail', 303);
        self::assertCount(1, self::getMailerMessages());
        self::assertSame($vorher, $this->datenbankstand());

        self::getContainer()->get(Tagesmailversand::class)->durchlaufen((int) $anna->getId());
        $mails = self::getMailerMessages();
        $tagesmail = end($mails);
        self::assertInstanceOf(Email::class, $tagesmail);
        self::assertSame('Jobfinder: 1 neuer Treffer', $tagesmail->getSubject());
        self::assertStringContainsString('PHP-Entwickler (m/w/d)', $this->text($tagesmail));
        self::assertStringNotContainsString('Probemail', $this->text($tagesmail));
        self::assertStringNotContainsString('Probemail', $this->html($tagesmail));
    }

    public function testGehtAuchBeiAusgeschalteterTagesmail(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        self::assertFalse($anna->istTagesmailEingeschaltet());
        $this->client->loginUser($anna);
        $this->client->request('GET', '/einstellungen');

        self::assertSelectorTextContains('#tagesmail .tagesmail-aus', 'Tagesmail aus');
        $this->client->submitForm('Probemail schicken');

        self::assertCount(1, self::getMailerMessages());
        self::assertFalse($this->neuGeladen($anna)->istTagesmailEingeschaltet());
    }

    public function testWartendesKontoSiehtKeinenKnopfMitGrund(): void
    {
        $this->client->loginUser($this->jobsuchendenAnlegen('wartend@example.org', zugelassen: false));
        $this->client->request('GET', '/einstellungen');

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('form.tagesmail-probemail');
        self::assertSelectorTextContains('#tagesmail .tagesmail-probemail-fehlt', 'Keine Probemail möglich');
        self::assertSelectorTextContains('#tagesmail .tagesmail-probemail-fehlt', 'Zulassung');
    }

    /**
     * Auch ohne Knopf schickt ein POST nichts, etwa aus einem Tab von vor dem Zurücksetzen der Zulassung.
     */
    public function testWartendesKontoKannPerPostNichtsSchicken(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->client->loginUser($anna);
        $crawler = $this->client->request('GET', '/einstellungen');
        $token = $crawler->filter('form.tagesmail-probemail input[name="_token"]')->attr('value');
        $this->em()->getConnection()->executeStatement('UPDATE jobsuchender SET zugelassen_am = NULL WHERE id = ?', [$anna->getId()]);

        $this->client->request('POST', '/einstellungen/tagesmail/probemail', ['_token' => $token]);

        self::assertResponseRedirects('/einstellungen#tagesmail', 303);
        self::assertCount(0, self::getMailerMessages());
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.fehler', 'Es wurde keine Mail verschickt');
    }

    public function testOhneMailversandFehltDerKnopfMitGrund(): void
    {
        self::getContainer()->set(Mailversand::class, new MailversandAttrappe(false));
        $this->client->loginUser($this->jobsuchendenAnlegen('anna@example.org'));
        $this->client->request('GET', '/einstellungen');

        self::assertSelectorNotExists('form.tagesmail-probemail');
        self::assertSelectorTextContains('#tagesmail .tagesmail-probemail-fehlt', 'Mailversand');
    }

    public function testOhneMailversandSchicktDerPostNichts(): void
    {
        $mailversand = new class implements Mailversand {
            public bool $eingerichtet = true;

            public function istEingerichtet(): bool
            {
                return $this->eingerichtet;
            }
        };
        self::getContainer()->set(Mailversand::class, $mailversand);
        $this->client->loginUser($this->jobsuchendenAnlegen('anna@example.org'));
        $crawler = $this->client->request('GET', '/einstellungen');
        $token = $crawler->filter('form.tagesmail-probemail input[name="_token"]')->attr('value');
        $mailversand->eingerichtet = false;

        $this->client->request('POST', '/einstellungen/tagesmail/probemail', ['_token' => $token]);

        self::assertResponseRedirects('/einstellungen#tagesmail', 303);
        self::assertCount(0, self::getMailerMessages());
    }

    public function testNurPerPostMitGueltigemToken(): void
    {
        $this->client->loginUser($this->jobsuchendenAnlegen('anna@example.org'));

        $this->client->request('GET', '/einstellungen/tagesmail/probemail');
        self::assertResponseStatusCodeSame(405);

        $this->client->request('POST', '/einstellungen/tagesmail/probemail', ['_token' => 'falsch']);
        self::assertResponseStatusCodeSame(403);

        $this->client->request('POST', '/einstellungen/tagesmail/probemail');
        self::assertResponseStatusCodeSame(403);
        self::assertCount(0, self::getMailerMessages());
    }

    public function testOhneAnmeldungZurAnmeldung(): void
    {
        $this->client->request('POST', '/einstellungen/tagesmail/probemail');

        self::assertResponseRedirects('/anmelden');
        self::assertCount(0, self::getMailerMessages());
    }

    private function einzigeMail(): Email
    {
        $mails = self::getMailerMessages();
        self::assertCount(1, $mails);
        self::assertInstanceOf(Email::class, $mails[0]);

        return $mails[0];
    }

    private function html(Email $mail): string
    {
        $html = $mail->getHtmlBody();
        self::assertIsString($html);

        return $html;
    }

    private function text(Email $mail): string
    {
        $text = $mail->getTextBody();
        self::assertIsString($text);

        return $text;
    }

    /**
     * Alle Zeilen der Tabellen, die eine Tagesmail ändern könnte, samt Messages im Transport.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function datenbankstand(): array
    {
        $verbindung = $this->em()->getConnection();
        $stand = [];
        foreach (['jobsuchender', 'sichtung', 'stand_verlauf', 'bewertung', 'stelle', 'anzeige', 'messenger_messages', 'llm_verbrauch'] as $tabelle) {
            /** @var list<array<string, mixed>> $zeilen */
            $zeilen = $verbindung->fetchAllAssociative('SELECT * FROM '.$tabelle.' ORDER BY 1');
            $stand[$tabelle] = $zeilen;
        }

        return $stand;
    }

    private function treffer(Jobsuchender $jobsuchender, string $titel, string $firma, string $trefferSeit): Sichtung
    {
        $am = new \DateTimeImmutable($trefferSeit);
        $stelle = new Stelle($firma, $titel, $am);
        $anzeige = new Anzeige($stelle, 'ba', 'ref-'.bin2hex(random_bytes(6)), $am);
        $anzeige->setUrl('https://www.arbeitsagentur.de/jobsuche/jobdetail/ref');
        $sichtung = new Sichtung($jobsuchender, $stelle, $am);
        $sichtung->ergebnisUebernehmen(new Sichtungsergebnis([1], [], null), $am);
        $this->em()->persist($stelle);
        $this->em()->persist($anzeige);
        $this->em()->persist($sichtung);
        $this->em()->flush();

        return $sichtung;
    }

    private function bewerten(Sichtung $sichtung, int $score): void
    {
        $antwort = Bewertungsantwort::pruefen([
            'score' => $score,
            'begruendung' => 'Begründung',
            'pro' => ['Pro'],
            'contra' => ['Contra'],
            'datengrundlage' => 'gut',
            'aus_text' => [],
        ]);
        $this->em()->persist(new Bewertung($sichtung, $antwort, 'claude-haiku-5-5', 1, new \DateTimeImmutable('2026-12-24 21:00:00')));
        $this->em()->flush();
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
