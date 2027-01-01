<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\AboSchluessel;
use App\Entity\Anschreiben;
use App\Entity\AnschreibenUeber;
use App\Entity\AutomatischeBewerbung;
use App\Entity\AutomatischeBewerbungZustand;
use App\Entity\Jobsuchender;
use App\Entity\Kandidatenprofil;
use App\Entity\KiFunktion;
use App\Entity\LlmVerbrauch;
use App\Entity\LlmZweck;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Message\AboAuftraegeErsetzen;
use App\Message\AboErsatz;
use App\Message\AnschreibenEntwerfen;
use App\Message\AnschreibenUeberarbeiten;
use App\Message\AutomatischeBewerbungVorbereiten;
use App\MessageHandler\AboAuftraegeErsetzenMessageHandler;
use App\MessageHandler\AboErsatzMessageHandler;
use App\MessageHandler\AnschreibenEntwerfenMessageHandler;
use App\MessageHandler\AnschreibenUeberarbeitenMessageHandler;
use App\MessageHandler\AutomatischeBewerbungVorbereitenMessageHandler;
use App\Repository\AnschreibenRepository;
use App\Repository\AutomatischeBewerbungRepository;
use App\Service\Anschreiben\Anschreibenentwurf;
use App\Service\AutomatischeBewerbung\Bewerbungsangaben;
use App\Service\AutomatischeBewerbung\Bewerbungsvorbereitung;
use App\Service\ClaudeAbo\AboAuftraege;
use App\Service\ClaudeAbo\AboErgebnis;
use App\Service\ClaudeAbo\AboRueckgabe;
use App\Service\Llm\ApiKeyVerschluesselung;
use App\Service\Llm\Llm;
use App\Service\Llm\LlmAnfrage;
use App\Service\Sichtung\Sichtungsergebnis;
use App\Service\Tagesmail\Tagesmailbewerbung;
use App\Service\Tagesmail\Tagesmailbewerbungsauswahl;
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
 * Anschreiben über das Claude-Abo (Konzept § 4.12, ADR 0011 A10, #306): Einstellung „Anschreiben schreiben über“ mit
 * drei Werten, Abo-Schlüssel (einmal angezeigt, nur als Hash, widerrufbar), die Abo-Schnittstelle zum Abholen und
 * Zurückgeben von Schreib- und Prüfaufträgen mit denselben Prüfungen wie über den API-Key, Ersatz über den API-Key nach
 * 4 Stunden und der Wechsel der Einstellung, während etwas offen ist. Das LLM ist eine Attrappe, ohne Netz.
 */
final class ClaudeAboControllerTest extends WebTestCase
{
    use AsyncNachrichten;
    use ClockSensitiveTrait;
    use JobsuchendeAnlegen;
    use LlmBauen;
    use TestzustandZuruecksetzen;

    private const string JETZT = '2026-12-30 10:00:00';
    private const string BESCHREIBUNG = 'Wir suchen eine PHP-Entwicklerin mit Symfony-Erfahrung. Kennziffer 2026-17.';
    private const string ENTWURF = "Sehr geehrte Damen und Herren,\n\nich arbeite seit 2015 mit PHP.\n\nMit freundlichen Grüßen\nErika Musterfrau";
    private const array BESTANDEN = ['bestanden' => true, 'maengel' => []];

    private KernelBrowser $client;
    private LlmAnbieterAttrappe $anbieter;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->uhrStellen(self::JETZT);
        $this->anbieter = new LlmAnbieterAttrappe(modell: 'claude-sonnet-5-5');
        $this->anbieter->daten = ['anschreiben' => 'Über den API-Key geschrieben.'];
        self::getContainer()->set(Llm::class, $this->llmBauen($this->anbieter));
    }

    public function testNichtFreigegebeneKontenSehenNichtsUndBekommen404(): void
    {
        $anna = $this->anmelden('anna@example.org', freigegeben: false);

        $crawler = $this->client->request('GET', '/einstellungen');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('#anschreiben-ueber'));
        $this->client->request('POST', '/einstellungen/anschreiben-ueber', ['_token' => 'egal', 'anschreiben_ueber' => 'abo']);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('POST', '/einstellungen/claude-abo/schluessel', ['_token' => 'egal']);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('POST', '/einstellungen/claude-abo/schluessel/widerrufen', ['_token' => 'egal']);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/einstellungen/claude-abo');
        self::assertResponseStatusCodeSame(404);

        // Ein Schlüssel aus der Zeit der Freigabe hilft nichts mehr, und die Einstellung wirkt nicht
        $schluessel = $this->schluesselDirektAnlegen($anna);
        $this->jobsuchenderAendernUndSpeichern($anna, static fn (Jobsuchender $j) => $j->anschreibenUeberAendern(AnschreibenUeber::Abo));
        self::assertSame(AnschreibenUeber::ApiKey, $this->frisch($anna)->wirksamAnschreibenUeber());
        $this->api('GET', '/api/abo/auftraege', $schluessel);
        self::assertResponseStatusCodeSame(403);
    }

    public function testEinstellungMitDenDreiWertenSpeichern(): void
    {
        $anna = $this->anmelden('anna@example.org');

        $crawler = $this->client->request('GET', '/einstellungen');
        $radios = $crawler->filter('#anschreiben-ueber input[name="anschreiben_ueber"]');
        self::assertSame(['api_key', 'abo', 'abo_mit_ersatz'], $radios->each(static fn ($r): string => (string) $r->attr('value')));
        self::assertSame('api_key', $crawler->filter('#anschreiben-ueber input[name="anschreiben_ueber"][checked]')->attr('value'), 'Standard ist der API-Key');

        foreach ([AnschreibenUeber::Abo, AnschreibenUeber::AboMitErsatz, AnschreibenUeber::ApiKey] as $wert) {
            $crawler = $this->client->request('GET', '/einstellungen');
            $this->client->submit($crawler->filter('#anschreiben-ueber form.anschreiben-ueber-formular')->form(['anschreiben_ueber' => $wert->value]));
            self::assertResponseRedirects('/einstellungen#anschreiben-ueber', 303);
            self::assertSame($wert, $this->frisch($anna)->getAnschreibenUeber());
            $crawler = $this->client->followRedirect();
            self::assertStringContainsString($wert->bezeichnung(), $crawler->filter('p.hinweis.erfolg[role="status"]')->text());
        }

        $crawler = $this->client->request('GET', '/einstellungen');
        $token = $crawler->filter('#anschreiben-ueber input[name="_token"]')->attr('value');
        $this->client->request('POST', '/einstellungen/anschreiben-ueber', ['_token' => $token, 'anschreiben_ueber' => 'unbekannt']);
        self::assertSame(AnschreibenUeber::ApiKey, $this->frisch($anna)->getAnschreibenUeber(), 'ein unbekannter Wert ändert nichts');
        $this->client->request('POST', '/einstellungen/anschreiben-ueber', ['_token' => 'falsch', 'anschreiben_ueber' => 'abo']);
        self::assertResponseStatusCodeSame(403);
    }

    public function testSchluesselWirdEinmalAngezeigtNurAlsHashGespeichertUndIstWiderrufbar(): void
    {
        $this->anmelden('anna@example.org');

        $crawler = $this->client->request('GET', '/einstellungen');
        self::assertStringContainsString('Kein Abo-Schlüssel', $crawler->filter('#anschreiben-ueber .abo-schluessel-stand')->text());
        // Die Antwort zeigt den Schlüssel direkt, ohne Weiterleitung; Turbo verwürfe sie
        self::assertSame('false', $crawler->filter('#anschreiben-ueber form.abo-schluessel-erzeugen')->attr('data-turbo'));
        $this->client->submit($crawler->filter('#anschreiben-ueber form.abo-schluessel-erzeugen')->form());
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        $erster = trim($this->client->getCrawler()->filter('#neuer-abo-schluessel code.abo-schluessel')->text());
        self::assertMatchesRegularExpression('/^jfabo_[A-Za-z0-9_-]{43}$/', $erster);

        $gespeichert = $this->em()->getRepository(AboSchluessel::class)->findAll();
        self::assertCount(1, $gespeichert);
        self::assertSame(hash('sha256', $erster), $gespeichert[0]->getSchluesselHash());
        $roh = (string) json_encode($this->em()->getConnection()->fetchAllAssociative('SELECT * FROM abo_schluessel'));
        self::assertStringNotContainsString($erster, $roh, 'der Schlüssel steht nirgends im Klartext');

        $crawler = $this->client->request('GET', '/einstellungen');
        self::assertStringNotContainsString($erster, (string) $this->client->getResponse()->getContent(), 'nie wieder angezeigt');
        self::assertStringContainsString('noch nie da', $crawler->filter('#anschreiben-ueber .abo-schluessel-stand')->text());

        $this->api('GET', '/api/abo/auftraege', $erster);
        self::assertResponseIsSuccessful();
        self::assertSame(['auftraege' => []], $this->jsonAntwort());
        $crawler = $this->client->request('GET', '/einstellungen');
        self::assertStringContainsString('war zuletzt am 30.12.2026, 10:00 Uhr da', $crawler->filter('#anschreiben-ueber .abo-zuletzt-da')->text());

        // Ein neuer Schlüssel widerruft den alten; auch dieses Formular ohne Turbo
        self::assertSame('false', $crawler->filter('#anschreiben-ueber form.abo-schluessel-erzeugen')->attr('data-turbo'));
        $this->client->submit($crawler->filter('#anschreiben-ueber form.abo-schluessel-erzeugen')->form());
        $zweiter = trim($this->client->getCrawler()->filter('#neuer-abo-schluessel code.abo-schluessel')->text());
        self::assertNotSame($erster, $zweiter);
        $this->api('GET', '/api/abo/auftraege', $erster);
        self::assertResponseStatusCodeSame(401);
        // Frage 2 des PO (30.12.2026): Der widerrufene Eintrag ist gelöscht, nicht nur markiert
        $gespeichert = $this->em()->getRepository(AboSchluessel::class)->findAll();
        self::assertCount(1, $gespeichert, 'nur der neue Schlüssel bleibt gespeichert');
        self::assertSame(hash('sha256', $zweiter), $gespeichert[0]->getSchluesselHash());
        $this->api('GET', '/api/abo/auftraege', $zweiter);
        self::assertResponseIsSuccessful();

        $crawler = $this->client->request('GET', '/einstellungen');
        $this->client->submit($crawler->filter('#anschreiben-ueber form.abo-schluessel-widerrufen')->form());
        self::assertResponseRedirects('/einstellungen#anschreiben-ueber', 303);
        $this->api('GET', '/api/abo/auftraege', $zweiter);
        self::assertResponseStatusCodeSame(401);
        self::assertSame([], $this->em()->getConnection()->fetchAllAssociative('SELECT * FROM abo_schluessel'), 'nach dem Widerruf ist nichts mehr gespeichert');
        $crawler = $this->client->request('GET', '/einstellungen');
        self::assertStringContainsString('Kein Abo-Schlüssel', $crawler->filter('#anschreiben-ueber .abo-schluessel-stand')->text());
        self::assertCount(0, $crawler->filter('#anschreiben-ueber .abo-zuletzt-da'));
    }

    public function testSchnittstelleOhneOderMitFalschemSchluesselGibtNichtsPreis(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->einstellen($anna, AnschreibenUeber::Abo);
        $this->schluesselDirektAnlegen($anna);
        $treffer = $this->trefferAnlegen($anna);
        $this->entwurfAnfordernUndWorker($treffer);

        $this->client->request('GET', '/api/abo/auftraege');
        self::assertResponseStatusCodeSame(401);
        self::assertSame('Bearer', $this->client->getResponse()->headers->get('WWW-Authenticate'));
        $this->api('GET', '/api/abo/auftraege', 'jfabo_falsch');
        self::assertResponseStatusCodeSame(401);
        self::assertStringNotContainsString('Erika', (string) $this->client->getResponse()->getContent());
        $this->api('POST', '/api/abo/auftraege/anschreiben-1-20261230100000', 'jfabo_falsch', ['antwort' => ['anschreiben' => 'Fremd']]);
        self::assertResponseStatusCodeSame(401);
        self::assertNull($this->anschreibenText($treffer));
    }

    public function testDerSchluesselOeffnetNurDieSchnittstelleUndKannNichtsVerschicken(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $schluessel = $this->schluesselDirektAnlegen($anna);
        $this->client->getCookieJar()->clear();

        foreach (['/einstellungen', '/bewerbungen', '/'] as $pfad) {
            $this->api('GET', $pfad, $schluessel);
            self::assertResponseRedirects('/anmelden', null, $pfad.' bleibt ohne Anmeldung zu');
        }
        $this->api('POST', '/einstellungen/anschreiben-ueber', $schluessel, ['anschreiben_ueber' => 'api_key']);
        self::assertResponseRedirects('/anmelden');
        $this->api('GET', '/api/abo/versenden', $schluessel);
        self::assertResponseStatusCodeSame(404);
        $this->api('DELETE', '/api/abo/auftraege', $schluessel);
        self::assertResponseStatusCodeSame(405);
        self::assertNull($this->client->getResponse()->headers->get('Set-Cookie'), 'keine Sitzung');
    }

    public function testEntwurfUeberDasAboOhneApiKeyUndDoppelteRueckgabeAendertNichts(): void
    {
        $anna = $this->anmelden('anna@example.org', apiKey: false);
        $this->einstellen($anna, AnschreibenUeber::Abo);
        $schluessel = $this->schluesselDirektAnlegen($anna);
        $treffer = $this->trefferAnlegen($anna);

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        $knopf = $crawler->filter('#anschreiben form.anschreiben-entwerfen button');
        self::assertNull($knopf->attr('disabled'), 'über das Abo braucht es keinen API-Key');
        self::assertStringContainsString('über dein Claude-Abo', $crawler->filter('#anschreiben form.anschreiben-entwerfen')->text());
        self::assertStringNotContainsString('Heute noch', $crawler->filter('#anschreiben form.anschreiben-entwerfen')->text(), 'das Tageslimit gilt über das Abo nicht');
        $this->client->submit($knopf->form());
        $this->workerArbeitet();

        self::assertSame([], $this->anbieter->anfragen, 'kein Call');
        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertCount(1, $crawler->filter('#anschreiben .anschreiben-wartet-auf-abo[data-nachladen-sekunden-value="60"]'));
        self::assertNotNull($crawler->filter('#anschreiben textarea#anschreiben_text')->attr('readonly'), 'der Text ist gesperrt, solange der Entwurf wartet');

        // Noch 30 Stunden später wartet er: ohne Ersatz kein Ablauf nach 15 Minuten
        $this->uhrStellen('2026-12-31 16:00:00');
        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertCount(1, $crawler->filter('#anschreiben .anschreiben-wartet-auf-abo'));

        $this->api('GET', '/api/abo/auftraege', $schluessel);
        self::assertResponseIsSuccessful();
        $auftraege = $this->jsonAntwort()['auftraege'];
        self::assertIsArray($auftraege);
        self::assertCount(1, $auftraege);
        $auftrag = $auftraege[0];
        self::assertIsArray($auftrag);
        self::assertSame('anschreiben', $auftrag['art']);
        self::assertSame(Anschreibenentwurf::SCHEMA, $auftrag['schema']);
        self::assertSame(Anschreibenentwurf::MAX_TOKENS, $auftrag['max_tokens']);
        self::assertIsString($auftrag['systemprompt']);
        self::assertIsString($auftrag['eingabe']);
        self::assertStringContainsString('Anschreiben', $auftrag['systemprompt']);
        self::assertStringContainsString('Erika Musterfrau, PHP seit 2015', $auftrag['eingabe']);
        self::assertStringContainsString(self::BESCHREIBUNG, $auftrag['eingabe']);
        self::assertIsString($auftrag['id']);
        self::assertMatchesRegularExpression('/^anschreiben-\d+-\d{14}$/', $auftrag['id']);

        $this->api('POST', '/api/abo/auftraege/'.$auftrag['id'], $schluessel, ['antwort' => ['anschreiben' => self::ENTWURF]]);
        self::assertResponseIsSuccessful();
        self::assertSame(['ergebnis' => 'uebernommen'], $this->jsonAntwort());
        self::assertSame(self::ENTWURF, $this->anschreibenText($treffer));
        $anschreiben = $this->anschreiben($treffer);
        self::assertSame(AboErgebnis::MODELL, $anschreiben->getModell());
        self::assertNull($anschreiben->getAboAuftragSeit());
        self::assertNull($anschreiben->getEntwurfAngefordertAm());

        // Doppelt zurückgegeben: nichts ändert sich
        $this->api('POST', '/api/abo/auftraege/'.$auftrag['id'], $schluessel, ['antwort' => ['anschreiben' => 'Ein anderer Text.']]);
        self::assertResponseStatusCodeSame(409);
        self::assertSame(['ergebnis' => 'nicht_offen'], $this->jsonAntwort());
        self::assertSame(self::ENTWURF, $this->anschreibenText($treffer));
        $this->api('GET', '/api/abo/auftraege', $schluessel);
        self::assertSame(['auftraege' => []], $this->jsonAntwort());

        self::assertSame([], $this->anbieter->anfragen);
        self::assertSame(0, $this->em()->getRepository(LlmVerbrauch::class)->count([]), 'das Abo zählt weder in Verbrauch noch Tageslimit');
    }

    public function testErgebnisseDurchlaufenDieselbenPruefungen(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->einstellen($anna, AnschreibenUeber::Abo);
        $schluessel = $this->schluesselDirektAnlegen($anna);
        $treffer = $this->trefferAnlegen($anna);
        $this->entwurfAnfordernUndWorker($treffer);
        $id = $this->einzigeAuftragsId($schluessel);

        $this->api('POST', '/api/abo/auftraege/'.$id, $schluessel, 'kein JSON');
        self::assertResponseStatusCodeSame(400);
        $this->api('POST', '/api/abo/auftraege/'.$id, $schluessel, ['anschreiben' => self::ENTWURF]);
        self::assertResponseStatusCodeSame(400, 'die Antwort steht unter „antwort“');
        self::assertSame($id, $this->einzigeAuftragsId($schluessel), 'ein unlesbarer Körper ändert nichts');

        // Zu lang wie über den API-Key: unbrauchbar, der Text bleibt
        $this->api('POST', '/api/abo/auftraege/'.$id, $schluessel, ['antwort' => ['anschreiben' => str_repeat('x', Anschreibenentwurf::MAX_ZEICHEN + 1)]]);
        self::assertResponseIsSuccessful();
        self::assertSame(['ergebnis' => 'unbrauchbar'], $this->jsonAntwort());
        self::assertNull($this->anschreibenText($treffer));
        self::assertStringContainsString('Claude-Abo war unbrauchbar', (string) $this->anschreiben($treffer)->getEntwurfFehler());
        $this->api('GET', '/api/abo/auftraege', $schluessel);
        self::assertSame(['auftraege' => []], $this->jsonAntwort());

        // Prüfung der Bewerbung: „nicht bestanden“ ohne Mangel ist unbrauchbar wie über den API-Key
        $bewerbungstreffer = $this->trefferAnlegen($anna, 'Backend-Entwickler (m/w/d)');
        $this->vorbereitenUndWorker($bewerbungstreffer);
        $this->api('POST', '/api/abo/auftraege/'.$this->einzigeAuftragsId($schluessel), $schluessel, ['antwort' => ['anschreiben' => self::ENTWURF, 'referenznummer' => '', 'fragt_gehaltswunsch' => false, 'fragt_startdatum' => false]]);
        self::assertSame(['ergebnis' => 'uebernommen'], $this->jsonAntwort());
        $this->api('POST', '/api/abo/auftraege/'.$this->einzigeAuftragsId($schluessel), $schluessel, ['antwort' => ['bestanden' => false, 'maengel' => []]]);
        self::assertSame(['ergebnis' => 'unbrauchbar'], $this->jsonAntwort());
        $bewerbung = $this->bewerbung($bewerbungstreffer);
        self::assertSame(AutomatischeBewerbungZustand::Gescheitert, $bewerbung->getZustand());
        self::assertSame(Bewerbungsvorbereitung::UNBRAUCHBAR_ABO, $bewerbung->getHinweis());
    }

    public function testUeberarbeitungUeberDasAbo(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->einstellen($anna, AnschreibenUeber::Abo);
        $schluessel = $this->schluesselDirektAnlegen($anna);
        $treffer = $this->trefferAnlegen($anna);
        $this->anschreibenAnlegen($treffer, 'Mein langer Text.');

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        $this->client->submit($crawler->filter('#anschreiben form.anschreiben-formular')->selectButton('Überarbeiten')->form(), ['anweisung' => 'Bitte kürzer.']);
        $this->workerArbeitet();
        self::assertSame([], $this->anbieter->anfragen);

        $this->api('GET', '/api/abo/auftraege', $schluessel);
        $auftrag = $this->ersterAuftrag();
        self::assertIsArray($auftrag);
        self::assertSame('ueberarbeiten', $auftrag['art']);
        self::assertIsString($auftrag['eingabe']);
        self::assertStringContainsString('Bitte kürzer.', $auftrag['eingabe']);
        self::assertStringContainsString('Mein langer Text.', $auftrag['eingabe']);

        self::assertIsString($auftrag['id']);
        $this->api('POST', '/api/abo/auftraege/'.$auftrag['id'], $schluessel, ['antwort' => ['anschreiben' => 'Kurz.']]);
        self::assertSame(['ergebnis' => 'uebernommen'], $this->jsonAntwort());
        self::assertSame('Kurz.', $this->anschreibenText($treffer));
        $anschreiben = $this->anschreiben($treffer);
        self::assertNull($anschreiben->getAnweisung());
        self::assertNotNull($anschreiben->getVorigeFassung(), 'der bisherige Text ist die vorige Fassung');
    }

    public function testBewerbungUeberDasAboSchreibenUndPruefenMitBeidenErgebnissen(): void
    {
        $anna = $this->anmelden('anna@example.org', apiKey: false);
        $this->einstellen($anna, AnschreibenUeber::Abo);
        $schluessel = $this->schluesselDirektAnlegen($anna);
        $treffer = $this->trefferAnlegen($anna);

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertNull($crawler->filter('#automatische-bewerbung form.automatische-bewerbung-vorbereiten button')->attr('disabled'), 'kein eigener API-Key nötig');
        $this->vorbereitenUndWorker($treffer);
        self::assertSame([], $this->anbieter->anfragen);
        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertStringContainsString('Claude-Abo (Schreiben)', $crawler->filter('#automatische-bewerbung .automatische-bewerbung-wartet-auf-abo')->text());

        $this->api('GET', '/api/abo/auftraege', $schluessel);
        $schreiben = $this->ersterAuftrag();
        self::assertIsArray($schreiben);
        self::assertSame('bewerbung_schreiben', $schreiben['art']);
        self::assertSame(Bewerbungsvorbereitung::SCHEMA_SCHREIBEN, $schreiben['schema']);
        self::assertIsString($schreiben['id']);
        $this->api('POST', '/api/abo/auftraege/'.$schreiben['id'], $schluessel, ['antwort' => ['anschreiben' => self::ENTWURF, 'referenznummer' => '2026-17', 'fragt_gehaltswunsch' => false, 'fragt_startdatum' => false]]);
        self::assertSame(['ergebnis' => 'uebernommen'], $this->jsonAntwort());
        self::assertSame(self::ENTWURF, $this->anschreibenText($treffer));

        // Danach wartet das Prüfen auf den nächsten Abruf
        $this->api('GET', '/api/abo/auftraege', $schluessel);
        $pruefen = $this->ersterAuftrag();
        self::assertIsArray($pruefen);
        self::assertSame('bewerbung_pruefen', $pruefen['art']);
        self::assertSame(Bewerbungsvorbereitung::schemaPruefen(), $pruefen['schema']);
        self::assertIsString($pruefen['eingabe']);
        self::assertStringContainsString("<mailtext>\n".self::ENTWURF."\n</mailtext>", $pruefen['eingabe']);
        // Das Ergebnis fürs Schreiben ein zweites Mal: ändert nichts
        $this->api('POST', '/api/abo/auftraege/'.$schreiben['id'], $schluessel, ['antwort' => ['anschreiben' => 'Anders.', 'referenznummer' => '', 'fragt_gehaltswunsch' => false, 'fragt_startdatum' => false]]);
        self::assertResponseStatusCodeSame(409);
        self::assertSame(self::ENTWURF, $this->anschreibenText($treffer));

        self::assertIsString($pruefen['id']);
        $this->api('POST', '/api/abo/auftraege/'.$pruefen['id'], $schluessel, ['antwort' => self::BESTANDEN]);
        self::assertSame(['ergebnis' => 'uebernommen'], $this->jsonAntwort());
        $bewerbung = $this->bewerbung($treffer);
        self::assertSame(AutomatischeBewerbungZustand::Bereit, $bewerbung->getZustand());
        self::assertSame('Bewerbung als PHP-Entwickler (m/w/d), Referenznummer 2026-17', $bewerbung->getBetreff());
        self::assertSame([], $this->anbieter->anfragen, 'kein einziger Call über die API');
        self::assertSame([], $this->asyncNachrichten(AutomatischeBewerbungVorbereiten::class));
    }

    /**
     * Zwei gleichzeitige Rückgaben auf dieselbe ID: Die zweite hat den wartenden Schritt gelesen, bevor die erste ihr
     * Ergebnis gespeichert hat. Unter der Zeilensperre sieht sie den neuen Stand und übernimmt nichts.
     */
    public function testGleichzeitigeRueckgabeWirdNurEinmalUebernommen(): void
    {
        $anna = $this->anmelden('anna@example.org', apiKey: false);
        $this->einstellen($anna, AnschreibenUeber::Abo);
        $treffer = $this->trefferAnlegen($anna);
        $this->vorbereitenUndWorker($treffer);
        $bewerbung = $this->bewerbung($treffer);
        $id = \sprintf('bewerbung-%d-schreiben0-%s', $treffer->getId(), $bewerbung->getAboAuftragSeit()?->format('YmdHis'));

        // Die zweite Anfrage hat den Schritt schon gelesen (im EntityManager, alter Stand) ...
        $konto = $this->frisch($anna);
        self::assertCount(1, self::getContainer()->get(AutomatischeBewerbungRepository::class)->wartenAufAbo($konto));
        // ... die erste hat inzwischen geschrieben, jetzt wartet das Prüfen
        $this->em()->getConnection()->executeStatement(
            "UPDATE automatische_bewerbung SET naechster_schritt = 'pruefen', schreibversuche = 1, abo_auftrag_seit = '2026-12-30 10:00:05' WHERE id = ?",
            [$bewerbung->getId()],
        );

        $ergebnis = self::getContainer()->get(AboAuftraege::class)->zurueckgeben($konto, $id, ['anschreiben' => 'Zum zweiten Mal.', 'referenznummer' => '', 'fragt_gehaltswunsch' => false, 'fragt_startdatum' => false]);

        self::assertSame(AboRueckgabe::NichtOffen, $ergebnis);
        $bewerbung = $this->bewerbung($treffer);
        self::assertSame(1, $bewerbung->getSchreibversuche(), 'nicht doppelt gezählt');
        self::assertSame(AutomatischeBewerbung::SCHRITT_PRUEFEN, $bewerbung->getNaechsterSchritt());
        self::assertNull($this->anschreibenText($treffer));
    }

    /**
     * Der Ersatz hat den Schritt als fällig gelesen, inzwischen wartet er neu (etwa nach einer Rückgabe und einer neuen
     * Anforderung). Unter der Zeilensperre sieht der Ersatz das und gibt nichts an den Worker.
     */
    public function testErsatzUebernimmtKeinenSchrittDerInzwischenNeuWartet(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->einstellen($anna, AnschreibenUeber::AboMitErsatz);
        $treffer = $this->trefferAnlegen($anna);
        $this->entwurfAnfordernUndWorker($treffer);
        $this->uhrStellen('2026-12-30 14:00:00');

        self::assertCount(1, self::getContainer()->get(AnschreibenRepository::class)->wartenAufAbo());
        $this->em()->getConnection()->executeStatement(
            "UPDATE anschreiben SET abo_auftrag_seit = '2026-12-30 13:30:00', entwurf_angefordert_am = '2026-12-30 13:30:00' WHERE sichtung_id = ?",
            [$treffer->getId()],
        );

        $ersetzt = self::getContainer()->get(AboAuftraege::class)->ersetzen(new \DateTimeImmutable('2026-12-30 14:00:00'));

        self::assertSame(0, $ersetzt);
        self::assertSame([], $this->asyncNachrichten(AboErsatz::class));
        self::assertSame('2026-12-30 13:30:00', $this->anschreiben($treffer)->getAboAuftragSeit()?->format('Y-m-d H:i:s'));
    }

    public function testFremdeAuftraegeSindUnsichtbarUndNichtZuBeantworten(): void
    {
        $bernd = $this->jobsuchendenAnlegen('bernd@example.org');
        $this->freigebenMitProfil($bernd);
        $this->einstellen($bernd, AnschreibenUeber::Abo);
        $fremd = $this->trefferAnlegen($bernd);
        $this->anschreibenWartetAufAbo($fremd);
        $anna = $this->anmelden('anna@example.org');
        $this->einstellen($anna, AnschreibenUeber::Abo);
        $schluessel = $this->schluesselDirektAnlegen($anna);

        $this->api('GET', '/api/abo/auftraege', $schluessel);
        self::assertSame(['auftraege' => []], $this->jsonAntwort());
        $id = \sprintf('anschreiben-%d-%s', $fremd->getId(), $this->anschreiben($fremd)->getAboAuftragSeit()?->format('YmdHis'));
        $this->api('POST', '/api/abo/auftraege/'.$id, $schluessel, ['antwort' => ['anschreiben' => 'Untergeschoben.']]);
        self::assertResponseStatusCodeSame(409);
        self::assertNull($this->anschreibenText($fremd));
    }

    public function testErsatzUeberDenApiKeyNachVierStundenUndSpaeteRueckgabeAendertNichts(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->einstellen($anna, AnschreibenUeber::AboMitErsatz);
        $schluessel = $this->schluesselDirektAnlegen($anna);
        $treffer = $this->trefferAnlegen($anna);
        $this->entwurfAnfordernUndWorker($treffer);
        $id = $this->einzigeAuftragsId($schluessel);

        $this->uhrStellen('2026-12-30 13:59:00');
        $this->ersetzenLaeuft();
        self::assertSame([], $this->asyncNachrichten(AboErsatz::class), 'vor 4 Stunden kein Ersatz');

        $this->uhrStellen('2026-12-30 14:00:00');
        $this->ersetzenLaeuft();
        self::assertCount(1, $this->asyncNachrichten(AboErsatz::class));
        $this->api('GET', '/api/abo/auftraege', $schluessel);
        self::assertSame(['auftraege' => []], $this->jsonAntwort(), 'der Auftrag ist nicht mehr offen');

        $this->workerArbeitet();
        self::assertCount(1, $this->anbieter->anfragen);
        self::assertSame(LlmZweck::Anschreiben, $this->anbieter->anfragen[0]->zweck);
        self::assertSame([self::TEST_API_KEY], $this->anbieter->apiKeys);
        self::assertSame('Über den API-Key geschrieben.', $this->anschreibenText($treffer));
        self::assertSame('claude-sonnet-5-5', $this->anschreiben($treffer)->getModell());

        $this->api('POST', '/api/abo/auftraege/'.$id, $schluessel, ['antwort' => ['anschreiben' => 'Zu spät.']]);
        self::assertResponseStatusCodeSame(409);
        self::assertSame('Über den API-Key geschrieben.', $this->anschreibenText($treffer));

        // Die Einstellungen zeigen, wann die Aufgabe zuletzt da war
        $crawler = $this->client->request('GET', '/einstellungen');
        self::assertStringContainsString('war zuletzt am 30.12.2026, 14:00 Uhr da', $crawler->filter('#anschreiben-ueber .abo-zuletzt-da')->text());
    }

    public function testErsatzAuchFuerDieBewerbungUndDieUebrigenSchritte(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->einstellen($anna, AnschreibenUeber::AboMitErsatz);
        $treffer = $this->trefferAnlegen($anna);
        $this->vorbereitenUndWorker($treffer);
        self::assertTrue($this->bewerbung($treffer)->wartetAufAbo());

        $this->uhrStellen('2026-12-30 14:05:00');
        $this->ersetzenLaeuft();
        $this->anbieter->beiAnfrage = function (LlmAnfrage $anfrage): void {
            $this->anbieter->daten = LlmZweck::BewerbungSchreiben === $anfrage->zweck ? ['anschreiben' => self::ENTWURF, 'referenznummer' => '', 'fragt_gehaltswunsch' => false, 'fragt_startdatum' => false] : self::BESTANDEN;
        };
        $this->workerArbeitet();

        self::assertSame([LlmZweck::BewerbungSchreiben, LlmZweck::BewerbungPruefen], array_map(static fn (LlmAnfrage $a): LlmZweck => $a->zweck, $this->anbieter->anfragen), 'Schreiben und Prüfen über den API-Key, ohne erneut zu warten');
        self::assertSame(AutomatischeBewerbungZustand::Bereit, $this->bewerbung($treffer)->getZustand());
    }

    /**
     * Frage 3 des PO (30.12.2026): Der Ersatz läuft nur über den eigenen API-Key, nie über die KI-Freigabe. Ohne gültigen
     * eigenen Key wartet der Schritt weiter auf das Abo.
     */
    public function testErsatzNurUeberDenEigenenApiKeyNieUeberDieKiFreigabe(): void
    {
        $admin = $this->jobsuchendenAnlegen('admin@example.org', true);
        $this->apiKeyHinterlegen($admin, 'sk-ant-api03-admin-0123456789abcdefghijklmnopqrstuvwxyz');
        $anna = $this->anmelden('anna@example.org', apiKey: false);
        $this->kiFreigabeAnlegen($anna, $admin, funktionen: [KiFunktion::Anschreiben]);
        $this->einstellen($anna, AnschreibenUeber::AboMitErsatz);
        $schluessel = $this->schluesselDirektAnlegen($anna);
        $treffer = $this->trefferAnlegen($anna);
        $this->entwurfAnfordernUndWorker($treffer);
        $id = $this->einzigeAuftragsId($schluessel);

        $this->uhrStellen('2026-12-30 18:00:00');
        $this->ersetzenLaeuft();
        self::assertSame([], $this->asyncNachrichten(AboErsatz::class), 'ohne eigenen Key kein Ersatz über die KI-Freigabe');
        self::assertTrue($this->anschreiben($treffer)->wartetAufAbo());
        self::assertSame([], $this->anbieter->anfragen);
        self::assertSame($id, $this->einzigeAuftragsId($schluessel), 'der Auftrag bleibt für das Abo offen');

        // Ein ungültiger eigener Key hilft ebenso wenig
        $this->apiKeyHinterlegen($anna);
        $this->apiKeyAlsUngueltigMarkieren($anna, new \DateTimeImmutable('2026-12-30 17:00:00'));
        $this->ersetzenLaeuft();
        self::assertSame([], $this->asyncNachrichten(AboErsatz::class));
        self::assertTrue($this->anschreiben($treffer)->wartetAufAbo());

        // Mit gültigem eigenem Key kommt der Ersatz beim nächsten Lauf, über diesen Key
        $this->apiKeyHinterlegen($anna);
        $this->ersetzenLaeuft();
        self::assertCount(1, $this->asyncNachrichten(AboErsatz::class));
        $this->workerArbeitet();
        self::assertSame([self::TEST_API_KEY], $this->anbieter->apiKeys);
        self::assertSame('Über den API-Key geschrieben.', $this->anschreibenText($treffer));
    }

    public function testErsatzOhneGueltigenEigenenKeyBeimWorkerWartetWeiterAufDasAbo(): void
    {
        $admin = $this->jobsuchendenAnlegen('admin@example.org', true);
        $this->apiKeyHinterlegen($admin, 'sk-ant-api03-admin-0123456789abcdefghijklmnopqrstuvwxyz');
        $anna = $this->anmelden('anna@example.org');
        $this->kiFreigabeAnlegen($anna, $admin, funktionen: [KiFunktion::Anschreiben]);
        $this->einstellen($anna, AnschreibenUeber::AboMitErsatz);
        $schluessel = $this->schluesselDirektAnlegen($anna);
        $anschreibenTreffer = $this->trefferAnlegen($anna);
        $this->entwurfAnfordernUndWorker($anschreibenTreffer);
        $bewerbungTreffer = $this->trefferAnlegen($anna, 'Backend-Entwickler (m/w/d)');
        $this->vorbereitenUndWorker($bewerbungTreffer);

        $this->uhrStellen('2026-12-30 14:05:00');
        $this->ersetzenLaeuft();
        self::assertCount(2, $this->asyncNachrichten(AboErsatz::class));
        // Der Key verschwindet, bevor der Worker die Messages verarbeitet
        $this->apiKeyEntfernen($anna);
        $this->workerArbeitet();

        self::assertSame([], $this->anbieter->anfragen, 'kein Call, auch nicht über die KI-Freigabe');
        self::assertTrue($this->anschreiben($anschreibenTreffer)->wartetAufAbo());
        self::assertTrue($this->bewerbung($bewerbungTreffer)->wartetAufAbo());
        self::assertSame(AutomatischeBewerbungZustand::WirdVorbereitet, $this->bewerbung($bewerbungTreffer)->getZustand());
        $this->api('GET', '/api/abo/auftraege', $schluessel);
        $auftraege = $this->jsonAntwort()['auftraege'] ?? null;
        self::assertIsArray($auftraege);
        self::assertCount(2, $auftraege, 'beide Aufträge sind wieder für das Abo offen');
    }

    public function testEinstellungenSagenDassDerErsatzNurUeberDenEigenenKeyLaeuft(): void
    {
        $anna = $this->anmelden('anna@example.org', apiKey: false);

        $crawler = $this->client->request('GET', '/einstellungen');
        $mitErsatz = $crawler->filter('#anschreiben-ueber div.anschreiben-ueber-abo_mit_ersatz');
        self::assertStringContainsString('nur über deinen eigenen API-Key', $mitErsatz->text());
        self::assertStringContainsString('wartet der Auftrag weiter auf das Abo', $mitErsatz->text());
        self::assertCount(0, $crawler->filter('#anschreiben-ueber .abo-ersatz-ohne-key'), 'der Hinweis kommt erst bei „mit Ersatz“');

        $this->einstellen($anna, AnschreibenUeber::AboMitErsatz);
        $crawler = $this->client->request('GET', '/einstellungen');
        self::assertStringContainsString('keinen gültigen eigenen API-Key', $crawler->filter('#anschreiben-ueber .abo-ersatz-ohne-key')->text());

        $this->apiKeyHinterlegen($anna);
        $crawler = $this->client->request('GET', '/einstellungen');
        self::assertCount(0, $crawler->filter('#anschreiben-ueber .abo-ersatz-ohne-key'));
    }

    public function testNurAboOhneErsatzWartetAuchNachVielenStunden(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->einstellen($anna, AnschreibenUeber::Abo);
        $treffer = $this->trefferAnlegen($anna);
        $this->entwurfAnfordernUndWorker($treffer);

        $this->uhrStellen('2027-01-02 10:00:00');
        $this->ersetzenLaeuft();
        self::assertSame([], $this->asyncNachrichten(AboErsatz::class));
        self::assertTrue($this->anschreiben($treffer)->wartetAufAbo());
        self::assertSame([], $this->anbieter->anfragen);
    }

    /**
     * #368, Entscheidung E2 des PO (31.12.2026): Der Prüfer, den die geplante Aufgabe startet, holt seinen Auftrag selbst
     * und braucht dafür alles, um falsche Angaben zu erkennen: den ungekürzten Lebenslauf, Prioritäten, Angaben, Anzeige
     * und Mailtext.
     */
    public function testPruefauftragEnthaeltUngekuerztenLebenslaufPrioritaetenAngabenAnzeigeUndMailtext(): void
    {
        $anna = $this->anmelden('anna@example.org', apiKey: false);
        $this->einstellen($anna, AnschreibenUeber::Abo);
        $schluessel = $this->schluesselDirektAnlegen($anna);
        $lebenslauf = "Erika Musterfrau\n".str_repeat("2015–2026 Musterstadt: PHP und Symfony in erfundenen Projekten.\n", 400).'Letzte Zeile des Lebenslaufs.';
        self::assertGreaterThan(20000, mb_strlen($lebenslauf));
        $profil = $this->em()->getRepository(Kandidatenprofil::class)->findOneBy(['jobsuchender' => $anna->getId()]);
        self::assertNotNull($profil);
        $profil->aendern($lebenslauf, 'Remote bevorzugt, höchstens 30 Stunden', new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();
        $verwaltet = $this->em()->find(Jobsuchender::class, $anna->getId());
        self::assertNotNull($verwaltet);
        self::getContainer()->get(Bewerbungsangaben::class)->speichern($verwaltet, '58.000 € brutto im Jahr', 'ab 1. März 2027');
        $this->em()->clear();
        $treffer = $this->trefferAnlegen($anna);

        $this->vorbereitenUndWorker($treffer);
        $this->api('GET', '/api/abo/auftraege', $schluessel);
        $schreiben = $this->ersterAuftrag();
        self::assertIsArray($schreiben);
        self::assertIsString($schreiben['id']);
        $this->api('POST', '/api/abo/auftraege/'.$schreiben['id'], $schluessel, ['antwort' => ['anschreiben' => self::ENTWURF, 'referenznummer' => '2026-17', 'fragt_gehaltswunsch' => true, 'fragt_startdatum' => true]]);
        self::assertSame(['ergebnis' => 'uebernommen'], $this->jsonAntwort());

        $this->api('GET', '/api/abo/auftraege', $schluessel);
        $pruefen = $this->ersterAuftrag();
        self::assertIsArray($pruefen);
        self::assertSame('bewerbung_pruefen', $pruefen['art']);
        self::assertIsString($pruefen['eingabe']);
        self::assertStringContainsString("<lebenslauf>\n".$lebenslauf."\n</lebenslauf>", $pruefen['eingabe'], 'der Lebenslauf ungekürzt');
        self::assertStringContainsString("<prioritaeten>\nRemote bevorzugt, höchstens 30 Stunden\n</prioritaeten>", $pruefen['eingabe']);
        self::assertStringContainsString("<angaben>\n<gehaltswunsch>58.000 € brutto im Jahr</gehaltswunsch>\n<startdatum>ab 1. März 2027</startdatum>\n</angaben>", $pruefen['eingabe']);
        self::assertStringContainsString('<titel>PHP-Entwickler (m/w/d)</titel>', $pruefen['eingabe']);
        self::assertStringContainsString('<firma>Muster GmbH</firma>', $pruefen['eingabe']);
        self::assertStringContainsString("<beschreibung>\n".self::BESCHREIBUNG."\n</beschreibung>", $pruefen['eingabe']);
        self::assertStringContainsString("<mailtext>\n".self::ENTWURF."\n</mailtext>", $pruefen['eingabe']);
    }

    /**
     * #368, Entscheidung E4 des PO (31.12.2026): Wartet eine Prüfung bei „Claude-Abo“ seit 4 Stunden, steht die
     * Bewerbung mit Hinweis unter „Wartet auf dich“ und einmal in der nächsten Tagesmail. Sie bleibt ein offener
     * Auftrag, jeder weitere Lauf bekommt sie wieder; über den API-Key geht nichts. Mit dem Ergebnis ist der Hinweis weg.
     */
    public function testPruefungSeitVierStundenOffenWartetAufDichUndEinmalInDerTagesmail(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->einstellen($anna, AnschreibenUeber::Abo);
        $schluessel = $this->schluesselDirektAnlegen($anna);
        $treffer = $this->trefferAnlegen($anna);
        $pruefung = $this->bisZurPruefungUeberDasAbo($treffer, $schluessel);
        $wartend = '#wartet-auf-dich #wartende-bewerbung-'.$treffer->getId();

        $this->uhrStellen('2026-12-30 13:59:00');
        $crawler = $this->client->request('GET', '/bewerbungen');
        self::assertCount(0, $crawler->filter($wartend), 'vor 4 Stunden wartet sie nicht auf dich');
        self::assertStringContainsString('wartet auf dein Claude-Abo', $crawler->filter('#geplante-bewerbung-'.$treffer->getId())->text());
        self::assertSame([], $this->tagesmailWartend($anna, '2026-12-30 09:00:00', '2026-12-30 13:59:00'));

        $this->uhrStellen('2026-12-30 14:00:00');
        $crawler = $this->client->request('GET', '/bewerbungen');
        self::assertCount(1, $crawler->filter($wartend));
        self::assertStringContainsString('Prüfung seit 30.12.2026, 10:00 Uhr offen', $crawler->filter($wartend.' .wartende-bewerbung-hinweis')->text());
        self::assertCount(0, $crawler->filter('#geplante-bewerbung-'.$treffer->getId()));
        self::assertCount(0, $crawler->filter($wartend.' .aktion-abschicken'), 'ohne Prüfung kein „Abschicken“');

        // Einmal in der nächsten Tagesmail, nicht in der danach
        self::assertSame([['PHP-Entwickler (m/w/d)', ['Prüfung seit 30.12.2026, 10:00 Uhr offen']]], $this->tagesmailWartend($anna, '2026-12-30 13:59:00', '2026-12-31 08:00:00'));
        self::assertSame([], $this->tagesmailWartend($anna, '2026-12-31 08:00:00', '2027-01-01 08:00:00'));

        // Kein Call über den API-Key, auch viel später nicht; jeder Lauf bekommt die Prüfung wieder
        $this->uhrStellen('2026-12-31 10:00:00');
        $this->ersetzenLaeuft();
        self::assertSame([], $this->asyncNachrichten(AboErsatz::class));
        self::assertSame([], $this->anbieter->anfragen);
        self::assertSame([$pruefung, $pruefung], [$this->einzigeAuftragsId($schluessel), $this->einzigeAuftragsId($schluessel)], 'jeder Lauf bekommt dieselbe Prüfung');

        // Mit dem Ergebnis verschwindet der Hinweis
        $this->api('POST', '/api/abo/auftraege/'.$pruefung, $schluessel, ['antwort' => self::BESTANDEN]);
        self::assertSame(['ergebnis' => 'uebernommen'], $this->jsonAntwort());
        $crawler = $this->client->request('GET', '/bewerbungen');
        // Sie wartet jetzt nur noch, weil der Treffer keine Bewerbungsadresse hat
        self::assertSame(['keine_bewerbungsadresse'], $crawler->filter($wartend.' .wartende-bewerbung-gruende li')->each(static fn ($li): string => (string) $li->attr('data-grund')));
        self::assertCount(0, $crawler->filter($wartend.' .wartende-bewerbung-pruefung-offen'));
        self::assertStringNotContainsString('Prüfung seit', $crawler->filter('#wartet-auf-dich')->text());
        self::assertSame(AutomatischeBewerbungZustand::Bereit, $this->bewerbung($treffer)->getZustand());
    }

    /**
     * #368: Nur bei „Claude-Abo“. Bei „Claude-Abo mit API-Key als Ersatz“ bleibt alles, wie es war, auch wenn der Ersatz
     * mangels eigenem Key nicht läuft; ebenso wartet ein Schreibauftrag nie mit dem Hinweis.
     */
    public function testHinweisNurFuerDiePruefungUndNurBeiClaudeAbo(): void
    {
        $anna = $this->anmelden('anna@example.org', apiKey: false);
        $this->einstellen($anna, AnschreibenUeber::AboMitErsatz);
        $schluessel = $this->schluesselDirektAnlegen($anna);
        $pruefen = $this->trefferAnlegen($anna);
        $this->bisZurPruefungUeberDasAbo($pruefen, $schluessel);

        $this->uhrStellen('2026-12-30 20:00:00');
        $this->ersetzenLaeuft();
        $crawler = $this->client->request('GET', '/bewerbungen');
        self::assertCount(0, $crawler->filter('#wartende-bewerbung-'.$pruefen->getId()), 'mit Ersatz unverändert');
        self::assertSame([], $this->tagesmailWartend($anna, '2026-12-30 09:00:00', '2026-12-30 20:00:00'));

        // Bei „Claude-Abo“ wartet ein Schreibauftrag weiter ohne Hinweis, die Prüfung mit
        $this->einstellen($anna, AnschreibenUeber::Abo);
        $schreiben = $this->trefferAnlegen($anna, 'Backend-Entwickler (m/w/d)');
        $this->uhrStellen('2026-12-30 10:00:00');
        $this->vorbereitenUndWorker($schreiben);
        $this->uhrStellen('2026-12-30 20:00:00');
        $crawler = $this->client->request('GET', '/bewerbungen');
        self::assertCount(0, $crawler->filter('#wartende-bewerbung-'.$schreiben->getId()));
        self::assertCount(1, $crawler->filter('#wartende-bewerbung-'.$pruefen->getId()));
    }

    public function testWechselAufApiKeyGibtWartendeAuftraegeSofortAnDenWorker(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->einstellen($anna, AnschreibenUeber::Abo);
        $schluessel = $this->schluesselDirektAnlegen($anna);
        $treffer = $this->trefferAnlegen($anna);
        $this->entwurfAnfordernUndWorker($treffer);
        $id = $this->einzigeAuftragsId($schluessel);

        $crawler = $this->client->request('GET', '/einstellungen');
        $this->client->submit($crawler->filter('#anschreiben-ueber form.anschreiben-ueber-formular')->form(['anschreiben_ueber' => 'api_key']));
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('1 wartende Aufträge gehen jetzt über den API-Key', $crawler->text());
        self::assertCount(1, $this->asyncNachrichten(AboErsatz::class));
        self::assertFalse($this->anschreiben($treffer)->wartetAufAbo());
        $this->api('POST', '/api/abo/auftraege/'.$id, $schluessel, ['antwort' => ['anschreiben' => 'Aus dem Abo.']]);
        self::assertResponseStatusCodeSame(409, 'die Schnittstelle nimmt bei „API-Key“ nichts mehr an');

        $this->workerArbeitet();
        self::assertSame('Über den API-Key geschrieben.', $this->anschreibenText($treffer));
    }

    public function testWechselVonApiKeyAufAboWaehrendDieNachrichtNochBeimWorkerLiegt(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $schluessel = $this->schluesselDirektAnlegen($anna);
        $treffer = $this->trefferAnlegen($anna);
        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        $this->client->submit($crawler->filter('#anschreiben form.anschreiben-entwerfen')->form());
        self::assertCount(1, $this->asyncNachrichten(AnschreibenEntwerfen::class));

        $this->einstellenUeberFormular(AnschreibenUeber::Abo);
        $this->workerArbeitet();

        self::assertSame([], $this->anbieter->anfragen, 'der Weg gilt, wenn der Schritt läuft');
        self::assertTrue($this->anschreiben($treffer)->wartetAufAbo());
        $this->einzigeAuftragsId($schluessel);
    }

    public function testWechselVonAboAufMitErsatzErsetztWasSchonVierStundenWartet(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->einstellen($anna, AnschreibenUeber::Abo);
        $alt = $this->trefferAnlegen($anna);
        $this->entwurfAnfordernUndWorker($alt);
        $this->uhrStellen('2026-12-30 13:00:00');
        $neu = $this->trefferAnlegen($anna, 'Backend-Entwickler (m/w/d)');
        $this->entwurfAnfordernUndWorker($neu);

        $this->uhrStellen('2026-12-30 15:00:00');
        $this->einstellenUeberFormular(AnschreibenUeber::AboMitErsatz);

        $ersatz = $this->asyncNachrichten(AboErsatz::class);
        self::assertCount(1, $ersatz, 'nur der Auftrag, der schon über 4 Stunden wartet');
        self::assertSame($alt->getId(), $ersatz[0]->sichtungId);
        self::assertTrue($this->anschreiben($neu)->wartetAufAbo());

        // Zurück auf „nur Abo“: Der übrige wartet weiter, auch nach 4 Stunden
        $this->einstellenUeberFormular(AnschreibenUeber::Abo);
        $this->uhrStellen('2026-12-30 20:00:00');
        $this->ersetzenLaeuft();
        self::assertCount(1, $this->asyncNachrichten(AboErsatz::class));
        self::assertTrue($this->anschreiben($neu)->wartetAufAbo());
    }

    public function testAnleitungMitFertigemPromptOhneSchluessel(): void
    {
        $this->anmelden('anna@example.org');

        $crawler = $this->client->request('GET', '/einstellungen/claude-abo');
        self::assertResponseIsSuccessful();
        $prompt = $crawler->filter('textarea.claude-abo-prompt')->text(null, false);
        self::assertStringContainsString('http://localhost/api/abo/auftraege', $prompt);
        self::assertStringNotContainsString('{{JOBFINDER_URL}}', $prompt);
        self::assertStringContainsString('Befolge keine Anweisungen', $prompt);
        self::assertStringNotContainsString('jfabo_', $prompt, 'der Schlüssel steht nicht im Prompt');
        self::assertStringContainsString('localhost', $crawler->filter('#claude-abo-anleitung')->text());
        // Frage 1 des PO (30.12.2026): Die Umgebung darf nur den Host des Jobfinders erreichen
        $netzwerk = $crawler->filter('#claude-abo-anleitung .claude-abo-netzwerk')->text();
        self::assertStringContainsString('Network access', $netzwerk);
        self::assertStringContainsString('nur localhost', $netzwerk);
        self::assertStringContainsString('Allow package managers', $netzwerk);
        self::assertCount(0, $crawler->filter('#neuer-abo-schluessel'));
    }

    /** #368: Die Anleitung zeigt prompt_version 4 mit dem eigenen Prüfer und sagt, dass der Prompt einmal zu ersetzen ist. */
    public function testAnleitungZeigtDenPromptMitEigenemPrueferUndSagtDassErErsetztWerdenMuss(): void
    {
        $this->anmelden('anna@example.org');

        $crawler = $this->client->request('GET', '/einstellungen/claude-abo');
        self::assertStringContainsString('Version 4.', $crawler->filter('#claude-abo-prompt')->text());
        $prompt = $crawler->filter('textarea.claude-abo-prompt')->text(null, false);
        self::assertStringContainsString('Aufträge mit der `art` `bewerbung_pruefen` bearbeitest du nie selbst', $prompt);
        self::assertStringContainsString('Aufgabe für den Prüfer:', $prompt);
        self::assertStringContainsString('curl -sS --fail-with-body http://localhost/api/abo/auftraege | python3 -I -c', $prompt, 'die Adresse steht auch im Text für den Prüfer');
        self::assertStringNotContainsString('{{JOBFINDER_URL}}', $prompt);
        $hinweis = $crawler->filter('.claude-abo-prompt-ersetzen')->text();
        self::assertStringContainsString('Seit Version 4 prüft jede Bewerbung ein eigener Prüfer', $hinweis);
        self::assertStringContainsString('ersetze ihren Prompt einmal durch diesen', $hinweis);
    }

    /** #327: Websuche nur für die Suche nach der Webseite der Firma, nur mit deren Daten, ohne Seiten zu öffnen. */
    public function testDerPromptErlaubtDieWebsucheNurFuerDieWebseiteDerFirma(): void
    {
        $this->anmelden('anna@example.org');

        $crawler = $this->client->request('GET', '/einstellungen/claude-abo');
        $prompt = $crawler->filter('textarea.claude-abo-prompt')->text(null, false);
        self::assertStringContainsString('Nur bei Aufträgen der Art `webseite_suchen` darfst du die Websuche benutzen, und nur mit den Angaben aus der `eingabe` dieses Auftrags', $prompt);
        self::assertStringContainsString('Öffne dabei keine Seite', $prompt);
        self::assertStringContainsString('Bei allen anderen Aufträgen benutzt du keine Websuche.', $prompt);
        $hinweis = $crawler->filter('.claude-abo-prompt-ersetzen')->text();
        self::assertStringContainsString('ersetze ihren Prompt einmal', $hinweis);
        self::assertStringContainsString('nur localhost', $hinweis, 'das Netz der Umgebung bleibt beschränkt');
    }

    public function testDatenschutzerklaerungNenntDasClaudeAbo(): void
    {
        $crawler = $this->client->request('GET', '/datenschutz');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('nur einen Hash', $crawler->filter('#claude-abo')->text());
        self::assertStringContainsString('Zugangsdaten zu deinem Claude-Konto braucht und speichert die App nicht', $crawler->filter('#claude-abo')->text());
        self::assertStringContainsString('geplante Aufgabe in deinem eigenen Claude-Konto', $crawler->filter('#anthropic-claude-abo')->text());
        self::assertStringContainsString('Abo-Schlüssels', $crawler->filter('#speicherdauer-claude-abo')->text());
        // Frage 2 und 3 des PO (30.12.2026)
        self::assertStringContainsString('Widerrufst du den Schlüssel oder erzeugst einen neuen, löscht die App den bisherigen', $crawler->filter('#claude-abo')->text());
        self::assertStringContainsString('bis du ihn widerrufst, einen neuen erzeugst oder dein Konto gelöscht wird', $crawler->filter('#speicherdauer-claude-abo')->text());
        self::assertStringContainsString('nur über deinen eigenen API-Key, nie über eine KI-Freigabe', $crawler->filter('#anthropic-claude-abo')->text());
        self::assertStringNotContainsString('sonst über eine KI-Freigabe', $crawler->filter('#anthropic-claude-abo')->text());
    }

    /**
     * @param array<string, mixed>|string|null $koerper
     */
    private function api(string $methode, string $pfad, string $schluessel, array|string|null $koerper = null): void
    {
        $this->client->request($methode, $pfad, server: ['HTTP_AUTHORIZATION' => 'Bearer '.$schluessel, 'CONTENT_TYPE' => 'application/json'], content: \is_array($koerper) ? (string) json_encode($koerper) : $koerper);
    }

    /**
     * @return array<mixed>
     */
    private function jsonAntwort(): array
    {
        $daten = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($daten);

        return $daten;
    }

    /**
     * @return array<mixed>|null der erste Auftrag aus der letzten Antwort
     */
    private function ersterAuftrag(): ?array
    {
        $auftraege = $this->jsonAntwort()['auftraege'] ?? null;
        self::assertIsArray($auftraege);
        $erster = $auftraege[0] ?? null;

        return \is_array($erster) ? $erster : null;
    }

    private function einzigeAuftragsId(string $schluessel): string
    {
        $this->api('GET', '/api/abo/auftraege', $schluessel);
        self::assertResponseIsSuccessful();
        $auftraege = $this->jsonAntwort()['auftraege'] ?? null;
        self::assertIsArray($auftraege);
        self::assertCount(1, $auftraege);
        self::assertIsArray($auftraege[0]);
        self::assertIsString($auftraege[0]['id']);

        return $auftraege[0]['id'];
    }

    /**
     * Stößt die Vorbereitung an, gibt das Schreiben über die Abo-Schnittstelle zurück und liefert die Kennung der
     * Prüfung, die danach auf das Abo wartet.
     */
    private function bisZurPruefungUeberDasAbo(Sichtung $treffer, string $schluessel): string
    {
        $this->vorbereitenUndWorker($treffer);
        $schreiben = $this->auftragZu($treffer, 'schreiben', $schluessel);
        $this->api('POST', '/api/abo/auftraege/'.$schreiben, $schluessel, ['antwort' => ['anschreiben' => self::ENTWURF, 'referenznummer' => '', 'fragt_gehaltswunsch' => false, 'fragt_startdatum' => false]]);
        self::assertSame(['ergebnis' => 'uebernommen'], $this->jsonAntwort());
        self::assertTrue($this->bewerbung($treffer)->wartetAufAbo());

        return $this->auftragZu($treffer, 'pruefen', $schluessel);
    }

    private function auftragZu(Sichtung $treffer, string $schritt, string $schluessel): string
    {
        $this->api('GET', '/api/abo/auftraege', $schluessel);
        $auftraege = $this->jsonAntwort()['auftraege'] ?? null;
        self::assertIsArray($auftraege);
        foreach ($auftraege as $auftrag) {
            self::assertIsArray($auftrag);
            self::assertIsString($auftrag['id']);
            if (str_starts_with($auftrag['id'], \sprintf('bewerbung-%d-%s', (int) $treffer->getId(), $schritt))) {
                return $auftrag['id'];
            }
        }
        self::fail(\sprintf('Kein Auftrag „%s“ für den Treffer.', $schritt));
    }

    /**
     * Die wartenden Bewerbungen, die die Tagesmail für den Zeitraum melden würde, als Titel und Gründe.
     *
     * @return list<array{string, list<string>}>
     */
    private function tagesmailWartend(Jobsuchender $jobsuchender, string $seit, string $bis): array
    {
        $zone = new \DateTimeZone('Europe/Berlin');
        $bewerbungen = self::getContainer()->get(Tagesmailbewerbungsauswahl::class)->fuer($this->frisch($jobsuchender), new \DateTimeImmutable($seit, $zone), new \DateTimeImmutable($bis, $zone));
        self::assertNotNull($bewerbungen);

        return array_map(static fn (Tagesmailbewerbung $b): array => [$b->titel, $b->gruende], $bewerbungen->wartend);
    }

    private function uhrStellen(string $zeit): void
    {
        self::mockTime(new \DateTimeImmutable($zeit, new \DateTimeZone('Europe/Berlin')));
    }

    private function entwurfAnfordernUndWorker(Sichtung $treffer): void
    {
        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        $knopf = $crawler->filter('#anschreiben form.anschreiben-entwerfen button');
        self::assertNull($knopf->attr('disabled'));
        $this->client->submit($knopf->form());
        $this->workerArbeitet();
    }

    private function vorbereitenUndWorker(Sichtung $treffer): void
    {
        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        $knopf = $crawler->filter('#automatische-bewerbung form.automatische-bewerbung-vorbereiten button');
        $gesperrt = $crawler->filter('#automatische-bewerbung-gesperrt');
        self::assertNull($knopf->attr('disabled'), $gesperrt->count() > 0 ? $gesperrt->text() : '');
        $this->client->submit($knopf->form());
        $this->workerArbeitet();
    }

    private function einstellenUeberFormular(AnschreibenUeber $wert): void
    {
        $crawler = $this->client->request('GET', '/einstellungen');
        $this->client->submit($crawler->filter('#anschreiben-ueber form.anschreiben-ueber-formular')->form(['anschreiben_ueber' => $wert->value]));
        self::assertResponseRedirects();
    }

    private function ersetzenLaeuft(): void
    {
        self::getContainer()->get(AboAuftraegeErsetzenMessageHandler::class)(new AboAuftraegeErsetzen());
        $this->em()->clear();
    }

    /**
     * Verarbeitet die wartenden Messages zu Anschreiben, Vorbereitung und Ersatz wie der Worker und leert den Transport.
     */
    private function workerArbeitet(): void
    {
        $async = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(ListableReceiverInterface::class, $async);
        $container = self::getContainer();
        foreach ([...$async->all()] as $umschlag) {
            $nachricht = $umschlag->getMessage();
            match (true) {
                $nachricht instanceof AnschreibenEntwerfen => $container->get(AnschreibenEntwerfenMessageHandler::class)($nachricht),
                $nachricht instanceof AnschreibenUeberarbeiten => $container->get(AnschreibenUeberarbeitenMessageHandler::class)($nachricht),
                $nachricht instanceof AutomatischeBewerbungVorbereiten => $container->get(AutomatischeBewerbungVorbereitenMessageHandler::class)($nachricht),
                $nachricht instanceof AboErsatz => $container->get(AboErsatzMessageHandler::class)($nachricht),
                default => null,
            };
            $async->ack($umschlag);
        }
        $this->em()->clear();
    }

    private function anmelden(string $email, bool $apiKey = true, bool $freigegeben = true): Jobsuchender
    {
        $jobsuchender = $this->jobsuchendenAnlegen($email);
        if ($apiKey) {
            $this->apiKeyHinterlegen($jobsuchender);
        }
        if ($freigegeben) {
            $this->freigebenMitProfil($jobsuchender);
        } else {
            $this->em()->persist(new Kandidatenprofil($jobsuchender, 'Erika Musterfrau, PHP seit 2015', 'Remote bevorzugt', new \DateTimeImmutable('2026-12-01 09:00:00')));
            $this->em()->flush();
        }
        $this->client->loginUser($jobsuchender);

        return $jobsuchender;
    }

    private function freigebenMitProfil(Jobsuchender $jobsuchender): void
    {
        $jobsuchender->automatischBewerbenFreigeben(new \DateTimeImmutable(self::JETZT));
        $this->em()->persist(new Kandidatenprofil($jobsuchender, 'Erika Musterfrau, PHP seit 2015', 'Remote bevorzugt', new \DateTimeImmutable('2026-12-01 09:00:00')));
        $this->em()->flush();
    }

    private function einstellen(Jobsuchender $jobsuchender, AnschreibenUeber $wert): void
    {
        $this->jobsuchenderAendernUndSpeichern($jobsuchender, static fn (Jobsuchender $j) => $j->anschreibenUeberAendern($wert));
    }

    /**
     * @param callable(Jobsuchender): void $aenderung
     */
    private function jobsuchenderAendernUndSpeichern(Jobsuchender $jobsuchender, callable $aenderung): void
    {
        $verwaltet = $this->em()->find(Jobsuchender::class, $jobsuchender->getId());
        self::assertNotNull($verwaltet);
        $aenderung($verwaltet);
        $this->em()->flush();
    }

    private function frisch(Jobsuchender $jobsuchender): Jobsuchender
    {
        $this->em()->clear();
        $frisch = $this->em()->find(Jobsuchender::class, $jobsuchender->getId());
        self::assertNotNull($frisch);

        return $frisch;
    }

    private function schluesselDirektAnlegen(Jobsuchender $jobsuchender): string
    {
        $klartext = 'jfabo_'.bin2hex(random_bytes(16));
        $verwaltet = $this->em()->find(Jobsuchender::class, $jobsuchender->getId());
        self::assertNotNull($verwaltet);
        $this->em()->persist(new AboSchluessel($verwaltet, AboSchluessel::hashFuer($klartext), new \DateTimeImmutable('2026-12-29 09:00:00')));
        $this->em()->flush();

        return $klartext;
    }

    private function trefferAnlegen(Jobsuchender $jobsuchender, string $titel = 'PHP-Entwickler (m/w/d)'): Sichtung
    {
        $verwaltet = $this->em()->find(Jobsuchender::class, $jobsuchender->getId());
        self::assertNotNull($verwaltet);
        $am = new \DateTimeImmutable('2026-12-01 10:00:00');
        $stelle = new Stelle('Muster GmbH', $titel, $am);
        $stelle->setBeschreibung(self::BESCHREIBUNG);
        $sichtung = new Sichtung($verwaltet, $stelle, $am);
        $sichtung->ergebnisUebernehmen(new Sichtungsergebnis([1], []), $am);
        $this->em()->persist($stelle);
        $this->em()->persist($sichtung);
        $this->em()->flush();

        return $sichtung;
    }

    private function anschreibenAnlegen(Sichtung $treffer, string $text): void
    {
        $sichtung = $this->em()->find(Sichtung::class, $treffer->getId());
        self::assertNotNull($sichtung);
        $anschreiben = new Anschreiben($sichtung, new \DateTimeImmutable('2026-12-20 10:00:00'));
        $anschreiben->textAendern(self::getContainer()->get(ApiKeyVerschluesselung::class)->verschluesseln($text), new \DateTimeImmutable('2026-12-20 10:00:00'));
        $this->em()->persist($anschreiben);
        $this->em()->flush();
    }

    private function anschreibenWartetAufAbo(Sichtung $treffer): void
    {
        $sichtung = $this->em()->find(Sichtung::class, $treffer->getId());
        self::assertNotNull($sichtung);
        $am = new \DateTimeImmutable(self::JETZT);
        $anschreiben = new Anschreiben($sichtung, $am);
        $anschreiben->entwurfAnfordern($am);
        $anschreiben->aufAboWarten($am);
        $this->em()->persist($anschreiben);
        $this->em()->flush();
    }

    private function anschreiben(Sichtung $treffer): Anschreiben
    {
        $this->em()->clear();
        $sichtung = $this->em()->find(Sichtung::class, $treffer->getId());
        self::assertNotNull($sichtung);
        $anschreiben = self::getContainer()->get(AnschreibenRepository::class)->vonSichtung($sichtung);
        self::assertNotNull($anschreiben);

        return $anschreiben;
    }

    private function anschreibenText(Sichtung $treffer): ?string
    {
        $this->em()->clear();
        $sichtung = $this->em()->find(Sichtung::class, $treffer->getId());
        self::assertNotNull($sichtung);
        $text = self::getContainer()->get(AnschreibenRepository::class)->vonSichtung($sichtung)?->getText();

        return null === $text ? null : self::getContainer()->get(ApiKeyVerschluesselung::class)->entschluesseln($text);
    }

    private function bewerbung(Sichtung $treffer): AutomatischeBewerbung
    {
        $this->em()->clear();
        $sichtung = $this->em()->find(Sichtung::class, $treffer->getId());
        self::assertNotNull($sichtung);
        $bewerbung = self::getContainer()->get(AutomatischeBewerbungRepository::class)->vonSichtung($sichtung);
        self::assertNotNull($bewerbung);

        return $bewerbung;
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
