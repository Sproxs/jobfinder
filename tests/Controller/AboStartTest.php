<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\AboSchluessel;
use App\Entity\AboStart;
use App\Entity\AnschreibenUeber;
use App\Entity\Jobsuchender;
use App\Entity\Kandidatenprofil;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Message\AboAufgabeStarten;
use App\Message\AnschreibenEntwerfen;
use App\Message\AutomatischeBewerbungVorbereiten;
use App\MessageHandler\AboAufgabeStartenMessageHandler;
use App\MessageHandler\AnschreibenEntwerfenMessageHandler;
use App\MessageHandler\AutomatischeBewerbungVorbereitenMessageHandler;
use App\Repository\AnschreibenRepository;
use App\Repository\AutomatischeBewerbungRepository;
use App\Service\ClaudeAbo\AboAufgabenstart;
use App\Service\ClaudeAbo\AboAufgabeStarter;
use App\Service\ClaudeAbo\AboStartantwort;
use App\Service\ClaudeAbo\AboStartergebnis;
use App\Service\Llm\ApiKeyVerschluesselung;
use App\Service\Llm\Llm;
use App\Service\Sichtung\Sichtungsergebnis;
use App\Tests\AboAufgabeStarterAttrappe;
use App\Tests\AsyncNachrichten;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\LlmAnbieterAttrappe;
use App\Tests\LlmBauen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;

/**
 * Geplante Aufgabe im Claude-Abo sofort starten (Konzept § 4.12, ADR 0011 A10, #322): Start-Adresse und Start-Token in
 * den Einstellungen, Start, sobald ein Schritt auf das Abo zu warten beginnt, höchstens alle 5 Minuten, eine Stunde
 * nach einem Start ohne Abholung, Retry-After nach 429, Abschalten nach 401, 403 und 404. Anthropic ist eine
 * Attrappe, ohne Netz.
 */
final class AboStartTest extends WebTestCase
{
    use AsyncNachrichten;
    use ClockSensitiveTrait;
    use JobsuchendeAnlegen;
    use LlmBauen;
    use TestzustandZuruecksetzen;

    private const string JETZT = '2026-12-31 10:00:00';
    private const string ADRESSE = 'https://api.anthropic.com/v1/claude_code/routines/trig_01ABCdefGHI/fire';
    private const string TOKEN = 'sk-ant-oat01-Startgeheimnis_1234567890';

    private KernelBrowser $client;
    private AboAufgabeStarterAttrappe $anthropic;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->uhrStellen(self::JETZT);
        $anbieter = new LlmAnbieterAttrappe(modell: 'claude-sonnet-5-5');
        $anbieter->daten = ['anschreiben' => 'Über den API-Key geschrieben.'];
        self::getContainer()->set(Llm::class, $this->llmBauen($anbieter));
        $anthropic = self::getContainer()->get(AboAufgabeStarter::class);
        self::assertInstanceOf(AboAufgabeStarterAttrappe::class, $anthropic);
        $this->anthropic = $anthropic;
    }

    public function testNichtFreigegebeneKontenBekommen404(): void
    {
        $this->anmelden('anna@example.org', freigegeben: false);

        $crawler = $this->client->request('GET', '/einstellungen');
        self::assertCount(0, $crawler->filter('#abo-start'));
        $this->client->request('POST', '/einstellungen/claude-abo/start', ['_token' => 'egal', 'start_adresse' => self::ADRESSE, 'start_token' => self::TOKEN]);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('POST', '/einstellungen/claude-abo/start/loeschen', ['_token' => 'egal']);
        self::assertResponseStatusCodeSame(404);
    }

    public function testHinterlegenNurVerschluesseltUndNieWiederAngezeigtDannLoeschen(): void
    {
        $anna = $this->anmelden('anna@example.org');

        $crawler = $this->client->request('GET', '/einstellungen');
        self::assertCount(0, $crawler->filter('form.abo-start-loeschen'));
        $this->client->submit($crawler->filter('form.abo-start-formular')->form(['start_adresse' => ' '.self::ADRESSE.' ', 'start_token' => ' '.self::TOKEN.' ']));
        self::assertResponseRedirects('/einstellungen#abo-start', 303);
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('Start-Adresse und Start-Token sind gespeichert', $crawler->filter('.flash, .hinweis')->text());

        $start = $this->start($anna);
        self::assertNotNull($start);
        self::assertSame(self::ADRESSE, $start->getStartAdresse());
        self::assertNotSame(self::TOKEN, $start->getStartTokenVerschluesselt());
        self::assertStringNotContainsString('Startgeheimnis', $start->getStartTokenVerschluesselt());
        self::assertSame(self::TOKEN, self::getContainer()->get(ApiKeyVerschluesselung::class)->entschluesseln($start->getStartTokenVerschluesselt()));
        $roh = $this->em()->getConnection()->fetchOne('SELECT start_token_verschluesselt FROM abo_start WHERE id = ?', [$start->getId()]);
        self::assertIsString($roh);
        self::assertStringNotContainsString('Startgeheimnis', $roh);

        // Die Seite zeigt die Adresse, das Token nie, auch nicht im Formular
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('Startgeheimnis', $html);
        self::assertStringContainsString('Noch nicht gestartet', $crawler->filter('.abo-start-stand')->text());
        self::assertSame('', (string) $crawler->filter('#abo-start-token')->attr('value'));

        $this->client->submit($crawler->filter('form.abo-start-loeschen')->form());
        self::assertResponseRedirects('/einstellungen#abo-start', 303);
        self::assertNull($this->start($anna));
        $this->client->request('POST', '/einstellungen/claude-abo/start/loeschen', ['_token' => 'falsch']);
        self::assertResponseStatusCodeSame(403);
    }

    public function testNurAdressenDesApiTriggersUndEinTokenWerdenAngenommen(): void
    {
        $anna = $this->anmelden('anna@example.org');

        foreach ([
            ['http://api.anthropic.com/v1/claude_code/routines/trig_01/fire', self::TOKEN],
            ['https://api.anthropic.com.example.org/v1/claude_code/routines/trig_01/fire', self::TOKEN],
            ['https://example.org/v1/claude_code/routines/trig_01/fire', self::TOKEN],
            ['https://api.anthropic.com/v1/claude_code/routines/trig_01/fire?x=1', self::TOKEN],
            ['https://api.anthropic.com/v1/claude_code/routines/../messages/fire', self::TOKEN],
            ['https://api.anthropic.com/v1/claude_code/routines/trig_01', self::TOKEN],
            [self::ADRESSE, ''],
            [self::ADRESSE, 'zwei Teile'],
        ] as [$adresse, $token]) {
            $crawler = $this->client->request('GET', '/einstellungen');
            $this->client->submit($crawler->filter('form.abo-start-formular')->form(), ['start_adresse' => $adresse, 'start_token' => $token]);
            self::assertResponseRedirects('/einstellungen#abo-start', 303);
            $crawler = $this->client->followRedirect();
            self::assertStringContainsString('Nichts gespeichert', $crawler->filter('body')->text(), $adresse);
            self::assertNull($this->start($anna), $adresse);
        }
        $this->client->request('POST', '/einstellungen/claude-abo/start', ['_token' => 'falsch', 'start_adresse' => self::ADRESSE, 'start_token' => self::TOKEN]);
        self::assertResponseStatusCodeSame(403);
    }

    public function testStartetSobaldEinSchrittAufDasAboZuWartenBeginntOhneInhalte(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->einstellen($anna, AnschreibenUeber::Abo);
        $this->hinterlegen($anna);
        $this->schluesselDirektAnlegen($anna);
        $treffer = $this->trefferAnlegen($anna);

        $this->entwurfAnfordern($treffer);
        self::assertCount(1, $this->asyncNachrichten(AnschreibenEntwerfen::class));
        $this->workerArbeitet();

        self::assertCount(1, $this->anthropic->starts);
        // Nur Adresse und Token: Der Starter bekommt nichts aus dem Auftrag
        self::assertSame(['adresse' => self::ADRESSE, 'token' => self::TOKEN], $this->anthropic->starts[0]);
        self::assertEquals(new \DateTimeImmutable(self::JETZT), $this->start($anna)?->getLetzterStartAm());

        $crawler = $this->client->request('GET', '/einstellungen');
        self::assertStringContainsString('Zuletzt gestartet am 31.12.2026, 10:00 Uhr', $crawler->filter('.abo-start-stand')->text());
    }

    /**
     * Auch eine automatische Bewerbung, die auf das Abo zu warten beginnt, startet die Aufgabe sofort, und solange sie
     * wartet, startet der Lauf jede Minute erneut, sobald die Startregel es zulässt (AboAuftraege::hatOffene).
     */
    public function testWartendeAutomatischeBewerbungLoestEinenStartAus(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->einstellen($anna, AnschreibenUeber::Abo);
        $this->hinterlegen($anna);
        $schluessel = $this->schluesselDirektAnlegen($anna);
        $treffer = $this->trefferAnlegen($anna);

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        $knopf = $crawler->filter('#automatische-bewerbung form.automatische-bewerbung-vorbereiten button');
        self::assertNull($knopf->attr('disabled'));
        $this->client->submit($knopf->form());
        self::assertCount(1, $this->asyncNachrichten(AutomatischeBewerbungVorbereiten::class));
        $this->workerArbeitet();

        $sichtung = $this->em()->find(Sichtung::class, $treffer->getId());
        self::assertNotNull($sichtung);
        self::assertTrue(self::getContainer()->get(AutomatischeBewerbungRepository::class)->vonSichtung($sichtung)?->wartetAufAbo());
        self::assertSame([], self::getContainer()->get(AnschreibenRepository::class)->wartenAufAbo($this->frisch($anna)), 'nur die Bewerbung wartet');
        self::assertCount(1, $this->anthropic->starts);
        self::assertSame(['adresse' => self::ADRESSE, 'token' => self::TOKEN], $this->anthropic->starts[0]);

        // Die Aufgabe holt ab, die Bewerbung wartet weiter: nach 5 Minuten startet der Lauf erneut
        $this->uhrStellen('2026-12-31 10:02:00');
        $this->client->request('GET', '/api/abo/auftraege', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$schluessel]);
        self::assertResponseIsSuccessful();
        $this->uhrStellen('2026-12-31 10:05:00');
        $this->jedeMinute();
        self::assertCount(2, $this->anthropic->starts);
    }

    public function testMehrereSchritteKurzHintereinanderLoesenNurEinenStartAusUndNachFuenfMinutenErneut(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->einstellen($anna, AnschreibenUeber::Abo);
        $this->hinterlegen($anna);
        $schluessel = $this->schluesselDirektAnlegen($anna);
        $erster = $this->trefferAnlegen($anna, 'PHP-Entwickler (m/w/d)');
        $zweiter = $this->trefferAnlegen($anna, 'Symfony-Entwickler (m/w/d)');

        $this->entwurfAnfordern($erster);
        $this->workerArbeitet();
        self::assertCount(1, $this->anthropic->starts);
        $this->uhrStellen('2026-12-31 10:00:40');
        $this->entwurfAnfordern($zweiter);
        $this->workerArbeitet();
        self::assertCount(1, $this->anthropic->starts, 'zwei wartende Schritte kurz hintereinander, ein Start');

        // Die Aufgabe holt ab, aber es wartet weiter etwas (etwa ein neuer Schritt); vor Ablauf der 5 Minuten kein Start
        $this->uhrStellen('2026-12-31 10:02:00');
        $this->client->request('GET', '/api/abo/auftraege', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$schluessel]);
        self::assertResponseIsSuccessful();
        $this->uhrStellen('2026-12-31 10:04:59');
        $this->jedeMinute();
        self::assertCount(1, $this->anthropic->starts);

        $this->uhrStellen('2026-12-31 10:05:00');
        $this->jedeMinute();
        self::assertCount(2, $this->anthropic->starts, 'nach 5 Minuten erneut, weil noch etwas wartet');
        $this->jedeMinute();
        self::assertCount(2, $this->anthropic->starts);
    }

    public function testOhneAbholungNachEinemStartEineStundePause(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->einstellen($anna, AnschreibenUeber::Abo);
        $this->hinterlegen($anna);
        $this->schluesselDirektAnlegen($anna, zuletztDa: '2026-12-31 09:05:00');
        $this->entwurfAnfordern($this->trefferAnlegen($anna));
        $this->workerArbeitet();
        self::assertCount(1, $this->anthropic->starts);

        foreach (['10:05:00', '10:30:00', '10:59:59'] as $uhrzeit) {
            $this->uhrStellen('2026-12-31 '.$uhrzeit);
            $this->jedeMinute();
            self::assertCount(1, $this->anthropic->starts, $uhrzeit);
        }
        $this->uhrStellen('2026-12-31 11:00:00');
        $this->jedeMinute();
        self::assertCount(2, $this->anthropic->starts);
    }

    public function testBei429GiltRetryAfter(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->einstellen($anna, AnschreibenUeber::Abo);
        $this->hinterlegen($anna);
        $this->schluesselDirektAnlegen($anna);
        $this->anthropic->antwort = new AboStartantwort(AboStartergebnis::Gedrosselt, 429, new \DateTimeImmutable('2026-12-31 10:20:00'));
        $this->entwurfAnfordern($this->trefferAnlegen($anna));
        $this->workerArbeitet();
        self::assertCount(1, $this->anthropic->starts);
        self::assertEquals(new \DateTimeImmutable('2026-12-31 10:20:00'), $this->start($anna)?->getPauseBis());
        $crawler = $this->client->request('GET', '/einstellungen');
        self::assertStringContainsString('Nächster Start frühestens am 31.12.2026, 10:20 Uhr', $crawler->filter('.abo-start-stand')->text());

        $this->anthropic->antwort = new AboStartantwort(AboStartergebnis::Gestartet, 200);
        $this->uhrStellen('2026-12-31 10:19:59');
        $this->jedeMinute();
        self::assertCount(1, $this->anthropic->starts);
        $this->uhrStellen('2026-12-31 10:20:00');
        $this->jedeMinute();
        self::assertCount(2, $this->anthropic->starts, 'Retry-After vor der Stunde ohne Abholung');
        self::assertNull($this->start($anna)?->getPauseBis());
    }

    public function testAblehnungSchaltetDasStartenAbDieAboSchnittstelleBleibt(): void
    {
        foreach ([401, 403, 404] as $i => $status) {
            $anna = $this->anmelden(\sprintf('anna%d@example.org', $i));
            $this->einstellen($anna, AnschreibenUeber::Abo);
            $this->hinterlegen($anna);
            $schluessel = $this->schluesselDirektAnlegen($anna);
            $this->anthropic->starts = [];
            $this->anthropic->antwort = new AboStartantwort(AboStartergebnis::Abgelehnt, $status);
            $this->entwurfAnfordern($this->trefferAnlegen($anna));
            $this->workerArbeitet();
            self::assertCount(1, $this->anthropic->starts);
            $start = $this->start($anna);
            self::assertNotNull($start);
            self::assertTrue($start->istAbgeschaltet());
            self::assertSame($status, $start->getAbgeschaltetStatus());

            $crawler = $this->client->request('GET', '/einstellungen');
            $hinweis = $crawler->filter('.abo-start-abgeschaltet')->text();
            self::assertStringContainsString('Starten abgeschaltet', $hinweis);
            self::assertStringContainsString('HTTP '.$status, $hinweis);
            self::assertStringContainsString('holt Aufträge weiter nach ihrem Zeitplan ab', $hinweis);

            // Kein Start mehr, auch Stunden später nicht
            $this->uhrStellen('2026-12-31 13:00:00');
            $this->jedeMinute();
            self::assertCount(1, $this->anthropic->starts);
            // Der stündliche Lauf holt weiter ab
            $this->client->request('GET', '/api/abo/auftraege', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$schluessel]);
            self::assertResponseIsSuccessful();
            $daten = json_decode((string) $this->client->getResponse()->getContent(), true);
            self::assertIsArray($daten);
            self::assertIsArray($daten['auftraege']);
            self::assertCount(1, $daten['auftraege']);

            // Ein neues Token schaltet es wieder an
            $this->anthropic->antwort = new AboStartantwort(AboStartergebnis::Gestartet, 200);
            $this->hinterlegen($anna);
            self::assertFalse($this->start($anna)?->istAbgeschaltet());
            $this->jedeMinute();
            self::assertCount(2, $this->anthropic->starts);
            $this->uhrStellen(self::JETZT);
        }
    }

    public function testEinWaehrendDesAufrufsErsetztesTokenBleibtTrotzAblehnungDesAltenAn(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->einstellen($anna, AnschreibenUeber::Abo);
        $this->hinterlegen($anna);
        $this->schluesselDirektAnlegen($anna);
        $this->anthropic->antwort = new AboStartantwort(AboStartergebnis::Abgelehnt, 401);
        $neu = self::getContainer()->get(ApiKeyVerschluesselung::class)->verschluesseln('sk-ant-oat01-NeuesGeheimnis_0987654321');
        // Ein anderer Prozess hinterlegt ein neues Token, während der Start mit dem alten läuft
        $this->anthropic->waehrendDesAufrufs = function () use ($anna, $neu): void {
            $this->em()->getConnection()->executeStatement('UPDATE abo_start SET start_token_verschluesselt = ?, letzter_start_am = NULL WHERE jobsuchender_id = ?', [$neu, $anna->getId()]);
        };

        $this->entwurfAnfordern($this->trefferAnlegen($anna));
        $this->workerArbeitet();

        self::assertCount(1, $this->anthropic->starts);
        $start = $this->start($anna);
        self::assertNotNull($start);
        self::assertSame($neu, $start->getStartTokenVerschluesselt());
        self::assertFalse($start->istAbgeschaltet(), 'die Ablehnung galt dem alten Token');
    }

    /**
     * Ersetzt ein anderer Prozess das Token, nachdem das Konto gelesen wurde, aber bevor der Start unter der Sperre
     * vermerkt ist, geht das neue Token an Anthropic, nie das alte: Sonst schaltete eine Ablehnung des alten das neue ab.
     */
    public function testEinVorDemVermerkenErsetztesTokenGehtAnAnthropic(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->einstellen($anna, AnschreibenUeber::Abo);
        $this->schluesselDirektAnlegen($anna);
        $this->entwurfAnfordern($this->trefferAnlegen($anna));
        $this->workerArbeitet();
        $this->hinterlegen($anna);
        $this->anthropic->antwort = new AboStartantwort(AboStartergebnis::Abgelehnt, 401);
        $neuesToken = 'sk-ant-oat01-NeuesGeheimnis_0987654321';
        $neu = self::getContainer()->get(ApiKeyVerschluesselung::class)->verschluesseln($neuesToken);

        // Konto und Start sind schon gelesen (wie im Lauf jede Minute), dann hinterlegt ein anderer Prozess ein neues Token
        $this->em()->clear();
        $konto = $this->em()->find(Jobsuchender::class, $anna->getId());
        self::assertNotNull($konto);
        self::assertNotNull($this->em()->getRepository(AboStart::class)->findOneBy(['jobsuchender' => $anna->getId()]));
        $this->em()->getConnection()->executeStatement('UPDATE abo_start SET start_token_verschluesselt = ? WHERE jobsuchender_id = ?', [$neu, $anna->getId()]);
        self::getContainer()->get(AboAufgabenstart::class)->starten($konto);

        self::assertSame([['adresse' => self::ADRESSE, 'token' => $neuesToken]], $this->anthropic->starts);
        $start = $this->start($anna);
        self::assertNotNull($start);
        self::assertTrue($start->istAbgeschaltet(), 'abgelehnt wurde das neue Token, das gesendet wurde');
    }

    public function testEinFehlerBeiEinemKontoHaeltDenLaufFuerDieUebrigenNichtAuf(): void
    {
        $konten = [];
        foreach (['anna@example.org', 'berta@example.org'] as $email) {
            $konto = $this->anmelden($email);
            $this->einstellen($konto, AnschreibenUeber::Abo);
            $this->hinterlegen($konto);
            $this->schluesselDirektAnlegen($konto, zuletztDa: '2026-12-31 10:01:00');
            $this->entwurfAnfordern($this->trefferAnlegen($konto));
            $this->workerArbeitet();
            $konten[] = $konto;
        }
        self::assertCount(2, $this->anthropic->starts);

        $this->anthropic->waehrendDesAufrufs = static function (): void {
            throw new \RuntimeException('Verbindung weg');
        };
        $this->uhrStellen('2026-12-31 10:05:00');
        $this->jedeMinute();

        self::assertCount(4, $this->anthropic->starts, 'beide Konten versucht, obwohl der erste Start scheiterte');
        foreach ($konten as $konto) {
            self::assertEquals(new \DateTimeImmutable('2026-12-31 10:05:00'), $this->start($konto)?->getLetzterStartAm());
        }
    }

    public function testOhneTokenBleibtAllesWieBisher(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->einstellen($anna, AnschreibenUeber::Abo);
        $treffer = $this->trefferAnlegen($anna);
        $this->entwurfAnfordern($treffer);
        self::assertCount(1, $this->asyncNachrichten(AnschreibenEntwerfen::class));
        $nachricht = $this->asyncNachrichten(AnschreibenEntwerfen::class)[0];
        self::getContainer()->get(AnschreibenEntwerfenMessageHandler::class)($nachricht);

        // Der Schritt wartet wie bisher auf den nächsten Lauf der Aufgabe, ohne Anstoß und ohne Start
        $sichtung = $this->em()->find(Sichtung::class, $treffer->getId());
        self::assertNotNull($sichtung);
        self::assertTrue(self::getContainer()->get(AnschreibenRepository::class)->vonSichtung($sichtung)?->wartetAufAbo());
        self::assertCount(0, $this->asyncNachrichten(AboAufgabeStarten::class));
        $this->jedeMinute();
        self::assertSame([], $this->anthropic->starts);
    }

    public function testOhneWartendenSchrittOderOhneAboSchluesselKeinStart(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->hinterlegen($anna);
        $this->jedeMinute();
        self::assertSame([], $this->anthropic->starts, 'nichts wartet');

        // Ohne Abo-Schlüssel käme die Aufgabe nicht herein: kein Start, auch wenn etwas wartet
        $this->einstellen($anna, AnschreibenUeber::Abo);
        $this->entwurfAnfordern($this->trefferAnlegen($anna, 'Abo-Entwickler (m/w/d)'));
        $this->workerArbeitet();
        $this->jedeMinute();
        self::assertSame([], $this->anthropic->starts, 'kein Abo-Schlüssel');
        $this->schluesselDirektAnlegen($anna);
        $this->jedeMinute();
        self::assertCount(1, $this->anthropic->starts);
        $this->anthropic->starts = [];
        $this->einstellen($anna, AnschreibenUeber::ApiKey);

        // Steht die Einstellung auf „API-Key“, wartet nichts auf das Abo, auch nicht nach einem Entwurf
        $this->entwurfAnfordern($this->trefferAnlegen($anna));
        $this->workerArbeitet();
        $this->jedeMinute();
        self::assertSame([], $this->anthropic->starts);
    }

    public function testAnleitungNenntDenApiTriggerUndOpus(): void
    {
        $this->anmelden('anna@example.org');

        $crawler = $this->client->request('GET', '/einstellungen/claude-abo');
        self::assertResponseIsSuccessful();
        $anleitung = $crawler->filter('#claude-abo-anleitung');
        self::assertStringContainsString('Opus 5.6', $anleitung->filter('.claude-abo-modell')->text());
        self::assertStringNotContainsString('Sonnet', $anleitung->text());
        $schritt = $anleitung->filter('.claude-abo-api-trigger')->text();
        self::assertStringContainsString('API trigger', $schritt);
        self::assertStringContainsString('Fire URL', $schritt);
        self::assertStringContainsString('Generate token', $schritt);
        self::assertStringContainsString('Geplante Aufgabe sofort starten', $schritt);
    }

    public function testDatenschutzerklaerungNenntDasStartToken(): void
    {
        $crawler = $this->client->request('GET', '/datenschutz');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Start-Token', $crawler->filter('#claude-abo')->text());
        self::assertStringContainsString('weil Anthropic um eine Pause gebeten hat oder weil die App Anthropic beim letzten Start nicht oder nur mit einem Serverfehler erreicht hat', $crawler->filter('#claude-abo-start')->text());
        self::assertStringContainsString('keine Inhalte aus deinen Aufträgen', $crawler->filter('#anthropic-claude-abo')->text());
        self::assertStringContainsString('Start-Token', $crawler->filter('#speicherdauer-claude-abo')->text());
    }

    private function uhrStellen(string $zeit): void
    {
        self::mockTime(new \DateTimeImmutable($zeit, new \DateTimeZone('Europe/Berlin')));
    }

    private function hinterlegen(Jobsuchender $jobsuchender): void
    {
        $this->client->loginUser($this->frisch($jobsuchender));
        $crawler = $this->client->request('GET', '/einstellungen');
        $this->client->submit($crawler->filter('form.abo-start-formular')->form(['start_adresse' => self::ADRESSE, 'start_token' => self::TOKEN]));
        self::assertResponseRedirects('/einstellungen#abo-start', 303);
        self::assertNotNull($this->start($jobsuchender));
    }

    private function entwurfAnfordern(Sichtung $treffer): void
    {
        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        $knopf = $crawler->filter('#anschreiben form.anschreiben-entwerfen button');
        self::assertNull($knopf->attr('disabled'));
        $this->client->submit($knopf->form());
    }

    private function jedeMinute(): void
    {
        self::getContainer()->get(AboAufgabeStartenMessageHandler::class)(new AboAufgabeStarten());
        $this->em()->clear();
    }

    /**
     * Verarbeitet Entwürfe und Starts wie der Worker, bis der Transport leer ist.
     */
    private function workerArbeitet(): void
    {
        $async = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(ListableReceiverInterface::class, $async);
        $container = self::getContainer();
        for ($runde = 0; $runde < 5; ++$runde) {
            $umschlaege = [...$async->all()];
            if ([] === $umschlaege) {
                break;
            }
            foreach ($umschlaege as $umschlag) {
                $nachricht = $umschlag->getMessage();
                match (true) {
                    $nachricht instanceof AnschreibenEntwerfen => $container->get(AnschreibenEntwerfenMessageHandler::class)($nachricht),
                    $nachricht instanceof AutomatischeBewerbungVorbereiten => $container->get(AutomatischeBewerbungVorbereitenMessageHandler::class)($nachricht),
                    $nachricht instanceof AboAufgabeStarten => $container->get(AboAufgabeStartenMessageHandler::class)($nachricht),
                    default => null,
                };
                $async->ack($umschlag);
            }
            $this->em()->clear();
        }
    }

    private function anmelden(string $email, bool $freigegeben = true): Jobsuchender
    {
        $jobsuchender = $this->jobsuchendenAnlegen($email);
        $this->apiKeyHinterlegen($jobsuchender);
        if ($freigegeben) {
            $jobsuchender->automatischBewerbenFreigeben(new \DateTimeImmutable(self::JETZT));
        }
        $this->em()->persist(new Kandidatenprofil($jobsuchender, 'Erika Musterfrau, PHP seit 2015', 'Remote bevorzugt', new \DateTimeImmutable('2026-12-01 09:00:00')));
        $this->em()->flush();
        $this->client->loginUser($jobsuchender);

        return $jobsuchender;
    }

    private function einstellen(Jobsuchender $jobsuchender, AnschreibenUeber $wert): void
    {
        $verwaltet = $this->em()->find(Jobsuchender::class, $jobsuchender->getId());
        self::assertNotNull($verwaltet);
        $verwaltet->anschreibenUeberAendern($wert);
        $this->em()->flush();
    }

    private function frisch(Jobsuchender $jobsuchender): Jobsuchender
    {
        $this->em()->clear();
        $frisch = $this->em()->find(Jobsuchender::class, $jobsuchender->getId());
        self::assertNotNull($frisch);

        return $frisch;
    }

    private function start(Jobsuchender $jobsuchender): ?AboStart
    {
        $this->em()->clear();

        return $this->em()->getRepository(AboStart::class)->findOneBy(['jobsuchender' => $jobsuchender->getId()]);
    }

    private function schluesselDirektAnlegen(Jobsuchender $jobsuchender, ?string $zuletztDa = null): string
    {
        $klartext = 'jfabo_'.bin2hex(random_bytes(16));
        $verwaltet = $this->em()->find(Jobsuchender::class, $jobsuchender->getId());
        self::assertNotNull($verwaltet);
        $schluessel = new AboSchluessel($verwaltet, AboSchluessel::hashFuer($klartext), new \DateTimeImmutable('2026-12-29 09:00:00'));
        if (null !== $zuletztDa) {
            $schluessel->genutzt(new \DateTimeImmutable($zuletztDa));
        }
        $this->em()->persist($schluessel);
        $this->em()->flush();

        return $klartext;
    }

    private function trefferAnlegen(Jobsuchender $jobsuchender, string $titel = 'PHP-Entwickler (m/w/d)'): Sichtung
    {
        $verwaltet = $this->em()->find(Jobsuchender::class, $jobsuchender->getId());
        self::assertNotNull($verwaltet);
        $am = new \DateTimeImmutable('2026-12-01 10:00:00');
        $stelle = new Stelle('Muster GmbH', $titel, $am);
        $stelle->setBeschreibung('Wir suchen eine PHP-Entwicklerin mit Symfony-Erfahrung.');
        $sichtung = new Sichtung($verwaltet, $stelle, $am);
        $sichtung->ergebnisUebernehmen(new Sichtungsergebnis([1], []), $am);
        $this->em()->persist($stelle);
        $this->em()->persist($sichtung);
        $this->em()->flush();

        return $sichtung;
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
