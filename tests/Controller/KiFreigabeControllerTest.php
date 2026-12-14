<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Jobsuchender;
use App\Entity\KiFreigabe;
use App\Entity\LlmVerbrauch;
use App\Entity\LlmZweck;
use App\Entity\Sichtung;
use App\Entity\Stelle;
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
 * und Trefferliste, Anzeige in den Einstellungen und Summen auf der Statusseite.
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
        self::assertSame('aus', trim($anna->filter('.ki-freigabe-stand')->text()));
        self::assertCount(1, $anna->filter('form.ki-freigabe-schalter'));
        self::assertSame('300', $anna->filter('input[name="tageslimit"]')->attr('value'), 'vorbelegt mit LLM_TAGESLIMIT');
        self::assertNull($anna->filter('input[name="an"]')->attr('checked'));
        self::assertCount(0, $this->zeile($crawler, 'admin@example.org')->filter('form.ki-freigabe-schalter'), 'kein Schalter für das eigene Konto');
    }

    public function testEinschaltenSpeichertDieFreigabeUndSchicktDieMail(): void
    {
        $this->client->loginUser($this->admin);
        $crawler = $this->client->request('GET', '/konten');
        $formular = $this->zeile($crawler, 'anna@example.org')->filter('form.ki-freigabe-schalter')->form();
        $an = $formular['an'];
        self::assertInstanceOf(ChoiceFormField::class, $an);
        $an->tick();
        $formular['tageslimit'] = '40';

        $this->client->submit($formular);

        self::assertResponseRedirects('/konten#konto-'.$this->anna->getId(), 303);
        self::assertQueuedEmailCount(1);
        $mail = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $mail);
        self::assertSame('anna@example.org', $mail->getTo()[0]->getAddress());
        self::assertStringContainsString('/einstellungen#ki-freigabe', (string) $mail->getTextBody());

        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('main > .hinweis.erfolg', 'KI-Freigabe für anna@example.org erteilt (Tageslimit 40)');
        $anna = $this->zeile($crawler, 'anna@example.org');
        self::assertSame('wartet auf Zustimmung', trim($anna->filter('.ki-freigabe-stand')->text()));
        self::assertSame('admin@example.org', trim($anna->filter('.freigegeben-von')->text()));
        self::assertSame('40', trim($anna->filter('.freigabe-tageslimit')->text()));
        self::assertNotNull($anna->filter('input[name="an"]')->attr('checked'));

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
        self::assertSame('Jobfinder: KI-Bewertung über den Betreiber beendet', $mail->getSubject());
        $text = (string) $mail->getTextBody();
        self::assertStringContainsString('Über den Betreiber werden deine Treffer nicht mehr bewertet', $text, 'Bewertungen über den Betreiber enden');
        self::assertStringContainsString('Mit einem eigenen Anthropic-API-Key bewertet der Jobfinder weiter', $text, 'eigener Key möglich');
        self::assertStringContainsString('/einstellungen#ki-freigabe', $text);
        $crawler = $this->client->followRedirect();
        self::assertSame('aus', trim($this->zeile($crawler, 'anna@example.org')->filter('.ki-freigabe-stand')->text()));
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

        $this->client->request('POST', '/konten/'.$this->anna->getId().'/ki-freigabe', ['_token' => 'falsch', 'an' => '1', 'tageslimit' => '10']);

        self::assertResponseStatusCodeSame(403);
        self::assertNull(self::getContainer()->get(KiFreigabeRepository::class)->vonJobsuchendem($this->anna));
    }

    public function testNurAdminsSchalten(): void
    {
        $bert = $this->jobsuchendenAnlegen('bert@example.org');
        $this->client->loginUser($bert);

        $this->client->request('POST', '/konten/'.$this->anna->getId().'/ki-freigabe', ['_token' => 'egal', 'an' => '1', 'tageslimit' => '10']);

        self::assertResponseStatusCodeSame(403);
    }

    public function testFuerDasEigeneKontoGibtEsKeineFreigabe(): void
    {
        $this->client->loginUser($this->admin);

        $this->schalten($this->admin, an: true, tageslimit: '10');

        self::assertResponseStatusCodeSame(403);
        self::assertNull(self::getContainer()->get(KiFreigabeRepository::class)->vonJobsuchendem($this->admin));
    }

    public function testFremdeFreigabenSiehtDerAdminMitDemFreigebendenAdminAberAendertSieNicht(): void
    {
        $zweiter = $this->jobsuchendenAnlegen('zweiter-admin@example.org', istAdmin: true);
        $this->kiFreigabeAnlegen($this->anna, $this->admin, tageslimit: 40);
        $this->client->loginUser($zweiter);

        $crawler = $this->client->request('GET', '/konten');
        $anna = $this->zeile($crawler, 'anna@example.org');
        self::assertSame('aktiv', trim($anna->filter('.ki-freigabe-stand')->text()));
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

        $this->client->request('POST', '/konten/'.$this->anna->getId().'/ki-freigabe', ['_token' => $token, 'an' => '1', 'tageslimit' => '50']);

        self::assertResponseRedirects('/konten#konto-'.$this->anna->getId(), 303);
        self::assertQueuedEmailCount(0);
        // Neuer Kernel für die nächste Anfrage: Nach dem Fehler beim Speichern ist der EntityManager geschlossen
        $this->client->enableReboot();
        $this->client->followRedirect();
        self::assertSelectorTextContains('main > .hinweis.fehler', 'Gerade hat ein anderer Admin diesem Konto die KI freigegeben');
        $anna = $this->zeile($this->client->getCrawler(), 'anna@example.org');
        self::assertSame('zweiter-admin@example.org', trim($anna->filter('.freigegeben-von')->text()));
        self::assertSame('10', trim($anna->filter('.freigabe-tageslimit')->text()));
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
        self::assertSame('aktiv', trim($anna->filter('.ki-freigabe-stand')->text()));
        self::assertStringContainsString('vom Jobsuchenden auf 5 gesenkt', $anna->filter('.freigabe-tageslimit')->text());
        self::assertSame('1', trim($anna->filter('.calls-admin-heute')->text()));
        self::assertSame('2', trim($anna->filter('.calls-admin-30-tage')->text()));
        self::assertSame('2', trim($anna->filter('.calls-heute')->text()), 'alle Calls wie bisher');
        self::assertSame('ruht', trim($this->zeile($crawler, 'bert@example.org')->filter('.ki-freigabe-stand')->text()), 'der zweite Admin hat keinen Key');
        self::assertStringNotContainsString(self::TEST_API_KEY, (string) $this->client->getResponse()->getContent());
    }

    public function testDerJobsuchendeStimmtInDenEinstellungenNachDemHinweisZu(): void
    {
        $this->kiFreigabeAnlegen($this->anna, $this->admin, tageslimit: 40, zugestimmtAm: null);
        $this->client->loginUser($this->anna);

        $crawler = $this->client->request('GET', '/einstellungen');
        self::assertSelectorTextContains('#ki-freigabe .datenweitergabe', 'Lebenslauf, deine Prioritäten und die Stellen über das Anthropic-Konto des Betreibers an Anthropic');
        self::assertSelectorTextContains('#konto-llm .nicht-eingerichtet', 'Kein API-Key hinterlegt');

        $this->client->submit($crawler->selectButton('KI über den Betreiber nutzen')->form());

        self::assertResponseRedirects('/einstellungen#ki-freigabe', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('#ki-freigabe .ki-freigabe-aktiv', 'KI über den Betreiber (Tageslimit 40)');
        self::assertSelectorTextContains('#konto-llm .ki-freigabe-weg', 'KI über den Betreiber (Tageslimit 40)');
        self::assertSelectorNotExists('#konto-llm .nicht-eingerichtet');
        self::assertTrue($this->freigabe($this->anna)->istZugestimmt());
    }

    public function testDieTrefferlisteZeigtDenHinweisMitZustimmung(): void
    {
        $this->kiFreigabeAnlegen($this->anna, $this->admin, tageslimit: 40, zugestimmtAm: null);
        $this->client->loginUser($this->anna);

        $crawler = $this->client->request('GET', '/');
        self::assertSelectorTextContains('#ki-freigabe-zustimmung', 'über das Anthropic-Konto des Betreibers an Anthropic');
        $this->client->submit($crawler->selectButton('KI über den Betreiber nutzen')->form());

        self::assertResponseRedirects('/', 303);
        $this->client->followRedirect();
        self::assertSelectorNotExists('#ki-freigabe-zustimmung');
        self::assertTrue($this->freigabe($this->anna)->istZugestimmt());
    }

    public function testZustimmenBrauchtEinGueltigesCsrfToken(): void
    {
        $this->kiFreigabeAnlegen($this->anna, $this->admin, zugestimmtAm: null);
        $this->client->loginUser($this->anna);

        foreach (['zustimmen', 'beenden', 'tageslimit', 'hinweis-ausblenden'] as $aktion) {
            $this->client->request('POST', '/einstellungen/ki-freigabe/'.$aktion, ['_token' => 'falsch']);
            self::assertResponseStatusCodeSame(403, $aktion);
        }
        self::assertFalse($this->freigabe($this->anna)->istZugestimmt());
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

    /**
     * @return list<string>
     */
    private function zellen(string $selektor): array
    {
        $crawler = $this->client->getCrawler();

        return $crawler->filter($selektor.' td')->each(static fn (Crawler $zelle): string => trim($zelle->text()));
    }

    private function schalten(Jobsuchender $jobsuchender, bool $an, string $tageslimit): void
    {
        $id = $jobsuchender->getId();
        $daten = ['_token' => $this->token('ki-freigabe-'.$id), 'tageslimit' => $tageslimit];
        if ($an) {
            $daten['an'] = '1';
        }
        $this->client->request('POST', '/konten/'.$id.'/ki-freigabe', $daten);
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

    private function freigabe(Jobsuchender $jobsuchender): KiFreigabe
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        $freigabe = self::getContainer()->get(KiFreigabeRepository::class)->vonJobsuchendem($jobsuchender);
        self::assertNotNull($freigabe);

        return $freigabe;
    }

    private function call(Jobsuchender $jobsuchender, string $berlinerZeit, ?Jobsuchender $ueberAdmin = null, int $input = 1, int $output = 1): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist(new LlmVerbrauch(
            $em->getReference(Jobsuchender::class, $jobsuchender->getId()) ?? $jobsuchender,
            LlmZweck::Bewerten,
            'claude-haiku-5-5',
            $input,
            $output,
            new \DateTimeImmutable($berlinerZeit, new \DateTimeZone('Europe/Berlin')),
            null === $ueberAdmin ? null : $em->getReference(Jobsuchender::class, $ueberAdmin->getId()),
        ));
        $em->flush();
    }
}
