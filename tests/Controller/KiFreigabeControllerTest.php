<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Jobsuchender;
use App\Entity\KiFreigabe;
use App\Entity\KiFreigabeAnfrage;
use App\Entity\KiFunktion;
use App\Entity\LlmVerbrauch;
use App\Entity\LlmZweck;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Repository\KiFreigabeAnfrageRepository;
use App\Repository\KiFreigabeRepository;
use App\Service\Konto\Mailversand;
use App\Service\Sichtung\Sichtungsergebnis;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\LlmBauen;
use App\Tests\MailversandAttrappe;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Mime\Email;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/**
 * KI-Freigabe in der Oberfläche (#196, ADR 0008): Schalter in der Kontenliste, Zustimmung und Beenden in Einstellungen
 * und Trefferliste, Anzeige in den Einstellungen und Summen auf der Statusseite. Dazu die Anfrage durch den
 * Jobsuchenden mit Freigeben, Ablehnen und Zurückziehen (#197).
 */
final class KiFreigabeControllerTest extends WebTestCase
{
    use TestzustandZuruecksetzen;
    use JobsuchendeAnlegen;
    use LlmBauen;
    use ClockSensitiveTrait;

    private const string JETZT = '2026-12-14 10:00:00';

    private KernelBrowser $client;
    private Jobsuchender $admin;
    private Jobsuchender $anna;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        self::mockTime(new \DateTimeImmutable(self::JETZT, new \DateTimeZone('Europe/Berlin')));
        $this->admin = $this->jobsuchendenAnlegen('admin@example.org', istAdmin: true);
        $this->apiKeyHinterlegen($this->admin);
        $this->anna = $this->jobsuchendenAnlegen('anna@example.org');
    }

    public function testDieKontenlisteZeigtJeKontoDenSchalterMitVorbelegtemTageslimitAusserFuerDasEigene(): void
    {
        $this->client->loginUser($this->admin);
        $crawler = $this->client->request('GET', '/konten');

        self::assertResponseIsSuccessful();
        $anna = $this->zeile($crawler, 'anna@example.org');
        self::assertSame('aus', self::stand($anna));
        self::assertCount(1, $anna->filter('form.ki-freigabe-schalter'));
        self::assertSame('300', $anna->filter('input[name="tageslimit"]')->attr('value'), 'vorbelegt mit LLM_TAGESLIMIT');
        self::assertCount(3, $anna->filter('input[name="funktionen[]"]'), 'ein Schalter je Funktion');
        self::assertCount(0, $anna->filter('input[name="funktionen[]"][checked]'), 'beim neuen Freigeben ist keiner angehakt');
        self::assertCount(0, $this->zeile($crawler, 'admin@example.org')->filter('form.ki-freigabe-schalter'), 'kein Schalter für das eigene Konto');
    }

    public function testEinschaltenSpeichertDieFreigabeUndSchicktDieMail(): void
    {
        $this->client->loginUser($this->admin);
        $crawler = $this->client->request('GET', '/konten');
        $formular = $this->zeile($crawler, 'anna@example.org')->filter('form.ki-freigabe-schalter')->form();
        foreach ($this->schalter($formular) as $an) {
            $an->tick();
        }
        $formular['tageslimit'] = '40';

        $this->client->submit($formular);

        self::assertResponseRedirects('/konten#konto-'.$this->anna->getId(), 303);
        self::assertQueuedEmailCount(1);
        $mail = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $mail);
        self::assertSame('anna@example.org', $mail->getTo()[0]->getAddress());
        self::assertStringContainsString('/einstellungen#ki-freigabe', (string) $mail->getTextBody());

        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('main > .hinweis.erfolg', 'KI-Freigabe für anna@example.org erteilt: Bewerten, Vorausfüllen und Anschreiben (Tageslimit 40, Tageslimit Anschreiben 5)');
        $anna = $this->zeile($crawler, 'anna@example.org');
        self::assertSame('wartet auf Zustimmung', self::stand($anna));
        self::assertSame('admin@example.org', trim($anna->filter('.freigegeben-von')->text()));
        self::assertSame('Bewerten und Vorausfüllen: 40', trim($anna->filter('.freigabe-tageslimit .tageslimit-bewerten')->text()));
        self::assertCount(3, $anna->filter('input[name="funktionen[]"][checked]'));

        $freigabe = $this->freigabe($this->anna);
        self::assertSame($this->admin->getId(), $freigabe->getAdmin()?->getId());
        self::assertSame(40, $freigabe->getTageslimit());
    }

    public function testOhneMailversandSagtDieSeiteDassKeineMailRausging(): void
    {
        $this->client->disableReboot();
        self::getContainer()->set(Mailversand::class, new MailversandAttrappe(eingerichtet: false));
        $this->client->loginUser($this->admin);

        $this->schalten($this->anna, an: true, tageslimit: '10');

        self::assertResponseRedirects();
        self::assertQueuedEmailCount(0);
        $this->client->followRedirect();
        self::assertSelectorTextContains('main > .hinweis.erfolg', 'keine Mail');
        self::assertNotNull(self::getContainer()->get(KiFreigabeRepository::class)->vonJobsuchendem($this->anna));
    }

    public function testDasTageslimitLaesstSichSpaeterAendernUndAusschaltenSchicktEineKurzeMail(): void
    {
        $this->client->loginUser($this->admin);
        $this->schalten($this->anna, an: true, tageslimit: '40');
        self::assertQueuedEmailCount(1);
        $this->schalten($this->anna, an: true, tageslimit: '15');
        self::assertQueuedEmailCount(0, message: 'das Ändern schickt keine Mail');
        self::assertSame(15, $this->freigabe($this->anna)->getTageslimit());

        $this->schalten($this->anna, an: false, tageslimit: '15');

        self::assertResponseRedirects();
        self::assertTrue($this->freigabe($this->anna)->istBeendet());
        self::assertQueuedEmailCount(1);
        $mail = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $mail);
        self::assertSame('anna@example.org', $mail->getTo()[0]->getAddress());
        self::assertSame('Jobfinder: KI über den Betreiber beendet', $mail->getSubject());
        $text = (string) $mail->getTextBody();
        self::assertStringContainsString('die KI über das Anthropic-Konto des Betreibers ist für dich beendet', $text);
        self::assertStringNotContainsString('KI-Bewertung', $text, 'die Mail gilt für jede Funktion (#287)');
        self::assertStringContainsString('Mit einem eigenen Anthropic-API-Key', $text, 'eigener Key möglich');
        self::assertStringContainsString('/einstellungen#ki-freigabe', $text);
        $crawler = $this->client->followRedirect();
        self::assertSame('aus', self::stand($this->zeile($crawler, 'anna@example.org')));
    }

    public function testEinUngueltigesTageslimitAendertNichts(): void
    {
        $this->client->loginUser($this->admin);

        $this->schalten($this->anna, an: true, tageslimit: '-3');

        $this->client->followRedirect();
        self::assertSelectorTextContains('main > .hinweis.fehler', 'ganze Zahl ab 0');
        self::assertNull(self::getContainer()->get(KiFreigabeRepository::class)->vonJobsuchendem($this->anna));
    }

    public function testUngueltigesCsrfTokenGibt403(): void
    {
        $this->client->loginUser($this->admin);

        $this->client->request('POST', '/konten/'.$this->anna->getId().'/ki-freigabe', ['_token' => 'falsch', 'funktionen' => ['bewerten', 'vorausfuellen'], 'tageslimit' => '10']);

        self::assertResponseStatusCodeSame(403);
        self::assertNull(self::getContainer()->get(KiFreigabeRepository::class)->vonJobsuchendem($this->anna));
    }

    public function testNurAdminsSchalten(): void
    {
        $bert = $this->jobsuchendenAnlegen('bert@example.org');
        $this->client->loginUser($bert);

        $this->client->request('POST', '/konten/'.$this->anna->getId().'/ki-freigabe', ['_token' => 'egal', 'funktionen' => ['bewerten', 'vorausfuellen'], 'tageslimit' => '10']);

        self::assertResponseStatusCodeSame(403);
    }

    public function testFuerDasEigeneKontoGibtEsKeineFreigabe(): void
    {
        $this->client->loginUser($this->admin);

        $this->schalten($this->admin, an: true, tageslimit: '10');

        self::assertResponseStatusCodeSame(403);
        self::assertNull(self::getContainer()->get(KiFreigabeRepository::class)->vonJobsuchendem($this->admin));
    }

    /**
     * Ein wartendes Konto (#198) steht nicht in der Kontenliste; Schalter und Ablehnen einer Anfrage gibt es dafür nicht.
     */
    public function testFuerEinWartendesKontoGibtEsKeinenSchalterUndKeinAblehnenDerAnfrage(): void
    {
        $wartend = $this->jobsuchendenAnlegen('wartend@example.org', zugelassen: false);
        $this->anfrageAnlegen($wartend, '2026-12-12 08:00:00');
        $id = (int) $wartend->getId();
        $this->client->loginUser($this->admin);

        $this->schalten($wartend, an: true, tageslimit: '10');
        self::assertResponseStatusCodeSame(404);
        self::assertNull(self::getContainer()->get(KiFreigabeRepository::class)->vonJobsuchendem($wartend));

        $this->client->request('POST', '/konten/'.$id.'/ki-freigabe-anfrage/ablehnen', ['_token' => $this->token('ki-freigabe-anfrage-ablehnen-'.$id)]);
        self::assertResponseStatusCodeSame(404);
        self::assertFalse($this->anfrage($wartend)->istAbgelehnt());
    }

    public function testFremdeFreigabenSiehtDerAdminMitDemFreigebendenAdminAberAendertSieNicht(): void
    {
        $zweiter = $this->jobsuchendenAnlegen('zweiter-admin@example.org', istAdmin: true);
        $this->kiFreigabeAnlegen($this->anna, $this->admin, tageslimit: 40);
        $this->client->loginUser($zweiter);

        $crawler = $this->client->request('GET', '/konten');
        $anna = $this->zeile($crawler, 'anna@example.org');
        self::assertSame('aktiv', self::stand($anna));
        self::assertSame('admin@example.org', trim($anna->filter('.freigegeben-von')->text()));
        self::assertCount(0, $anna->filter('form.ki-freigabe-schalter'));

        $this->schalten($this->anna, an: false, tageslimit: '40');
        self::assertResponseStatusCodeSame(403);
        self::assertFalse($this->freigabe($this->anna)->istBeendet());
    }

    /**
     * Zwei Admins schalten gleichzeitig ein: Der zweite sieht beim Lesen noch keine Freigabe (simuliert mit einem
     * Repository, das die Freigabe des ersten nicht sieht) und stößt beim Speichern auf sie. Statt einer Fehlerseite
     * gibt es eine Meldung, die Freigabe des ersten bleibt.
     */
    public function testSchaltenZweiAdminsGleichzeitigEinBekommtDerZweiteEineMeldung(): void
    {
        $zweiter = $this->jobsuchendenAnlegen('zweiter-admin@example.org', istAdmin: true);
        $this->client->loginUser($this->admin);
        $token = $this->token('ki-freigabe-'.$this->anna->getId());
        $this->kiFreigabeAnlegen($this->anna, $zweiter, tageslimit: 10, zugestimmtAm: null);
        // Frischer Kernel, damit sich das Repository noch ersetzen lässt
        $this->client->getKernel()->shutdown();
        $this->client->getKernel()->boot();
        $this->client->disableReboot();
        $container = $this->client->getContainer();
        $container->set(KiFreigabeRepository::class, new class($container->get('doctrine')) extends KiFreigabeRepository {
            public function vonJobsuchendem(Jobsuchender $jobsuchender): ?KiFreigabe
            {
                return null;
            }
        });

        $this->client->request('POST', '/konten/'.$this->anna->getId().'/ki-freigabe', ['_token' => $token, 'funktionen' => ['bewerten', 'vorausfuellen'], 'tageslimit' => '50']);

        self::assertResponseRedirects('/konten#konto-'.$this->anna->getId(), 303);
        self::assertQueuedEmailCount(0);
        // Neuer Kernel für die nächste Anfrage: Nach dem Fehler beim Speichern ist der EntityManager geschlossen
        $this->client->enableReboot();
        $this->client->followRedirect();
        self::assertSelectorTextContains('main > .hinweis.fehler', 'Gerade hat ein anderer Admin diesem Konto die KI freigegeben');
        $anna = $this->zeile($this->client->getCrawler(), 'anna@example.org');
        self::assertSame('zweiter-admin@example.org', trim($anna->filter('.freigegeben-von')->text()));
        self::assertSame('Bewerten und Vorausfüllen: 10', trim($anna->filter('.freigabe-tageslimit .tageslimit-bewerten')->text()));
    }

    public function testDieKontenlisteZeigtRuhendeFreigabenUndCallsUeberAdminKeys(): void
    {
        $bert = $this->jobsuchendenAnlegen('bert@example.org');
        $freigabe = $this->kiFreigabeAnlegen($this->anna, $this->admin, tageslimit: 40);
        $freigabe->tageslimitSenken(5);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->flush();
        $zweiter = $this->jobsuchendenAnlegen('zweiter-admin@example.org', istAdmin: true);
        $this->kiFreigabeAnlegen($bert, $zweiter);
        $this->call($this->anna, '2026-12-14 08:00', $this->admin);
        $this->call($this->anna, '2026-12-01 08:00', $this->admin);
        $this->call($this->anna, '2026-12-14 09:00');
        $this->client->loginUser($this->admin);

        $crawler = $this->client->request('GET', '/konten');

        $anna = $this->zeile($crawler, 'anna@example.org');
        self::assertSame('aktiv', self::stand($anna));
        self::assertStringContainsString('vom Jobsuchenden auf 5 gesenkt', $anna->filter('.freigabe-tageslimit')->text());
        self::assertSame('Bewerten und Vorausfüllen: 1', trim($anna->filter('.calls-admin-heute .calls-bewerten')->text()));
        self::assertSame('Bewerten und Vorausfüllen: 2', trim($anna->filter('.calls-admin-30-tage .calls-bewerten')->text()));
        self::assertSame('2', trim($anna->filter('.calls-heute')->text()), 'alle Calls wie bisher');
        self::assertSame('ruht', self::stand($this->zeile($crawler, 'bert@example.org')), 'der zweite Admin hat keinen Key');
        self::assertStringNotContainsString(self::TEST_API_KEY, (string) $this->client->getResponse()->getContent());
    }

    public function testDieKontenlisteZeigtDenSchalterAnschreibenNichtAngehaktMitEigenemTageslimitUndDemModell(): void
    {
        $this->client->loginUser($this->admin);
        $crawler = $this->client->request('GET', '/konten');

        $anna = $this->zeile($crawler, 'anna@example.org');
        self::assertCount(1, $anna->filter('input[name="funktionen[]"][value="anschreiben"]'));
        self::assertCount(0, $anna->filter('input[name="funktionen[]"][value="anschreiben"][checked]'), 'nicht angehakt');
        self::assertSame('5', $anna->filter('input[name="tageslimit_anschreiben"]')->attr('value'), 'vorbelegt mit 5');
        self::assertSame('number', $anna->filter('input[name="tageslimit_anschreiben"]')->attr('type'));
        self::assertSame('0', $anna->filter('input[name="tageslimit_anschreiben"]')->attr('min'));
        $modell = $anna->filter('.anschreiben-modell')->text();
        self::assertStringContainsString('teureren Modell', $modell);
        self::assertStringContainsString('LLM_MODELL_ANSCHREIBEN', $modell);
        self::assertStringContainsString('claude-', $modell);
        self::assertSame('aus', trim(substr($anna->filter('.ki-funktion-stand[data-funktion="anschreiben"]')->text(), \strlen('Anschreiben:'))));
    }

    public function testAnschreibenFreigebenMitEigenemTageslimitUndDieMailNenntDieDaten(): void
    {
        $this->client->loginUser($this->admin);
        $id = $this->anna->getId();

        $this->client->request('POST', '/konten/'.$id.'/ki-freigabe', ['_token' => $this->token('ki-freigabe-'.$id), 'funktionen' => ['bewerten', 'anschreiben'], 'tageslimit' => '40', 'tageslimit_anschreiben' => '3']);

        self::assertResponseRedirects('/konten#konto-'.$id, 303);
        self::assertQueuedEmailCount(1);
        $mail = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $mail);
        self::assertStringContainsString('Ansprechpartner des Treffers mit allen Angaben', (string) $mail->getTextBody());
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('main > .hinweis.erfolg', 'KI-Freigabe für anna@example.org erteilt: Bewerten und Anschreiben (Tageslimit 40, Tageslimit Anschreiben 3)');
        $anna = $this->zeile($crawler, 'anna@example.org');
        self::assertSame('wartet auf Zustimmung', trim(substr($anna->filter('.ki-funktion-stand[data-funktion="anschreiben"]')->text(), \strlen('Anschreiben:'))));
        self::assertSame('Anschreiben: 3', trim($anna->filter('.freigabe-tageslimit .tageslimit-anschreiben')->text()));
        self::assertSame('3', $anna->filter('input[name="tageslimit_anschreiben"]')->attr('value'));
        $freigabe = $this->freigabe($this->anna);
        self::assertSame(3, $freigabe->getTageslimitAnschreiben());
        self::assertSame([KiFunktion::Bewerten, KiFunktion::Anschreiben], $freigabe->funktionen());

        // Ändern ohne Mail, die Meldung nennt das neue Tageslimit für Anschreiben
        $this->client->request('POST', '/konten/'.$id.'/ki-freigabe', ['_token' => $this->token('ki-freigabe-'.$id), 'funktionen' => ['bewerten', 'anschreiben'], 'tageslimit' => '40', 'tageslimit_anschreiben' => '7']);
        self::assertQueuedEmailCount(0);
        $this->client->followRedirect();
        self::assertSelectorTextContains('main > .hinweis.erfolg', 'das Tageslimit für Anschreiben ist jetzt 7');
        self::assertSame(7, $this->freigabe($this->anna)->getTageslimitAnschreiben());

        // Ein ungültiges Tageslimit für Anschreiben ändert nichts
        $this->client->request('POST', '/konten/'.$id.'/ki-freigabe', ['_token' => $this->token('ki-freigabe-'.$id), 'funktionen' => ['anschreiben'], 'tageslimit' => '40', 'tageslimit_anschreiben' => '-1']);
        $this->client->followRedirect();
        self::assertSelectorTextContains('main > .hinweis.fehler', 'ganze Zahl ab 0');
        self::assertSame([KiFunktion::Bewerten, KiFunktion::Anschreiben], $this->freigabe($this->anna)->funktionen());
    }

    public function testDieKontenlisteZeigtTageslimitsUndCallsUeberDenAdminKeyGetrenntNachAnschreiben(): void
    {
        $freigabe = $this->kiFreigabeAnlegen($this->anna, $this->admin, tageslimit: 40, funktionen: KiFunktion::cases(), tageslimitAnschreiben: 6);
        $freigabe->tageslimitAnschreibenSenken(2);
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $this->call($this->anna, '2026-12-14 08:00', $this->admin);
        $this->call($this->anna, '2026-12-14 08:30', $this->admin, zweck: LlmZweck::Anschreiben);
        $this->call($this->anna, '2026-12-14 08:45', $this->admin, zweck: LlmZweck::Ueberarbeiten);
        $this->call($this->anna, '2026-12-01 08:00', $this->admin, zweck: LlmZweck::Anschreiben);
        $this->client->loginUser($this->admin);

        $crawler = $this->client->request('GET', '/konten');

        $anna = $this->zeile($crawler, 'anna@example.org');
        self::assertSame('Bewerten und Vorausfüllen: 40', trim($anna->filter('.freigabe-tageslimit .tageslimit-bewerten')->text()));
        self::assertSame('Anschreiben: 6 (vom Jobsuchenden auf 2 gesenkt)', trim($anna->filter('.freigabe-tageslimit .tageslimit-anschreiben')->text()));
        self::assertSame('Bewerten und Vorausfüllen: 1', trim($anna->filter('.calls-admin-heute .calls-bewerten')->text()));
        self::assertSame('Anschreiben: 2', trim($anna->filter('.calls-admin-heute .calls-anschreiben')->text()));
        self::assertSame('Bewerten und Vorausfüllen: 1', trim($anna->filter('.calls-admin-30-tage .calls-bewerten')->text()));
        self::assertSame('Anschreiben: 3', trim($anna->filter('.calls-admin-30-tage .calls-anschreiben')->text()));
        self::assertSame('aktiv', trim(substr($anna->filter('.ki-funktion-stand[data-funktion="anschreiben"]')->text(), \strlen('Anschreiben:'))));
    }

    /**
     * Zustimmen, Ablehnen und Beenden laufen für Anschreiben wie für die anderen Funktionen (#287, #288); der Hinweis
     * nennt die Daten der Anschreiben.
     */
    public function testAnschreibenZustimmenAblehnenUndBeendenWieDieAnderenFunktionen(): void
    {
        $this->kiFreigabeAnlegen($this->anna, $this->admin, funktionen: [KiFunktion::Bewerten]);
        $freigabe = $this->freigabe($this->anna);
        $freigabe->funktionenSetzen([KiFunktion::Bewerten, KiFunktion::Anschreiben], new \DateTimeImmutable('2026-12-14 09:00:00'));
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $this->client->loginUser($this->anna);

        $crawler = $this->client->request('GET', '/einstellungen');
        $hinweis = preg_replace('/\s+/', ' ', $crawler->filter('#ki-freigabe-zustimmung .ki-funktion-wartend[data-funktion="anschreiben"]')->text()) ?? '';
        self::assertStringContainsString('dein Lebenslauf, deine Prioritäten, dein Musteranschreiben, die Stelle und die Ansprechpartner des Treffers mit allen Angaben', $hinweis);
        self::assertStringContainsString('beim Überarbeiten statt der Ansprechpartner der aktuelle Text und deine Anweisung', $hinweis);

        // Ablehnen nimmt nur Anschreiben heraus
        $this->client->submit($crawler->filter('#ki-freigabe-zustimmung')->selectButton('Ablehnen')->form());
        self::assertSame([KiFunktion::Bewerten], $this->freigabe($this->anna)->funktionen());

        // Erneut dazugeschaltet: Zustimmen, dann Tageslimit für Anschreiben senken und Anschreiben einzeln beenden
        $freigabe = $this->freigabe($this->anna);
        $freigabe->funktionenSetzen([KiFunktion::Bewerten, KiFunktion::Anschreiben], new \DateTimeImmutable(self::JETZT));
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $crawler = $this->client->request('GET', '/einstellungen');
        $this->client->submit($crawler->filter('#ki-freigabe-zustimmung')->selectButton('Zustimmen')->form());
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('main > .hinweis.erfolg', 'für Anschreiben');
        self::assertTrue($this->freigabe($this->anna)->istZugestimmtFuer(KiFunktion::Anschreiben));
        self::assertSelectorTextContains('#ki-freigabe .ki-freigabe-aktiv', 'Anschreiben mit eigenem Tageslimit 5');

        $this->client->submit($crawler->filter('form.ki-freigabe-tageslimit-anschreiben')->form(), ['tageslimit' => '6']);
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('main > .hinweis.fehler', 'lässt sich nur senken');
        $this->client->submit($crawler->filter('form.ki-freigabe-tageslimit-anschreiben')->form(), ['tageslimit' => '2']);
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('main > .hinweis.erfolg', 'Tageslimit für Anschreiben über den Betreiber ist jetzt 2');
        self::assertSame(2, $this->freigabe($this->anna)->wirksamesTageslimitAnschreiben());
        self::assertSame(300, $this->freigabe($this->anna)->wirksamesTageslimit(), 'das andere Tageslimit bleibt');

        $this->client->submit($crawler->filter('#ki-freigabe .ki-funktion[data-funktion="anschreiben"]')->selectButton('Beenden')->form());
        $this->client->followRedirect();
        self::assertSelectorTextContains('main > .hinweis.erfolg', 'Anschreiben über den Betreiber ist beendet');
        self::assertSame([KiFunktion::Bewerten], $this->freigabe($this->anna)->funktionen());
        self::assertQueuedEmailCount(0);
    }

    public function testDieUebersichtZumKontoZeigtFuerAnschreibenDasLimitDesWegs(): void
    {
        $this->kiFreigabeAnlegen($this->anna, $this->admin, funktionen: [KiFunktion::Anschreiben], tageslimitAnschreiben: 4);
        $this->call($this->anna, '2026-12-14 08:30', $this->admin, zweck: LlmZweck::Anschreiben);
        $this->client->loginUser($this->anna);

        $this->client->request('GET', '/einstellungen');

        self::assertSelectorTextContains('#konto-llm .limit-anschreiben', 'Anschreiben: heute 1 von 4 Calls für Entwürfe und Überarbeitungen über den Betreiber');
    }

    public function testDerJobsuchendeStimmtInDenEinstellungenNachDemHinweisZu(): void
    {
        $this->kiFreigabeAnlegen($this->anna, $this->admin, tageslimit: 40, zugestimmtAm: null);
        $this->client->loginUser($this->anna);

        $crawler = $this->client->request('GET', '/einstellungen');
        self::assertSelectorTextContains('#ki-freigabe .datenweitergabe', 'über das Anthropic-Konto des Betreibers an Anthropic: dein Lebenslauf, deine Prioritäten und die Stelle');
        self::assertSelectorTextContains('#konto-llm .nicht-eingerichtet', 'Kein API-Key hinterlegt');

        $this->client->submit($crawler->selectButton('Zustimmen')->form());

        self::assertResponseRedirects('/einstellungen#ki-freigabe', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('#ki-freigabe .ki-freigabe-aktiv', 'KI über den Betreiber (Tageslimit 40)');
        self::assertSelectorTextContains('#konto-llm .ki-freigabe-weg', 'KI über den Betreiber (Tageslimit 40)');
        self::assertSelectorNotExists('#konto-llm .nicht-eingerichtet');
        $this->assertBeideFunktionenMitEinemKlickZugestimmt($this->freigabe($this->anna));
    }

    public function testDieTrefferlisteZeigtDenHinweisMitZustimmung(): void
    {
        $this->kiFreigabeAnlegen($this->anna, $this->admin, tageslimit: 40, zugestimmtAm: null);
        $this->client->loginUser($this->anna);

        $crawler = $this->client->request('GET', '/');
        self::assertSelectorTextContains('#ki-freigabe-zustimmung', 'über das Anthropic-Konto des Betreibers an Anthropic');
        $this->client->submit($crawler->selectButton('Zustimmen')->form());

        self::assertResponseRedirects('/', 303);
        $this->client->followRedirect();
        self::assertSelectorNotExists('#ki-freigabe-zustimmung');
        $this->assertBeideFunktionenMitEinemKlickZugestimmt($this->freigabe($this->anna));
    }

    public function testZustimmenBrauchtEinGueltigesCsrfToken(): void
    {
        $this->kiFreigabeAnlegen($this->anna, $this->admin, zugestimmtAm: null);
        $this->client->loginUser($this->anna);

        foreach (['zustimmen', 'beenden', 'funktion-beenden', 'tageslimit', 'hinweis-ausblenden'] as $aktion) {
            $this->client->request('POST', '/einstellungen/ki-freigabe/'.$aktion, ['_token' => 'falsch']);
            self::assertResponseStatusCodeSame(403, $aktion);
        }
        self::assertFalse($this->freigabe($this->anna)->istZugestimmtFuer(KiFunktion::Bewerten));
    }

    public function testDerJobsuchendeBeendetDieFreigabeJederzeitOhneMail(): void
    {
        $this->kiFreigabeAnlegen($this->anna, $this->admin);
        $this->client->loginUser($this->anna);

        $crawler = $this->client->request('GET', '/einstellungen');
        $this->client->submit($crawler->selectButton('Freigabe beenden')->form());

        self::assertResponseRedirects();
        self::assertQueuedEmailCount(0);
        self::assertNull(self::getContainer()->get(KiFreigabeRepository::class)->vonJobsuchendem($this->anna));
    }

    public function testDerJobsuchendeKannDasTageslimitNurSenken(): void
    {
        $this->kiFreigabeAnlegen($this->anna, $this->admin, tageslimit: 40);
        $this->client->loginUser($this->anna);

        $this->client->request('POST', '/einstellungen/ki-freigabe/tageslimit', [
            '_token' => $this->token('ki-freigabe-tageslimit'),
            'tageslimit' => '41',
        ]);
        $this->client->followRedirect();
        self::assertSelectorTextContains('main > .hinweis.fehler', 'lässt sich nur senken');
        self::assertNull($this->freigabe($this->anna)->getTageslimitJobsuchender());

        $this->client->request('POST', '/einstellungen/ki-freigabe/tageslimit', [
            '_token' => $this->token('ki-freigabe-tageslimit'),
            'tageslimit' => '7',
        ]);
        $this->client->followRedirect();
        self::assertSelectorTextContains('main > .hinweis.erfolg', 'jetzt 7 Calls');
        self::assertSelectorTextContains('#ki-freigabe .ki-freigabe-aktiv', 'KI über den Betreiber (Tageslimit 7)');
        self::assertSame(7, $this->freigabe($this->anna)->wirksamesTageslimit());
    }

    public function testRuhtDieFreigabeSagenEinstellungenUndTrefferlisteWarum(): void
    {
        $this->kiFreigabeAnlegen($this->anna, $this->admin);
        $this->apiKeyAlsUngueltigMarkieren($this->admin, new \DateTimeImmutable('2026-12-13 10:00'));
        $this->client->loginUser($this->anna);

        $this->client->request('GET', '/einstellungen');
        self::assertSelectorTextContains('#ki-freigabe .ki-freigabe-ruht', 'ruht');
        self::assertSelectorTextContains('#konto-llm .ki-freigabe-weg', 'KI über den Betreiber: ruht');
        self::assertSelectorTextContains('#konto-llm .nicht-eingerichtet', 'KI über den Betreiber ruht');

        $this->trefferAnlegen($this->anna, 'Entwickler (m/w/d)', '2026-12-14 08:00:00');
        $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $this->client->getCrawler()->filter('article.treffer .treffer-bewertung-aus'));
        self::assertSelectorTextContains('article.treffer .treffer-bewertung-aus', 'Bewertung aus: Key des Betreibers fehlt');
    }

    /**
     * Je Funktion (#287): Die Kontenliste zeigt den Stand jeder Funktion und hakt die freigegebenen an.
     */
    public function testDieKontenlisteZeigtJeFunktionDenStand(): void
    {
        $freigabe = $this->kiFreigabeAnlegen($this->anna, $this->admin, zugestimmtAm: null);
        $freigabe->zustimmen([KiFunktion::Bewerten], new \DateTimeImmutable('2026-12-13 10:00:00'));
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $bert = $this->jobsuchendenAnlegen('bert@example.org');
        $this->kiFreigabeAnlegen($bert, $this->admin, funktionen: [KiFunktion::Vorausfuellen]);
        $this->apiKeyAlsUngueltigMarkieren($this->admin, new \DateTimeImmutable('2026-12-13 11:00'));
        $this->client->loginUser($this->admin);

        $crawler = $this->client->request('GET', '/konten');

        $anna = $this->zeile($crawler, 'anna@example.org');
        self::assertSame('Bewerten: ruht, Vorausfüllen: wartet auf Zustimmung', self::stand($anna));
        self::assertSame('ruht', $anna->filter('.ki-funktion-stand[data-funktion="bewerten"]')->attr('data-stand'));
        self::assertCount(2, $anna->filter('input[name="funktionen[]"][checked]'));
        $bertZeile = $this->zeile($crawler, 'bert@example.org');
        self::assertSame('Bewerten: aus, Vorausfüllen: ruht', self::stand($bertZeile));
        self::assertCount(1, $bertZeile->filter('input[name="funktionen[]"][checked]'));
        self::assertSame('vorausfuellen', $bertZeile->filter('input[name="funktionen[]"][checked]')->attr('value'));
    }

    public function testSpeichernOhneHakenErteiltNichtsUndDieSeiteSagtDas(): void
    {
        $this->client->loginUser($this->admin);

        $this->schalten($this->anna, an: false, tageslimit: '40');

        self::assertQueuedEmailCount(0);
        $this->client->followRedirect();
        self::assertSelectorTextContains('main > .hinweis', 'Keine Funktion angehakt: Für anna@example.org ist nichts freigegeben, und es ging keine Mail raus.');
        self::assertNull(self::getContainer()->get(KiFreigabeRepository::class)->vonJobsuchendem($this->anna));
    }

    public function testAendertDerAdminEinzelneFunktionenNenntDieMeldungDieAenderungUndEsGehtKeineMailRaus(): void
    {
        $this->kiFreigabeAnlegen($this->anna, $this->admin, tageslimit: 40, funktionen: [KiFunktion::Bewerten]);
        $this->client->loginUser($this->admin);

        $this->schalten($this->anna, an: ['vorausfuellen'], tageslimit: '40');

        self::assertQueuedEmailCount(0);
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('main > .hinweis.erfolg', 'KI-Freigabe für anna@example.org geändert: Vorausfüllen kommt dazu (wartet auf die Zustimmung des Jobsuchenden); Bewerten fällt weg.');
        self::assertSame('Bewerten: aus, Vorausfüllen: wartet auf Zustimmung', self::stand($this->zeile($crawler, 'anna@example.org')));

        $this->schalten($this->anna, an: false, tageslimit: '40');
        self::assertQueuedEmailCount(1, message: 'keine Funktion mehr: die ganze Freigabe endet mit Mail');
        $this->client->followRedirect();
        self::assertSelectorTextContains('main > .hinweis.erfolg', 'Keine Funktion mehr angehakt: KI-Freigabe für anna@example.org beendet');
        self::assertTrue($this->freigabe($this->anna)->istBeendet());
    }

    /**
     * Kommt eine Funktion dazu, nennt der Hinweis in Trefferliste und Einstellungen nur sie und ihre Daten; „Ablehnen“
     * nimmt nur sie aus der Freigabe, „Zustimmen“ gilt nur für sie (#287).
     */
    public function testEineDazugeschalteteFunktionNenntDerHinweisAlleinMitIhrenDaten(): void
    {
        $freigabe = $this->kiFreigabeAnlegen($this->anna, $this->admin, funktionen: [KiFunktion::Bewerten]);
        $freigabe->funktionenSetzen([KiFunktion::Bewerten, KiFunktion::Vorausfuellen], new \DateTimeImmutable('2026-12-14 09:00:00'));
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $this->client->loginUser($this->anna);

        $crawler = $this->client->request('GET', '/');
        self::assertSelectorTextContains('#ki-freigabe-zustimmung', 'Deine bisherigen Funktionen laufen weiter');
        self::assertCount(1, $crawler->filter('#ki-freigabe-zustimmung .ki-funktion-wartend'));
        self::assertSelectorTextContains('#ki-freigabe-zustimmung .ki-funktion-wartend', 'Vorausfüllen');
        self::assertSelectorTextContains('#ki-freigabe-zustimmung .datenweitergabe', 'nur der Text der Anzeige oder der abgerufenen Seite');
        self::assertStringNotContainsString('Lebenslauf', $crawler->filter('#ki-freigabe-zustimmung')->text());
        self::assertSame(['vorausfuellen'], $crawler->filter('#ki-freigabe-zustimmung input[name="funktionen[]"]')->each(static fn (Crawler $feld): ?string => $feld->attr('value')));

        $this->client->request('GET', '/einstellungen');
        self::assertSelectorTextContains('#ki-freigabe #ki-freigabe-zustimmung .ki-funktion-wartend', 'Vorausfüllen');
        self::assertSelectorTextContains('#ki-freigabe .ki-freigabe-aktiv', 'KI über den Betreiber');

        $crawler = $this->client->request('GET', '/');
        $this->client->submit($crawler->filter('#ki-freigabe-zustimmung')->selectButton('Ablehnen')->form());
        self::assertResponseRedirects('/', 303);
        self::assertSame([KiFunktion::Bewerten], $this->freigabe($this->anna)->funktionen(), 'nur diese Funktion fällt weg');
        self::assertTrue($this->freigabe($this->anna)->istZugestimmtFuer(KiFunktion::Bewerten));
        self::assertQueuedEmailCount(0);
    }

    public function testZustimmenGiltNurFuerDieFunktionenAusDemHinweis(): void
    {
        $this->kiFreigabeAnlegen($this->anna, $this->admin, zugestimmtAm: null, funktionen: [KiFunktion::Bewerten]);
        $this->client->loginUser($this->anna);
        $crawler = $this->client->request('GET', '/einstellungen');
        $formular = $crawler->filter('#ki-freigabe-zustimmung')->selectButton('Zustimmen')->form();
        // Inzwischen gibt der Admin auch Vorausfüllen frei
        $freigabe = $this->freigabe($this->anna);
        $freigabe->funktionenSetzen([KiFunktion::Bewerten, KiFunktion::Vorausfuellen], new \DateTimeImmutable(self::JETZT));
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $this->client->submit($formular);

        $this->client->followRedirect();
        self::assertSelectorTextContains('main > .hinweis.erfolg', 'für Bewerten');
        self::assertSame([KiFunktion::Vorausfuellen], $this->freigabe($this->anna)->wartendeFunktionen());
        self::assertSelectorTextContains('#ki-freigabe-zustimmung .ki-funktion-wartend', 'Vorausfüllen');
    }

    /**
     * Die Einstellungen zeigen je Funktion den Stand mit „Beenden“; mit der letzten endet die Freigabe ohne Mail.
     */
    public function testInDenEinstellungenBeendetDerJobsuchendeJedeFunktionEinzeln(): void
    {
        $this->kiFreigabeAnlegen($this->anna, $this->admin);
        $this->client->loginUser($this->anna);

        $crawler = $this->client->request('GET', '/einstellungen');
        self::assertSame(['aktiv', 'aktiv'], $crawler->filter('#ki-freigabe .ki-funktion')->each(static fn (Crawler $eintrag): ?string => $eintrag->attr('data-stand')));
        self::assertSelectorTextContains('#ki-freigabe .ki-funktion[data-funktion="bewerten"]', 'Bewerten: aktiv');
        self::assertCount(1, $crawler->filter('#ki-freigabe')->selectButton('Freigabe beenden'));

        $this->client->submit($crawler->filter('#ki-freigabe .ki-funktion[data-funktion="vorausfuellen"]')->selectButton('Beenden')->form());
        self::assertResponseRedirects('/einstellungen#ki-freigabe', 303);
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('main > .hinweis.erfolg', 'Vorausfüllen über den Betreiber ist beendet');
        self::assertSame([KiFunktion::Bewerten], $this->freigabe($this->anna)->funktionen());

        $this->client->submit($crawler->filter('#ki-freigabe .ki-funktion[data-funktion="bewerten"]')->selectButton('Beenden')->form());
        $this->client->followRedirect();
        self::assertSelectorTextContains('main > .hinweis.erfolg', 'deshalb ist die ganze KI-Freigabe beendet');
        self::assertNull(self::getContainer()->get(KiFreigabeRepository::class)->vonJobsuchendem($this->anna));
        self::assertQueuedEmailCount(0);
    }

    public function testIstBewertenNichtFreigegebenStehtBewertungAusNichtFreigegeben(): void
    {
        $this->kiFreigabeAnlegen($this->anna, $this->admin, funktionen: [KiFunktion::Vorausfuellen]);
        $this->trefferAnlegen($this->anna, 'Entwickler (m/w/d)', '2026-12-14 08:00:00');
        $this->client->loginUser($this->anna);

        $this->client->request('GET', '/');

        self::assertSelectorTextContains('article.treffer .treffer-bewertung-aus', 'Bewertung aus: nicht freigegeben');
        $this->client->request('GET', '/einstellungen');
        self::assertSelectorTextContains('#ki-freigabe .ki-funktion[data-funktion="vorausfuellen"]', 'Vorausfüllen: aktiv');
        self::assertSelectorNotExists('#ki-freigabe .ki-funktion[data-funktion="bewerten"]');
    }

    /**
     * Die Übersicht zum eigenen Konto zählt alle eigenen Calls wie bisher, egal über welchen Key sie liefen; Calls
     * anderer Jobsuchender zählen nicht.
     */
    public function testDieUebersichtZumEigenenKontoZaehltAlleEigenenCallsWieBisher(): void
    {
        $this->apiKeyHinterlegen($this->anna);
        $this->call($this->anna, '2026-12-14 08:00');
        $this->call($this->anna, '2026-12-03 08:00');
        // Danach weist Anthropic den eigenen Key ab, die Freigabe springt ein
        $this->apiKeyAlsUngueltigMarkieren($this->anna, new \DateTimeImmutable('2026-12-14 08:30'));
        $this->kiFreigabeAnlegen($this->anna, $this->admin, tageslimit: 40);
        $this->call($this->anna, '2026-12-14 09:00', $this->admin);
        $this->call($this->anna, '2026-12-14 09:30', $this->admin);
        $this->call($this->anna, '2026-12-01 09:00', $this->admin);
        $bert = $this->jobsuchendenAnlegen('bert@example.org');
        $this->call($bert, '2026-12-14 09:00', $this->admin);
        $this->call($bert, '2026-12-14 09:10');
        $this->client->loginUser($this->anna);

        $crawler = $this->client->request('GET', '/einstellungen');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#konto-llm .ki-freigabe-weg', 'heute 2 von 40 Calls über den Betreiber');
        self::assertSelectorTextContains('#konto-llm .limit', 'Heute 3 Calls insgesamt, davon 2 über den Betreiber');
        $zeilen = $crawler->filter('#konto-llm tbody tr');
        self::assertCount(1, $zeilen);
        self::assertSame(
            ['Bewerten', 'claude-haiku-5-5', '3', '3 / 3', '5', '5 / 5'],
            $zeilen->eq(0)->filter('td')->each(static fn (Crawler $zelle): string => trim($zelle->text())),
            'eigener Key und Key des Admins zusammen, ohne Bert',
        );

        // Mit gültigem eigenem Key steht die Zeile wie bisher da, gezählt werden weiter alle eigenen Calls
        $this->apiKeyHinterlegen($this->anna);
        $this->client->request('GET', '/einstellungen');
        self::assertSelectorNotExists('#konto-llm .ki-freigabe-weg');
        self::assertSelectorTextContains('#konto-llm .limit', 'Heute 3 von 300 Calls');
    }

    /**
     * Löscht der Jobsuchende seinen Key bei zugestimmter KI-Freigabe, springt der Key des Admins ein (ADR 0008, F1);
     * die Meldung sagt das, statt „neue kommen keine hinzu“.
     */
    public function testKeyLoeschenBeiAktiverFreigabeNenntDieFreigabe(): void
    {
        $this->apiKeyHinterlegen($this->anna);
        $this->kiFreigabeAnlegen($this->anna, $this->admin);
        $this->client->loginUser($this->anna);
        $this->client->request('GET', '/einstellungen');

        $this->client->submitForm('API-Key löschen');

        self::assertResponseRedirects('/einstellungen', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('main > .hinweis.erfolg', 'Der API-Key ist gelöscht.');
        self::assertSelectorTextContains('main > .hinweis.erfolg', 'Neue Treffer bewertet der Jobfinder weiter über die KI-Freigabe des Betreibers');
        self::assertSelectorTextNotContains('main > .hinweis.erfolg', 'neue kommen keine hinzu');
    }

    public function testKeyLoeschenBeiRuhenderFreigabeSagtWannEsWeitergeht(): void
    {
        $this->apiKeyHinterlegen($this->anna);
        $this->kiFreigabeAnlegen($this->anna, $this->admin);
        $this->apiKeyAlsUngueltigMarkieren($this->admin, new \DateTimeImmutable('2026-12-13 10:00'));
        $this->client->loginUser($this->anna);
        $this->client->request('GET', '/einstellungen');

        $this->client->submitForm('API-Key löschen');

        $this->client->followRedirect();
        self::assertSelectorTextContains('main > .hinweis.erfolg', 'Deine KI-Freigabe ruht gerade');
        self::assertSelectorTextNotContains('main > .hinweis.erfolg', 'neue kommen keine hinzu');
    }

    public function testKeyLoeschenOhneZugestimmteFreigabeBleibtBeiDerBisherigenMeldung(): void
    {
        $this->apiKeyHinterlegen($this->anna);
        $this->kiFreigabeAnlegen($this->anna, $this->admin, zugestimmtAm: null);
        $this->client->loginUser($this->anna);
        $this->client->request('GET', '/einstellungen');

        $this->client->submitForm('API-Key löschen');

        $this->client->followRedirect();
        self::assertSelectorTextContains('main > .hinweis.erfolg', 'Vorhandene Bewertungen bleiben, neue kommen keine hinzu.');
    }

    public function testAusschaltenDurchDenAdminZeigtDemJobsuchendenEinenHinweisBisErIhnAusblendet(): void
    {
        $this->kiFreigabeAnlegen($this->anna, $this->admin);
        $this->client->loginUser($this->admin);
        $this->schalten($this->anna, an: false, tageslimit: '300');

        $this->client->loginUser($this->anna);
        $crawler = $this->client->request('GET', '/');
        self::assertSelectorTextContains('#ki-freigabe-beendet', 'für dich beendet');
        $this->client->request('GET', '/einstellungen');
        self::assertSelectorTextContains('#ki-freigabe #ki-freigabe-beendet', 'für dich beendet');
        // Der Hinweis gilt für jede Funktion, auch für eine Freigabe nur zum Vorausfüllen (#287)
        self::assertSelectorTextContains('#ki-freigabe-beendet', 'die KI über sein Anthropic-Konto');
        self::assertSelectorTextContains('#ki-freigabe-beendet', 'Über den Betreiber läuft keine KI-Funktion mehr');
        self::assertSelectorTextNotContains('#ki-freigabe-beendet', 'KI-Bewertung');
        self::assertSelectorTextNotContains('#ki-freigabe-beendet', 'wird nicht mehr bewertet');

        $this->client->submit($crawler->selectButton('Hinweis ausblenden')->form());
        self::assertResponseRedirects('/', 303);
        $this->client->followRedirect();
        self::assertSelectorNotExists('#ki-freigabe-beendet');
    }

    public function testDieStatusseiteZeigtCallsUndTokensUeberAdminKeysAlsSumme(): void
    {
        $bert = $this->jobsuchendenAnlegen('bert@example.org');
        $this->call($this->anna, '2026-12-14 08:00', $this->admin, 100, 10);
        $this->call($bert, '2026-12-14 09:00', $this->admin, 200, 20);
        $this->call($bert, '2026-12-01 09:00', $this->admin, 1000, 100);
        $this->call($bert, '2026-12-14 09:30');
        $this->client->loginUser($this->admin);

        $this->client->request('GET', '/status');

        self::assertResponseIsSuccessful();
        self::assertSame(
            ['heute', '2', '300', '30'],
            $this->zellen('#llm-ueber-admins .ueber-admins-heute'),
        );
        self::assertSame(
            ['30 Tage', '3', '1.300', '130'],
            $this->zellen('#llm-ueber-admins .ueber-admins-dreissig-tage'),
        );
    }

    public function testOhneKeyUndOhneFreigabeZeigenEinstellungenUndTrefferlisteDenKnopfMitDemHinweisZurDatenweitergabe(): void
    {
        $this->client->loginUser($this->anna);

        // Der Hinweis nennt alle Funktionen mit Bezeichnung und Daten, nicht nur die erste (#287)
        $erwartet = [
            'bewerten' => ['Bewerten:', 'über das Anthropic-Konto des Betreibers an Anthropic: dein Lebenslauf, deine Prioritäten und die Stelle'],
            'vorausfuellen' => ['Vorausfüllen:', 'über das Anthropic-Konto des Betreibers an Anthropic: nur der Text der Anzeige oder der abgerufenen Seite'],
            // Seit #288 nennt der Hinweis auch Anschreiben
            'anschreiben' => ['Anschreiben:', 'über das Anthropic-Konto des Betreibers an Anthropic: dein Lebenslauf, deine Prioritäten, dein Musteranschreiben, die Stelle und die Ansprechpartner des Treffers mit allen Angaben; beim Überarbeiten statt der Ansprechpartner der aktuelle Text und deine Anweisung'],
        ];
        foreach (['/einstellungen' => '#ki-freigabe #ki-freigabe-anfrage', '/' => '#ki-freigabe-anfrage'] as $seite => $anfrage) {
            $crawler = $this->client->request('GET', $seite);
            $punkte = $crawler->filter($anfrage.' .ki-funktionen-anfrage li');
            self::assertSame(array_keys($erwartet), $punkte->each(static fn (Crawler $li): string => (string) $li->attr('data-funktion')), $seite);
            foreach ($punkte as $i => $li) {
                $funktion = array_keys($erwartet)[$i];
                [$bezeichnung, $daten] = $erwartet[$funktion];
                self::assertStringStartsWith($bezeichnung, trim((string) $li->textContent), $seite.': '.$funktion);
                self::assertStringContainsString($daten, preg_replace('/\s+/', ' ', (string) $li->textContent) ?? '', $seite.': '.$funktion);
            }
            self::assertSelectorExists($anfrage.' button:contains("KI-Freigabe anfragen")');
        }
    }

    public function testMitGueltigemEigenemKeyOderMitFreigabeGibtEsDenKnopfNicht(): void
    {
        $bernd = $this->jobsuchendenAnlegen('bernd@example.org');
        $this->apiKeyHinterlegen($bernd);
        $this->client->loginUser($bernd);
        $this->client->request('GET', '/einstellungen');
        self::assertSelectorNotExists('#ki-freigabe-anfrage');
        $this->client->request('GET', '/');
        self::assertSelectorNotExists('#ki-freigabe-anfrage');

        foreach ([null, '2026-12-01 10:00:00'] as $zugestimmtAm) {
            $em = self::getContainer()->get(EntityManagerInterface::class);
            foreach (self::getContainer()->get(KiFreigabeRepository::class)->findAll() as $alt) {
                $em->remove($alt);
            }
            $em->flush();
            $this->kiFreigabeAnlegen($this->anna, $this->admin, zugestimmtAm: $zugestimmtAm);
            $this->client->loginUser($this->anna);
            $this->client->request('GET', '/einstellungen');
            self::assertSelectorNotExists('#ki-freigabe-anfrage', 'mit Freigabe, zugestimmt: '.($zugestimmtAm ?? 'nein'));
            $this->client->request('GET', '/');
            self::assertSelectorNotExists('#ki-freigabe-anfrage');
        }
    }

    public function testDieDetailansichtZeigtImHinweisBewertungAusDenKnopfMitDemHinweisZurDatenweitergabe(): void
    {
        $this->trefferAnlegen($this->anna, 'Entwickler', '2026-12-13 10:00:00');
        $sichtung = self::getContainer()->get(EntityManagerInterface::class)->getRepository(Sichtung::class)->findOneBy([]);
        self::assertNotNull($sichtung);
        $this->client->loginUser($this->anna);

        $crawler = $this->client->request('GET', '/treffer/'.$sichtung->getId());
        self::assertSelectorTextContains('#bewertung-aus', 'Bewertung aus: kein API-Key hinterlegt');
        self::assertSelectorTextContains('#bewertung-aus .datenweitergabe', 'über das Anthropic-Konto des Betreibers an Anthropic');
        $knopf = $crawler->filter('#bewertung-aus form[action="/einstellungen/ki-freigabe/anfragen"] button');
        self::assertSame('KI-Freigabe anfragen', trim($knopf->text()));
        self::assertCount(1, $crawler->filter('#bewertung-aus form[action="/einstellungen/ki-freigabe/anfragen"] input[name="treffer"]'), 'das Feld treffer genau einmal');

        $this->client->submit($knopf->form());

        self::assertResponseRedirects('/treffer/'.$sichtung->getId().'#bewertung', 303);
        self::assertQueuedEmailCount(0);
        self::assertTrue($this->anfrage($this->anna)->istOffen());
        $this->client->followRedirect();
        self::assertSelectorTextContains('main > .hinweis.erfolg', 'Deine Anfrage ist beim Betreiber');
        self::assertSelectorTextContains('#bewertung-aus .anfrage-offen', 'Du hast die KI-Freigabe am 14.12.2026 angefragt');
        self::assertSelectorNotExists('#bewertung-aus button:contains("KI-Freigabe anfragen")', 'mit offener Anfrage kein Knopf');

        // Zurückziehen führt ebenfalls zurück zum Treffer
        $this->client->submit($this->client->getCrawler()->selectButton('Anfrage zurückziehen')->form());
        self::assertResponseRedirects('/treffer/'.$sichtung->getId().'#bewertung', 303);
    }

    public function testEinZielTrefferOhneGueltigeNummerFuehrtZuDenEinstellungen(): void
    {
        $this->client->loginUser($this->anna);

        $this->client->request('POST', '/einstellungen/ki-freigabe/anfragen', ['_token' => $this->token('ki-freigabe-anfragen'), 'ziel' => 'treffer', 'treffer' => '//boese.example']);

        self::assertResponseRedirects('/einstellungen#ki-freigabe', 303);
    }

    public function testAnfragenSpeichertDieAnfrageOhneMail(): void
    {
        $this->client->loginUser($this->anna);
        $crawler = $this->client->request('GET', '/einstellungen');

        $this->client->submit($crawler->selectButton('KI-Freigabe anfragen')->form());

        self::assertResponseRedirects('/einstellungen#ki-freigabe', 303);
        self::assertQueuedEmailCount(0);
        $this->client->followRedirect();
        self::assertSelectorTextContains('main > .hinweis.erfolg', 'Deine Anfrage ist beim Betreiber');
        self::assertSelectorTextContains('#ki-freigabe-anfrage .anfrage-offen', 'Du hast die KI-Freigabe am 14.12.2026 angefragt');
        self::assertSelectorNotExists('#ki-freigabe-anfrage button:contains("KI-Freigabe anfragen")');
        self::assertTrue($this->anfrage($this->anna)->istOffen());
    }

    public function testAnfragenAusDerTrefferlisteFuehrtZurueckZurTrefferliste(): void
    {
        $this->client->loginUser($this->anna);
        $crawler = $this->client->request('GET', '/');

        $this->client->submit($crawler->selectButton('KI-Freigabe anfragen')->form());

        self::assertResponseRedirects('/', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('#ki-freigabe-anfrage .anfrage-offen', 'angefragt');
    }

    public function testAnfragenBrauchtEinGueltigesCsrfTokenUndEinPostAmKnopfVorbeiWirdAbgelehnt(): void
    {
        $this->client->loginUser($this->anna);
        foreach (['anfragen', 'anfrage-zurueckziehen'] as $aktion) {
            $this->client->request('POST', '/einstellungen/ki-freigabe/'.$aktion, ['_token' => 'falsch']);
            self::assertResponseStatusCodeSame(403, $aktion);
        }
        self::assertSame(0, self::getContainer()->get(KiFreigabeAnfrageRepository::class)->count([]));

        // Mit gültigem eigenem Key gibt es den Knopf nicht; ein POST ändert nichts
        $this->apiKeyHinterlegen($this->anna);
        $this->client->request('POST', '/einstellungen/ki-freigabe/anfragen', ['_token' => $this->token('ki-freigabe-anfragen')]);
        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertSelectorTextContains('main > .hinweis.fehler', 'Du kannst die KI-Freigabe gerade nicht anfragen');
        self::assertSame(0, self::getContainer()->get(KiFreigabeAnfrageRepository::class)->count([]));
    }

    public function testDieKontenlisteZeigtOffeneAnfragenObenMitDatumUndDieZahlAmNavigationslink(): void
    {
        $this->jobsuchendenAnlegen('aaron@example.org');
        $zora = $this->jobsuchendenAnlegen('zora@example.org');
        $this->anfrageAnlegen($zora, '2026-12-10 08:00:00');
        $this->anfrageAnlegen($this->anna, '2026-12-12 08:00:00');
        // Ein wartendes Konto (#198) zählt die Zahl am Link einmal als wartend, seine offene Anfrage nicht mit.
        $this->anfrageAnlegen($this->jobsuchendenAnlegen('wartend@example.org', zugelassen: false), '2026-12-11 08:00:00');
        $this->client->loginUser($this->admin);

        $crawler = $this->client->request('GET', '/konten');

        self::assertResponseIsSuccessful();
        $reihenfolge = $crawler->filter('#konten tbody tr')->each(static fn (Crawler $zeile): string => (string) $zeile->attr('data-email'));
        self::assertSame(['zora@example.org', 'anna@example.org', 'aaron@example.org', 'admin@example.org'], $reihenfolge, 'offene Anfragen oben, die älteste zuerst');
        self::assertSame('angefragt am 10.12.2026', trim($this->zeile($crawler, 'zora@example.org')->filter('.anfrage-offen')->text()));
        self::assertCount(1, $this->zeile($crawler, 'anna@example.org')->filter('form.ki-freigabe-anfrage-ablehnen'));
        self::assertSame('–', trim($this->zeile($crawler, 'aaron@example.org')->filter('.ki-freigabe-anfrage')->text()));
        self::assertSelectorTextSame('.navigation .konten-link .offene-anfragen', '3', 'zwei Anfragen und ein wartendes Konto');

        // Ohne offene Anfragen keine Zahl, und Nicht-Admins sehen den Link ohnehin nicht
        $this->client->loginUser($this->anna);
        $this->client->request('GET', '/einstellungen');
        self::assertSelectorNotExists('.navigation .konten-link');
    }

    public function testGibtDerAdminEineAnfrageFreiIstSieSofortAktivMitMailOhneZustimmungsschritt(): void
    {
        $this->anfrageAnlegen($this->anna, '2026-12-12 08:00:00');
        $this->client->loginUser($this->admin);

        $this->schalten($this->anna, an: true, tageslimit: '30');

        self::assertResponseRedirects('/konten#konto-'.$this->anna->getId(), 303);
        self::assertQueuedEmailCount(1);
        $mail = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $mail);
        self::assertSame('anna@example.org', $mail->getTo()[0]->getAddress());
        self::assertStringContainsString('wirkt sofort', (string) $mail->getTextBody());
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('main > .hinweis.erfolg', 'sofort aktiv, weil der Jobsuchende sie angefragt hat');
        self::assertSame('aktiv', self::stand($this->zeile($crawler, 'anna@example.org')));
        self::assertSame('–', trim($this->zeile($crawler, 'anna@example.org')->filter('.ki-freigabe-anfrage')->text()));
        self::assertSelectorNotExists('.navigation .konten-link .offene-anfragen');
        self::assertTrue($this->freigabe($this->anna)->istZugestimmtFuer(KiFunktion::Bewerten));

        $this->client->loginUser($this->anna);
        $this->client->request('GET', '/einstellungen');
        self::assertSelectorTextContains('#ki-freigabe .ki-freigabe-aktiv', 'KI über den Betreiber (Tageslimit 30)');
        self::assertSelectorNotExists('#ki-freigabe-zustimmung');
    }

    /**
     * Auf eine Anfrage von vor #288 (Hinweis ohne Anschreiben) nur Anschreiben erteilt: Nichts ist sofort aktiv, die
     * Meldung nennt wie ohne Anfrage den Schritt zur Zustimmung.
     */
    public function testNurAnschreibenAufEineAnfrageVonVorDenAnschreibenMeldetDenSchrittZurZustimmung(): void
    {
        $this->anfrageAnlegen($this->anna, '2026-12-12 08:00:00');
        self::getContainer()->get(EntityManagerInterface::class)->getConnection()->executeStatement('UPDATE ki_freigabe_anfrage SET anschreiben_im_hinweis = false');
        $this->client->loginUser($this->admin);

        $this->schalten($this->anna, an: ['anschreiben'], tageslimit: '30');

        self::assertResponseRedirects('/konten#konto-'.$this->anna->getId(), 303);
        $mail = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $mail);
        self::assertStringNotContainsString('wirkt sofort', (string) $mail->getTextBody());
        $this->client->followRedirect();
        self::assertSelectorTextContains('main > .hinweis.erfolg', 'Sie wirkt, sobald der Jobsuchende zustimmt.');
        self::assertSelectorTextNotContains('main > .hinweis.erfolg', 'sofort aktiv');
        self::assertSame([KiFunktion::Anschreiben], $this->freigabe($this->anna)->wartendeFunktionen());
    }

    public function testAblehnenOhneMailDerJobsuchendeSiehtAbgelehntAmUndFragtFruehestens30TageSpaeterErneutAn(): void
    {
        $this->anfrageAnlegen($this->anna, '2026-12-12 08:00:00');
        $this->client->loginUser($this->admin);
        $crawler = $this->client->request('GET', '/konten');

        $this->client->submit($this->zeile($crawler, 'anna@example.org')->filter('form.ki-freigabe-anfrage-ablehnen')->form());

        self::assertResponseRedirects('/konten#konto-'.$this->anna->getId(), 303);
        self::assertQueuedEmailCount(0);
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('main > .hinweis.erfolg', 'Anfrage der KI-Freigabe von anna@example.org abgelehnt');
        self::assertSame('abgelehnt am 14.12.2026', trim($this->zeile($crawler, 'anna@example.org')->filter('.anfrage-abgelehnt')->text()));
        self::assertSelectorNotExists('.navigation .konten-link .offene-anfragen');

        $this->client->loginUser($this->anna);
        $this->client->request('GET', '/einstellungen');
        self::assertSelectorTextContains('#ki-freigabe-anfrage .anfrage-abgelehnt', 'am 14.12.2026 abgelehnt');
        self::assertSelectorTextContains('#ki-freigabe-anfrage .anfrage-abgelehnt', 'ab dem '.self::erneutAb());
        self::assertSelectorNotExists('#ki-freigabe-anfrage button:contains("KI-Freigabe anfragen")');
        $this->client->request('POST', '/einstellungen/ki-freigabe/anfragen', ['_token' => $this->token('ki-freigabe-anfragen')]);
        self::assertTrue($this->anfrage($this->anna)->istAbgelehnt(), 'vor Ablauf der 30 Tage ändert ein POST nichts');

        self::mockTime(new \DateTimeImmutable('2027-01-13 10:00:00', new \DateTimeZone('Europe/Berlin')));
        $crawler = $this->client->request('GET', '/einstellungen');
        self::assertSelectorTextContains('#ki-freigabe-anfrage .anfrage-abgelehnt', 'am 14.12.2026 abgelehnt');
        $this->client->submit($crawler->selectButton('KI-Freigabe anfragen')->form());
        self::assertTrue($this->anfrage($this->anna)->istOffen());
    }

    /**
     * Die Sperre gilt auf die Uhrzeit genau: Am Tag des Ablaufs, aber vor der Uhrzeit der Ablehnung, nennt die Anzeige
     * die Uhrzeit, der Knopf fehlt und ein POST ändert nichts.
     */
    public function testAmTagDesAblaufsVorDerUhrzeitDerAblehnungNenntDieAnzeigeDieUhrzeitUndSperrtNoch(): void
    {
        $this->anfrageAnlegen($this->anna, '2026-12-12 08:00:00');
        $this->client->loginUser($this->admin);
        $crawler = $this->client->request('GET', '/konten');
        $this->client->submit($this->zeile($crawler, 'anna@example.org')->filter('form.ki-freigabe-anfrage-ablehnen')->form());

        // Abgelehnt am 14.12.2026 um 10:00 (Europe/Berlin); eine Minute vor Ablauf ist derselbe Tag, 13.01.2027
        self::mockTime(new \DateTimeImmutable('2027-01-13 09:59:00', new \DateTimeZone('Europe/Berlin')));
        $this->client->loginUser($this->anna);
        $this->client->request('GET', '/einstellungen');
        self::assertSelectorTextContains('#ki-freigabe-anfrage .anfrage-abgelehnt', 'Erneut anfragen kannst du ab dem '.self::erneutAb().'.');
        self::assertSelectorNotExists('#ki-freigabe-anfrage button:contains("KI-Freigabe anfragen")');
        $this->client->request('POST', '/einstellungen/ki-freigabe/anfragen', ['_token' => $this->token('ki-freigabe-anfragen')]);
        self::assertTrue($this->anfrage($this->anna)->istAbgelehnt(), 'vor der Uhrzeit der Ablehnung ändert ein POST nichts');
    }

    public function testAblehnenBrauchtEinGueltigesCsrfTokenUndEinenAdmin(): void
    {
        $this->anfrageAnlegen($this->anna, '2026-12-12 08:00:00');
        $id = $this->anna->getId();

        $this->client->loginUser($this->admin);
        $this->client->request('POST', '/konten/'.$id.'/ki-freigabe-anfrage/ablehnen', ['_token' => 'falsch']);
        self::assertResponseStatusCodeSame(403);

        $bernd = $this->jobsuchendenAnlegen('bernd@example.org');
        $this->client->loginUser($bernd);
        $this->client->request('POST', '/konten/'.$id.'/ki-freigabe-anfrage/ablehnen', ['_token' => $this->token('ki-freigabe-anfrage-ablehnen-'.$id)]);
        self::assertResponseStatusCodeSame(403);

        self::assertTrue($this->anfrage($this->anna)->istOffen());
    }

    public function testDerJobsuchendeZiehtSeineAnfrageZurueck(): void
    {
        $this->anfrageAnlegen($this->anna, '2026-12-12 08:00:00');
        $this->client->loginUser($this->anna);
        $crawler = $this->client->request('GET', '/einstellungen');

        $this->client->submit($crawler->selectButton('Anfrage zurückziehen')->form());

        self::assertResponseRedirects('/einstellungen#ki-freigabe', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('main > .hinweis.erfolg', 'zurückgezogen');
        self::assertSelectorExists('#ki-freigabe-anfrage button:contains("KI-Freigabe anfragen")');
        self::assertSame(0, self::getContainer()->get(KiFreigabeAnfrageRepository::class)->count([]));
    }

    /**
     * „13.01.2027 um 10:00 Uhr“ bei einer Ablehnung zu {@see self::JETZT}, angezeigt in der Zeitzone von PHP wie im
     * Template (im Betrieb Europe/Berlin laut docker/php/php.ini, in der CI womöglich UTC).
     */
    private static function erneutAb(): string
    {
        $ab = new \DateTimeImmutable('2027-01-13 10:00:00', new \DateTimeZone('Europe/Berlin'))
            ->setTimezone(new \DateTimeZone(date_default_timezone_get()));

        return $ab->format('d.m.Y').' um '.$ab->format('H:i').' Uhr';
    }

    private function anfrageAnlegen(Jobsuchender $jobsuchender, string $am): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist(new KiFreigabeAnfrage($em->find(Jobsuchender::class, $jobsuchender->getId()) ?? $jobsuchender, new \DateTimeImmutable($am)));
        $em->flush();
    }

    private function anfrage(Jobsuchender $jobsuchender): KiFreigabeAnfrage
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        $anfrage = self::getContainer()->get(KiFreigabeAnfrageRepository::class)->vonJobsuchendem($jobsuchender);
        self::assertNotNull($anfrage);

        return $anfrage;
    }

    /**
     * @return list<string>
     */
    private function zellen(string $selektor): array
    {
        $crawler = $this->client->getCrawler();

        return $crawler->filter($selektor.' td')->each(static fn (Crawler $zelle): string => trim($zelle->text()));
    }

    /**
     * @param bool|list<string> $an true = alle Funktionen, false = keine, sonst die Werte der angehakten Funktionen
     */
    private function schalten(Jobsuchender $jobsuchender, bool|array $an, string $tageslimit): void
    {
        $id = $jobsuchender->getId();
        $funktionen = true === $an ? ['bewerten', 'vorausfuellen'] : (false === $an ? [] : $an);
        $daten = ['_token' => $this->token('ki-freigabe-'.$id), 'tageslimit' => $tageslimit];
        if ([] !== $funktionen) {
            $daten['funktionen'] = $funktionen;
        }
        $this->client->request('POST', '/konten/'.$id.'/ki-freigabe', $daten);
    }

    /**
     * Die Schalter je Funktion im Formular der Kontenliste.
     *
     * @return list<ChoiceFormField>
     */
    private function schalter(\Symfony\Component\DomCrawler\Form $formular): array
    {
        $felder = $formular->get('funktionen');
        self::assertIsArray($felder);
        $schalter = [];
        foreach ($felder as $feld) {
            self::assertInstanceOf(ChoiceFormField::class, $feld);
            $schalter[] = $feld;
        }

        return $schalter;
    }

    /**
     * Der Stand der KI-Freigabe in einer Zeile der Kontenliste für Bewerten und Vorausfüllen (Anschreiben prüfen die
     * Tests zu #288 eigens): ein Wort, wenn beide gleich stehen, sonst „Bewerten: …, Vorausfüllen: …“.
     */
    private static function stand(Crawler $zeile): string
    {
        $staende = $zeile->filter('.ki-funktion-stand:not([data-funktion="anschreiben"])')->each(static fn (Crawler $eintrag): string => trim($eintrag->text()));
        $woerter = array_unique(array_map(static fn (string $eintrag): string => trim(substr($eintrag, (int) strpos($eintrag, ':') + 1)), $staende));

        return 1 === \count($woerter) ? (string) reset($woerter) : implode(', ', $staende);
    }

    /**
     * Ein gültiges CSRF-Token der Sitzung des Test-Clients, auch für Formulare, die die Seite nicht ausgibt (eigenes
     * Konto, fremde Freigabe): erzeugt mit dem Token-Manager auf der Session der letzten Anfrage.
     */
    private function token(string $id): string
    {
        $this->client->request('GET', '/einstellungen');
        $session = $this->client->getRequest()->getSession();
        $anfrage = new Request();
        $anfrage->setSession($session);
        $stapel = self::getContainer()->get(RequestStack::class);
        $stapel->push($anfrage);
        try {
            $tokenManager = self::getContainer()->get('security.csrf.token_manager');
            self::assertInstanceOf(CsrfTokenManagerInterface::class, $tokenManager);
            $token = $tokenManager->getToken($id)->getValue();
        } finally {
            $stapel->pop();
        }
        $session->save();

        return $token;
    }

    private function trefferAnlegen(Jobsuchender $jobsuchender, string $titel, string $trefferSeit): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $am = new \DateTimeImmutable($trefferSeit);
        $stelle = new Stelle('Muster GmbH', $titel, $am);
        $sichtung = new Sichtung($em->find(Jobsuchender::class, $jobsuchender->getId()) ?? $jobsuchender, $stelle, $am);
        $sichtung->ergebnisUebernehmen(new Sichtungsergebnis([1], []), $am);
        $em->persist($stelle);
        $em->persist($sichtung);
        $em->flush();
    }

    private function zeile(Crawler $crawler, string $email): Crawler
    {
        return $crawler->filter(\sprintf('#konten tbody tr[data-email="%s"]', $email));
    }

    /**
     * Ein Klick auf „Zustimmen“ bei zwei wartenden Funktionen stimmt beiden zu, mit demselben Zeitpunkt (#287).
     */
    private function assertBeideFunktionenMitEinemKlickZugestimmt(KiFreigabe $freigabe): void
    {
        $bewerten = $freigabe->zugestimmtAmFuer(KiFunktion::Bewerten);
        $vorausfuellen = $freigabe->zugestimmtAmFuer(KiFunktion::Vorausfuellen);
        self::assertNotNull($bewerten, 'Bewerten zugestimmt');
        self::assertNotNull($vorausfuellen, 'Vorausfüllen zugestimmt');
        self::assertEquals($bewerten, $vorausfuellen, 'beide mit demselben Zeitpunkt');
        self::assertSame([], $freigabe->wartendeFunktionen());
    }

    private function freigabe(Jobsuchender $jobsuchender): KiFreigabe
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        $freigabe = self::getContainer()->get(KiFreigabeRepository::class)->vonJobsuchendem($jobsuchender);
        self::assertNotNull($freigabe);

        return $freigabe;
    }

    private function call(Jobsuchender $jobsuchender, string $berlinerZeit, ?Jobsuchender $ueberAdmin = null, int $input = 1, int $output = 1, LlmZweck $zweck = LlmZweck::Bewerten): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist(new LlmVerbrauch(
            $em->getReference(Jobsuchender::class, $jobsuchender->getId()) ?? $jobsuchender,
            $zweck,
            'claude-haiku-5-5',
            $input,
            $output,
            new \DateTimeImmutable($berlinerZeit, new \DateTimeZone('Europe/Berlin')),
            null === $ueberAdmin ? null : $em->getReference(Jobsuchender::class, $ueberAdmin->getId()),
        ));
        $em->flush();
    }
}
