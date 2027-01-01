<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\AboSchluessel;
use App\Entity\AnschreibenUeber;
use App\Entity\Anzeige;
use App\Entity\Bewerbungsstand;
use App\Entity\Jobsuchender;
use App\Entity\LlmVerbrauch;
use App\Entity\LlmZweck;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Entity\Versandmodus;
use App\Message\AboAufgabeStarten;
use App\Message\AboAuftraegeErsetzen;
use App\Message\AdressauswahlErsatz;
use App\MessageHandler\AboAufgabeStartenMessageHandler;
use App\MessageHandler\AboAuftraegeErsetzenMessageHandler;
use App\MessageHandler\AdressauswahlErsatzMessageHandler;
use App\Service\Ansprechpartner\AnsprechpartnerAusAnzeige;
use App\Service\Bewerbungsadresse\Abrufausgang;
use App\Service\Bewerbungsadresse\Adressauswahl;
use App\Service\Bewerbungsadresse\Adressergebnis;
use App\Service\Bewerbungsadresse\Auswahlstand;
use App\Service\Bewerbungsadresse\Bewerbungsadressenablage;
use App\Service\Bewerbungsadresse\Bewerbungsadresssuche;
use App\Service\Bewerbungsadresse\Hostdrossel;
use App\Service\Bewerbungsadresse\LlmAdresswahl;
use App\Service\Bewerbungsadresse\OffeneAdressauswahlen;
use App\Service\Bewerbungsadresse\Originalanzeige;
use App\Service\Bewerbungsadresse\Originalanzeigenablage;
use App\Service\Bewerbungsadresse\Originalanzeigenabruf;
use App\Service\Bewerbungsadresse\RobotsPruefung;
use App\Service\Bewerbungsadresse\Textlesungen;
use App\Service\Bewerbungsadresse\Textlesungsablage;
use App\Service\ClaudeAbo\AboAufgabeAnstossen;
use App\Service\ClaudeAbo\AboAufgabenstart;
use App\Service\ClaudeAbo\AboAufgabeStarter;
use App\Service\Llm\Llm;
use App\Service\Llm\LlmFehler;
use App\Service\Llm\LlmFehlergrund;
use App\Service\Llm\Prompts;
use App\Service\Sichtung\Sichtungsergebnis;
use App\Service\StelleHinzufuegen\AbgerufeneSeite;
use App\Service\StelleHinzufuegen\SeitenabrufFehlgeschlagen;
use App\Tests\AboAufgabeStarterAttrappe;
use App\Tests\AsyncNachrichten;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\LlmAnbieterAttrappe;
use App\Tests\LlmBauen;
use App\Tests\SeitenabrufAttrappe;
use App\Tests\TestzustandZuruecksetzen;
use App\Tests\TextwahlAttrappe;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;

/**
 * Auswahl der Bewerbungsadresse in der Originalanzeige über den Weg des Anschreibens (Korrektur zu #300, Konzept
 * § 4.12): über das Claude-Abo als Abo-Auftrag mit denselben Prüfungen, ohne Verbrauch und Tageslimit; Ersatz über den
 * eigenen API-Key nach 4 Stunden oder sofort beim Wechsel auf „API-Key“; über den API-Key ein neuer Versuch, sobald das
 * Tageslimit es erlaubt; eine verwaiste oder liegengebliebene Auswahl übernimmt ein anderes freigegebenes Konto. LLM und Seitenabruf sind
 * Attrappen, ohne Netz.
 */
final class BewerbungsadresseAboTest extends WebTestCase
{
    use AsyncNachrichten;
    use ClockSensitiveTrait;
    use JobsuchendeAnlegen;
    use LlmBauen;
    use TestzustandZuruecksetzen;

    private const string JETZT = '2026-12-30 10:00:00';
    private const string LINK = 'https://karriere.firma.example/jobs/4711';
    private const string SEITE = '<html><body><h1>PHP-Entwickler</h1><p>Bewerbungen an jobs@firma.example.</p><p>Oder bewirb dich unter karriere@firma.example.</p></body></html>';

    private KernelBrowser $client;
    private LlmAnbieterAttrappe $anbieter;
    private SeitenabrufAttrappe $seiten;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->uhrStellen(self::JETZT);
        $this->anbieter = new LlmAnbieterAttrappe(daten: ['bewerbungsadresse' => 'jobs@firma.example', 'begruendung' => 'Über den API-Key gewählt.']);
        self::getContainer()->set(Llm::class, $this->llmBauen($this->anbieter));
        $this->seiten = new SeitenabrufAttrappe();
        $this->seiten->proUrl['https://karriere.firma.example/robots.txt'] = SeitenabrufFehlgeschlagen::httpStatus(404);
        $this->seiten->proUrl[self::LINK] = new AbgerufeneSeite(self::SEITE, 'text/html', 'utf-8');
    }

    public function testAuswahlUeberDasAboAlsAuftragOhneVerbrauch(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::Abo, apiKey: false);
        $schluessel = $this->schluesselAnlegen($anna);
        [$treffer, $anzeige] = $this->trefferMitLink($anna);

        $this->abrufen($treffer);

        self::assertSame([], $this->anbieter->anfragen, 'über das Abo kein Call');
        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertStringContainsString('noch aus', $crawler->filter('#bewerbungsadresse #adressauswahl')->text());
        self::assertStringContainsString('Keine erkannt', $crawler->filter('#bewerbungsadresse-wirksam')->text());

        $this->api('GET', '/api/abo/auftraege', $schluessel);
        self::assertResponseIsSuccessful();
        $auftraege = $this->jsonAntwort()['auftraege'];
        self::assertIsArray($auftraege);
        self::assertCount(1, $auftraege);
        $auftrag = $auftraege[0];
        self::assertIsArray($auftrag);
        self::assertSame('bewerbungsadresse', $auftrag['art']);
        self::assertSame('Bewerbungsadresse auswählen', $auftrag['bezeichnung']);
        self::assertSame(LlmAdresswahl::schema(), $auftrag['schema']);
        self::assertSame(self::getContainer()->get(Prompts::class)->laden(LlmAdresswahl::PROMPT)->text, $auftrag['systemprompt']);
        self::assertIsString($auftrag['eingabe']);
        self::assertStringContainsString('jobs@firma.example', $auftrag['eingabe']);
        self::assertStringContainsString('karriere@firma.example', $auftrag['eingabe']);
        self::assertIsString($auftrag['id']);
        // Seit dem Ende des Abrufs (die Drossel wartet eine Sekunde nach der robots.txt)
        self::assertSame(\sprintf('adresse-%d-20261230100001', $anzeige->getId()), $auftrag['id']);

        $this->api('POST', '/api/abo/auftraege/'.$auftrag['id'], $schluessel, ['antwort' => ['bewerbungsadresse' => 'karriere@firma.example', 'begruendung' => 'Die Seite bittet um Bewerbungen an diese Adresse.']]);
        self::assertResponseIsSuccessful();
        self::assertSame(['ergebnis' => 'uebernommen'], $this->jsonAntwort());
        self::assertSame(Auswahlstand::Gewaehlt, $this->originalanzeige($anzeige)->auswahl->stand);

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertSame('karriere@firma.example', $crawler->filter('#bewerbungsadresse-wirksam .bewerbungsadresse-adresse')->text());
        self::assertStringContainsString('in der Originalanzeige der Firma', $crawler->filter('#bewerbungsadresse-wirksam')->text());
        self::assertStringContainsString('Die KI hat karriere@firma.example unter den Adressen der Originalanzeige gewählt', $crawler->filter('#adressauswahl')->text());

        // Doppelt zurückgegeben: nichts ändert sich
        $this->api('POST', '/api/abo/auftraege/'.$auftrag['id'], $schluessel, ['antwort' => ['bewerbungsadresse' => 'jobs@firma.example', 'begruendung' => '…']]);
        self::assertResponseStatusCodeSame(409);
        self::assertSame('karriere@firma.example', $this->originalanzeige($anzeige)->auswahl->adresse);
        $this->api('GET', '/api/abo/auftraege', $schluessel);
        self::assertSame(['auftraege' => []], $this->jsonAntwort());

        self::assertSame([], $this->anbieter->anfragen);
        self::assertSame(0, $this->em()->getRepository(LlmVerbrauch::class)->count([]), 'das Abo zählt weder in Verbrauch noch Tageslimit');
    }

    /**
     * Beginnt eine Auswahl auf das Abo zu warten, startet der Jobfinder die geplante Aufgabe sofort, und solange sie
     * wartet, startet der Lauf jede Minute erneut, sobald die Startregel es zulässt (#322, AboAuftraege::hatOffene).
     */
    public function testEineWartendeAuswahlStartetDieGeplanteAufgabe(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::Abo, apiKey: false);
        $this->em()->clear();
        $konto = $this->em()->find(Jobsuchender::class, $anna->getId());
        self::assertNotNull($konto);
        self::getContainer()->get(AboAufgabenstart::class)->hinterlegen($konto, 'https://api.anthropic.com/v1/claude_code/routines/trig_01ABCdefGHI/fire', 'sk-ant-oat01-Startgeheimnis_1234567890');
        $schluessel = $this->schluesselAnlegen($anna);
        [$treffer] = $this->trefferMitLink($anna);
        $anthropic = $this->anthropic();

        $this->abrufen($treffer);
        $nachrichten = $this->asyncNachrichten(AboAufgabeStarten::class);
        self::assertCount(1, $nachrichten);
        self::assertSame($anna->getId(), $nachrichten[0]->jobsuchenderId);
        self::getContainer()->get(AboAufgabeStartenMessageHandler::class)($nachrichten[0]);
        self::assertCount(1, $anthropic->starts, 'sofort gestartet, nur mit Adresse und Token');
        self::assertSame(['adresse' => 'https://api.anthropic.com/v1/claude_code/routines/trig_01ABCdefGHI/fire', 'token' => 'sk-ant-oat01-Startgeheimnis_1234567890'], $anthropic->starts[0]);

        // Die Aufgabe holt ab, gibt aber nichts zurück: Die Auswahl wartet weiter, nach 5 Minuten startet der Lauf erneut
        $this->uhrStellen('2026-12-30 10:02:00');
        self::assertNotSame('', $this->einzigeAuftragsId($schluessel));
        $this->uhrStellen('2026-12-30 10:05:00');
        self::getContainer()->get(AboAufgabeStartenMessageHandler::class)(new AboAufgabeStarten());
        self::assertCount(1, $anthropic->starts, 'der erste Start war erst um 10:00:01');
        $this->uhrStellen('2026-12-30 10:05:01');
        self::getContainer()->get(AboAufgabeStartenMessageHandler::class)(new AboAufgabeStarten());
        self::assertCount(2, $anthropic->starts);
    }

    /**
     * Wartet eine Auswahl, für die sich keine Anfrage bauen lässt (hier verlangt die Anzeige inzwischen das Portal),
     * liefert die Abholung sie nicht aus. Dann startet auch nichts: sonst holte die Aufgabe alle 5 Minuten eine leere
     * Liste ab und würde gleich wieder gestartet (#322, Kriterium 4).
     */
    public function testEineWartendeAuswahlOhneBaubareAnfrageStartetNichts(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::Abo, apiKey: false);
        $schluessel = $this->schluesselAnlegen($anna);
        [$treffer, $anzeige] = $this->trefferMitLink($anna);
        $this->abrufen($treffer);
        $bisher = $this->originalanzeige($anzeige);
        self::assertTrue($bisher->auswahl->istOffen());
        $verwaltet = $this->em()->find(Anzeige::class, $anzeige->getId());
        self::assertNotNull($verwaltet);
        self::getContainer()->get(Originalanzeigenablage::class)->aktualisieren($verwaltet, new Originalanzeige(
            $bisher->link,
            $bisher->abgerufenAm,
            $bisher->ergebnis,
            new Adressergebnis($bisher->adressen->funde, true),
            $bisher->auswahl,
        ));
        $this->em()->flush();
        $this->em()->clear();
        $konto = $this->em()->find(Jobsuchender::class, $anna->getId());
        self::assertNotNull($konto);
        self::getContainer()->get(AboAufgabenstart::class)->hinterlegen($konto, 'https://api.anthropic.com/v1/claude_code/routines/trig_01ABCdefGHI/fire', 'sk-ant-oat01-Startgeheimnis_1234567890');
        $this->api('GET', '/api/abo/auftraege', $schluessel);
        self::assertSame(['auftraege' => []], $this->jsonAntwort());
        $anthropic = $this->anthropic();

        foreach (['10:00:01', '10:05:01', '11:10:00'] as $uhrzeit) {
            $this->uhrStellen('2026-12-30 '.$uhrzeit);
            self::getContainer()->get(AboAufgabeStartenMessageHandler::class)(new AboAufgabeStarten());
            $this->em()->clear();
            self::assertSame([], $anthropic->starts, $uhrzeit);
        }
        self::assertTrue($this->originalanzeige($anzeige)->auswahl->istOffen(), 'die Auswahl bleibt, wie sie ist');
    }

    public function testEineAdresseAusDemAboDieNichtInDerAnzeigeStehtWirdVerworfen(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::Abo, apiKey: false);
        $schluessel = $this->schluesselAnlegen($anna);
        [$treffer, $anzeige] = $this->trefferMitLink($anna);
        $this->abrufen($treffer);

        $this->api('POST', '/api/abo/auftraege/'.$this->einzigeAuftragsId($schluessel), $schluessel, ['antwort' => ['bewerbungsadresse' => 'erfunden@andere.example', 'begruendung' => 'Steht im Footer.']]);
        self::assertSame(['ergebnis' => 'uebernommen'], $this->jsonAntwort());

        self::assertNull($this->originalanzeige($anzeige)->wirksameAdressen()->bewerbungsadresse());
        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertStringContainsString('Keine erkannt', $crawler->filter('#bewerbungsadresse-wirksam')->text());
        self::assertStringContainsString('keine eindeutige Bewerbungsadresse', $crawler->filter('#adressauswahl')->text());
        self::assertStringNotContainsString('erfunden@andere.example', (string) $this->client->getResponse()->getContent());
    }

    public function testUnbrauchbaresErgebnisAusDemAbo(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::Abo, apiKey: false);
        $schluessel = $this->schluesselAnlegen($anna);
        [$treffer, $anzeige] = $this->trefferMitLink($anna);
        $this->abrufen($treffer);

        $this->api('POST', '/api/abo/auftraege/'.$this->einzigeAuftragsId($schluessel), $schluessel, ['antwort' => ['adresse' => 'jobs@firma.example']]);
        self::assertSame(['ergebnis' => 'unbrauchbar'], $this->jsonAntwort());
        self::assertSame(Auswahlstand::Gescheitert, $this->originalanzeige($anzeige)->auswahl->stand);
    }

    public function testFremdeAuftraegeSindUnsichtbarUndNichtZuBeantworten(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::Abo, apiKey: false);
        $annasSchluessel = $this->schluesselAnlegen($anna);
        $ben = $this->anmelden('ben@example.org', AnschreibenUeber::Abo, apiKey: false);
        $bensSchluessel = $this->schluesselAnlegen($ben);
        [$treffer, $anzeige] = $this->trefferMitLink($anna);
        $this->abrufen($treffer);
        $id = $this->einzigeAuftragsId($annasSchluessel);

        $this->api('GET', '/api/abo/auftraege', $bensSchluessel);
        self::assertSame(['auftraege' => []], $this->jsonAntwort());
        $this->api('POST', '/api/abo/auftraege/'.$id, $bensSchluessel, ['antwort' => ['bewerbungsadresse' => 'jobs@firma.example', 'begruendung' => '…']]);
        self::assertResponseStatusCodeSame(409);
        self::assertTrue($this->originalanzeige($anzeige)->auswahl->istOffen());
    }

    public function testErsatzUeberDenApiKeyNachVierStundenUndSpaeteRueckgabeAendertNichts(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::AboMitErsatz);
        $schluessel = $this->schluesselAnlegen($anna);
        [$treffer, $anzeige] = $this->trefferMitLink($anna);
        $this->abrufen($treffer);
        $id = $this->einzigeAuftragsId($schluessel);

        $this->uhrStellen('2026-12-30 13:59:00');
        $this->ersetzenLaeuft();
        self::assertSame([], $this->asyncNachrichten(AdressauswahlErsatz::class), 'vor 4 Stunden kein Ersatz');

        $this->uhrStellen('2026-12-30 14:00:01');
        $this->ersetzenLaeuft();
        self::assertCount(1, $this->asyncNachrichten(AdressauswahlErsatz::class));

        $this->workerArbeitet();
        self::assertCount(1, $this->anbieter->anfragen);
        self::assertSame(LlmZweck::Bewerbungsadresse, $this->anbieter->anfragen[0]->zweck);
        self::assertSame([self::TEST_API_KEY], $this->anbieter->apiKeys);
        self::assertSame('jobs@firma.example', $this->originalanzeige($anzeige)->auswahl->adresse);
        self::assertSame(1, $this->em()->getRepository(LlmVerbrauch::class)->count(['zweck' => LlmZweck::Bewerbungsadresse]));

        $this->api('POST', '/api/abo/auftraege/'.$id, $schluessel, ['antwort' => ['bewerbungsadresse' => 'karriere@firma.example', 'begruendung' => 'Zu spät.']]);
        self::assertResponseStatusCodeSame(409);
        self::assertSame('jobs@firma.example', $this->originalanzeige($anzeige)->auswahl->adresse);
    }

    public function testErsatzNieUeberDieKiFreigabeOhneEigenenKeyWartetSieWeiter(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::AboMitErsatz, apiKey: false);
        [$treffer, $anzeige] = $this->trefferMitLink($anna);
        $this->abrufen($treffer);

        $this->uhrStellen('2026-12-30 18:00:00');
        $this->ersetzenLaeuft();

        self::assertSame([], $this->asyncNachrichten(AdressauswahlErsatz::class));
        self::assertTrue($this->originalanzeige($anzeige)->auswahl->istOffen());
    }

    public function testWechselAufApiKeyGibtDieAuswahlSofortAnDenWorker(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::Abo);
        [$treffer, $anzeige] = $this->trefferMitLink($anna);
        $this->abrufen($treffer);
        self::assertSame([], $this->anbieter->anfragen);

        $crawler = $this->client->request('GET', '/einstellungen');
        $this->client->submit($crawler->filter('#anschreiben-ueber form.anschreiben-ueber-formular')->form(['anschreiben_ueber' => AnschreibenUeber::ApiKey->value]));
        self::assertResponseRedirects();
        self::assertCount(1, $this->asyncNachrichten(AdressauswahlErsatz::class));

        $this->workerArbeitet();
        self::assertCount(1, $this->anbieter->anfragen);
        self::assertSame('jobs@firma.example', $this->originalanzeige($anzeige)->auswahl->adresse);
    }

    public function testUeberDenApiKeyDirektBeimAbrufUndNachErreichtemTageslimitSpaeter(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::ApiKey);
        $this->kontoAendern($anna, static fn (Jobsuchender $j) => $j->setTageslimitAnschreiben(0));
        [$treffer, $anzeige] = $this->trefferMitLink($anna);

        $this->abrufen($treffer);
        self::assertSame([], $this->anbieter->anfragen, 'Tageslimit für Anschreiben erreicht');
        self::assertTrue($this->originalanzeige($anzeige)->auswahl->istOffen());
        $this->ersetzenLaeuft();
        self::assertSame([], $this->asyncNachrichten(AdressauswahlErsatz::class), 'kein neuer Versuch, solange das Tageslimit erreicht ist');

        $this->kontoAendern($anna, static fn (Jobsuchender $j) => $j->setTageslimitAnschreiben(5));
        $this->ersetzenLaeuft();
        self::assertCount(1, $this->asyncNachrichten(AdressauswahlErsatz::class));
        $this->workerArbeitet();
        self::assertCount(1, $this->anbieter->anfragen);
        self::assertSame('jobs@firma.example', $this->originalanzeige($anzeige)->auswahl->adresse);
    }

    public function testEineVerwaisteAuswahlUebernimmtEinAnderesFreigegebenesKonto(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::Abo, apiKey: false);
        $ben = $this->anmelden('ben@example.org', AnschreibenUeber::ApiKey);
        [$annasTreffer, $anzeige] = $this->trefferMitLink($anna);
        $bensTreffer = $this->weitererTreffer($ben, $anzeige->getStelle(), Bewerbungsstand::Interessant);
        $this->abrufen($annasTreffer);
        self::assertTrue($this->originalanzeige($anzeige)->auswahl->istOffen());

        $sichtung = $this->em()->find(Sichtung::class, $annasTreffer->getId());
        self::assertNotNull($sichtung);
        $this->em()->remove($sichtung);
        $this->em()->flush();
        $this->em()->clear();

        $this->ersetzenLaeuft();
        self::assertSame($bensTreffer->getId(), $this->originalanzeige($anzeige)->auswahl->sichtungId);
        self::assertCount(1, $this->asyncNachrichten(AdressauswahlErsatz::class));
        $this->workerArbeitet();
        self::assertCount(1, $this->anbieter->anfragen);
        self::assertSame($ben->getId(), $this->anbieter->anfragen[0]->jobsuchender->getId());
        self::assertSame('jobs@firma.example', $this->originalanzeige($anzeige)->auswahl->adresse);
    }

    /**
     * Entscheidung des PO vom 30.12.2026 (Korrektur zu #300): Die Auswahl läuft wie der Abruf auch für Konten mit
     * Versand „Aus“.
     */
    public function testDieAuswahlLaeuftAuchBeiVersandAus(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::ApiKey);
        $this->kontoAendern($anna, static fn (Jobsuchender $j) => $j->versandSchalten(Versandmodus::Aus, new \DateTimeImmutable(self::JETZT)));
        [$treffer, $anzeige] = $this->trefferMitLink($anna);

        $this->abrufen($treffer);

        self::assertCount(1, $this->anbieter->anfragen, 'der Call läuft, obwohl der Versand aus ist');
        self::assertSame($anna->getId(), $this->anbieter->anfragen[0]->jobsuchender->getId());
        self::assertSame('jobs@firma.example', $this->originalanzeige($anzeige)->auswahl->adresse);
    }

    /**
     * Entscheidung des PO vom 30.12.2026 (Korrektur zu #300): Eine liegengebliebene Auswahl übernimmt ein anderes
     * Konto mit dem nächsten passenden Treffer, auch eines mit Versand „Aus“, während das ursprüngliche Konto den
     * Versand eingeschaltet hat.
     */
    public function testEineLiegengebliebeneAuswahlUebernimmtAuchEinKontoMitVersandAus(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::Abo, apiKey: false);
        $this->kontoAendern($anna, static fn (Jobsuchender $j) => $j->versandSchalten(Versandmodus::Probelauf, new \DateTimeImmutable(self::JETZT)));
        $ben = $this->anmelden('ben@example.org', AnschreibenUeber::ApiKey);
        $this->kontoAendern($ben, static fn (Jobsuchender $j) => $j->versandSchalten(Versandmodus::Aus, new \DateTimeImmutable(self::JETZT)));
        [$annasTreffer, $anzeige] = $this->trefferMitLink($anna);
        $bensTreffer = $this->weitererTreffer($ben, $anzeige->getStelle(), Bewerbungsstand::Interessant);
        $this->abrufen($annasTreffer);
        self::assertSame([], $this->anbieter->anfragen, 'über Annas Abo kein Call');

        $this->trefferLoeschen($annasTreffer);
        $this->ersetzenLaeuft();
        self::assertSame($bensTreffer->getId(), $this->originalanzeige($anzeige)->auswahl->sichtungId, 'Bens Treffer übernimmt');
        $this->workerArbeitet();

        self::assertCount(1, $this->anbieter->anfragen);
        self::assertSame($ben->getId(), $this->anbieter->anfragen[0]->jobsuchender->getId());
        self::assertSame('jobs@firma.example', $this->originalanzeige($anzeige)->auswahl->adresse);
    }

    /**
     * Entscheidung des PO vom 30.12.2026 (Korrektur zu #300), Mangel 1 der Prüfung: Liegengeblieben ist eine Auswahl
     * auch, wenn ihr Treffer noch passt, sie über sein Konto aber nicht vorankommt. Nach 4 Stunden ohne Ergebnis und
     * ohne einsatzfähigen Weg über den API-Key übernimmt ein anderes Konto mit dem nächsten passenden Treffer; hier
     * läuft Annas geplante Aufgabe im Abo nie.
     */
    public function testEineAuswahlImAboOhneLaufUebernimmtNachVierStundenEinAnderesKonto(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::Abo, apiKey: false);
        $annasSchluessel = $this->schluesselAnlegen($anna);
        $ben = $this->anmelden('ben@example.org', AnschreibenUeber::ApiKey);
        [$annasTreffer, $anzeige] = $this->trefferMitLink($anna);
        $bensTreffer = $this->weitererTreffer($ben, $anzeige->getStelle(), Bewerbungsstand::Interessant);
        $this->abrufen($annasTreffer);
        self::assertSame([], $this->anbieter->anfragen, 'über Annas Abo kein Call');

        $this->uhrStellen('2026-12-30 13:59:00');
        $this->ersetzenLaeuft();
        self::assertSame($annasTreffer->getId(), $this->originalanzeige($anzeige)->auswahl->sichtungId, 'vor 4 Stunden bleibt sie bei Anna');
        self::assertSame([], $this->asyncNachrichten(AdressauswahlErsatz::class));

        $this->uhrStellen('2026-12-30 14:00:01');
        $this->ersetzenLaeuft();
        self::assertSame($bensTreffer->getId(), $this->originalanzeige($anzeige)->auswahl->sichtungId, 'Bens Treffer übernimmt');
        $this->api('GET', '/api/abo/auftraege', $annasSchluessel);
        self::assertSame([], $this->jsonAntwort()['auftraege'] ?? null, 'kein Auftrag mehr in Annas Abo');
        self::assertCount(1, $this->asyncNachrichten(AdressauswahlErsatz::class));
        $this->workerArbeitet();
        self::assertCount(1, $this->anbieter->anfragen);
        self::assertSame($ben->getId(), $this->anbieter->anfragen[0]->jobsuchender->getId());
        self::assertSame('jobs@firma.example', $this->originalanzeige($anzeige)->auswahl->adresse);
    }

    /**
     * @return iterable<string, array{AnschreibenUeber, bool}>
     */
    public static function ohneEinsatzfaehigenKey(): iterable
    {
        yield 'API-Key, abgelehnt' => [AnschreibenUeber::ApiKey, true];
        yield 'mit Ersatz, ohne Key' => [AnschreibenUeber::AboMitErsatz, false];
    }

    /**
     * Ohne gültigen eigenen Key (abgelehnt) bzw. bei „mit Ersatz“ ohne Key kommt die Auswahl über das Konto nicht voran.
     */
    #[DataProvider('ohneEinsatzfaehigenKey')]
    public function testOhneEinsatzfaehigenKeyUebernimmtNachVierStundenEinAnderesKonto(AnschreibenUeber $ueber, bool $abgelehnt): void
    {
        $anna = $this->anmelden('anna@example.org', $ueber, apiKey: $abgelehnt);
        $ben = $this->anmelden('ben@example.org', AnschreibenUeber::ApiKey);
        [$annasTreffer, $anzeige] = $this->trefferMitLink($anna);
        $bensTreffer = $this->weitererTreffer($ben, $anzeige->getStelle(), Bewerbungsstand::Interessant);
        if ($abgelehnt) {
            $this->anbieter->fehler = new LlmFehler(LlmFehlergrund::Zugang, 'HTTP 401');
        }
        $this->abrufen($annasTreffer);
        $this->anbieter->fehler = null;
        self::assertSame($annasTreffer->getId(), $this->originalanzeige($anzeige)->auswahl->sichtungId);

        $this->uhrStellen('2026-12-30 13:59:00');
        $this->ersetzenLaeuft();
        self::assertSame($annasTreffer->getId(), $this->originalanzeige($anzeige)->auswahl->sichtungId, 'vor 4 Stunden bleibt sie bei Anna');
        self::assertSame([], $this->asyncNachrichten(AdressauswahlErsatz::class));

        $this->uhrStellen('2026-12-30 14:00:01');
        $this->ersetzenLaeuft();
        self::assertSame($bensTreffer->getId(), $this->originalanzeige($anzeige)->auswahl->sichtungId, 'Bens Treffer übernimmt');
        $this->workerArbeitet();
        $letzte = $this->anbieter->anfragen[\count($this->anbieter->anfragen) - 1] ?? null;
        self::assertNotNull($letzte);
        self::assertSame($ben->getId(), $letzte->jobsuchender->getId());
        self::assertSame('jobs@firma.example', $this->originalanzeige($anzeige)->auswahl->adresse);
    }

    /**
     * Kommt sie auch beim nächsten Konto nicht voran, wandert sie nach weiteren 4 Stunden reihum weiter, statt an einem
     * Konto hängen zu bleiben. Ein Konto mit einsatzfähigem API-Key behält sie (neuer Versuch, sobald es geht).
     */
    public function testReihumWeiterUndNichtWegVomEinsatzfaehigenKey(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::Abo, apiKey: false);
        $ben = $this->anmelden('ben@example.org', AnschreibenUeber::Abo, apiKey: false);
        [$annasTreffer, $anzeige] = $this->trefferMitLink($anna);
        $bensTreffer = $this->weitererTreffer($ben, $anzeige->getStelle(), Bewerbungsstand::Interessant);
        $this->abrufen($annasTreffer);

        $this->uhrStellen('2026-12-30 14:00:01');
        $this->ersetzenLaeuft();
        self::assertSame($bensTreffer->getId(), $this->originalanzeige($anzeige)->auswahl->sichtungId);
        $this->uhrStellen('2026-12-30 18:00:00');
        $this->ersetzenLaeuft();
        self::assertSame($bensTreffer->getId(), $this->originalanzeige($anzeige)->auswahl->sichtungId, 'Bens 4 Stunden laufen ab der Übernahme');
        $this->uhrStellen('2026-12-30 18:00:02');
        $this->ersetzenLaeuft();
        self::assertSame($annasTreffer->getId(), $this->originalanzeige($anzeige)->auswahl->sichtungId, 'reihum zurück zu Anna');
        self::assertSame([], $this->anbieter->anfragen);

        // Anna stellt auf „API-Key“ mit eigenem Key um, aber Anfrage-Fehler: neuer Versuch erst nach einem Tag, bei ihr
        $this->apiKeyHinterlegen($anna);
        $this->kontoAendern($anna, static fn (Jobsuchender $j) => $j->anschreibenUeberAendern(AnschreibenUeber::ApiKey));
        $this->anbieter->fehler = new LlmFehler(LlmFehlergrund::Anfrage, 'HTTP 404: unbekanntes Modell');
        $this->ersetzenLaeuft();
        $this->workerArbeitet();
        self::assertCount(1, $this->anbieter->anfragen);
        $this->uhrStellen('2026-12-31 12:00:00');
        $this->ersetzenLaeuft();
        self::assertSame($annasTreffer->getId(), $this->originalanzeige($anzeige)->auswahl->sichtungId, 'bleibt beim Konto mit einsatzfähigem Key');
    }

    public function testUebernehmenNurDurchEinenPassendenTrefferEinesNichtRuhendenKontos(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::Abo, apiKey: false);
        $ben = $this->anmelden('ben@example.org', AnschreibenUeber::ApiKey);
        $carla = $this->anmelden('carla@example.org', AnschreibenUeber::ApiKey);
        [$annasTreffer, $anzeige] = $this->trefferMitLink($anna);
        // Neu ohne Bewertung (kein Score ab 75) und schon beworben: kein passender Treffer
        $this->weitererTreffer($ben, $anzeige->getStelle());
        $this->weitererTreffer($this->anmelden('dora@example.org', AnschreibenUeber::ApiKey), $anzeige->getStelle(), Bewerbungsstand::Beworben);
        // Interessant, aber das Konto ruht (Löschfrist)
        $this->weitererTreffer($carla, $anzeige->getStelle(), Bewerbungsstand::Interessant);
        $this->kontoAendern($carla, static fn (Jobsuchender $j) => $j->loeschungBeantragen(new \DateTimeImmutable('2026-12-30 08:00:00')));
        $this->abrufen($annasTreffer);
        $this->trefferLoeschen($annasTreffer);

        $this->ersetzenLaeuft();
        self::assertSame($annasTreffer->getId(), $this->originalanzeige($anzeige)->auswahl->sichtungId, 'niemand übernimmt');
        self::assertSame([], $this->asyncNachrichten(AdressauswahlErsatz::class));

        $bensTreffer = $this->em()->getRepository(Sichtung::class)->findOneBy(['jobsuchender' => $ben->getId()]);
        self::assertNotNull($bensTreffer);
        $bensTreffer->standWechseln(Bewerbungsstand::Interessant, new \DateTimeImmutable(self::JETZT));
        $bensTreffer->bewerbenWuenschen(new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();
        $this->ersetzenLaeuft();
        self::assertSame($bensTreffer->getId(), $this->originalanzeige($anzeige)->auswahl->sichtungId);
        self::assertCount(1, $this->asyncNachrichten(AdressauswahlErsatz::class));
    }

    public function testPasstDerTrefferNichtMehrIstSieVerwaist(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::Abo, apiKey: false);
        $schluessel = $this->schluesselAnlegen($anna);
        $ben = $this->anmelden('ben@example.org', AnschreibenUeber::ApiKey);
        [$annasTreffer, $anzeige] = $this->trefferMitLink($anna);
        $this->abrufen($annasTreffer);
        $this->einzigeAuftragsId($schluessel);

        $sichtung = $this->em()->find(Sichtung::class, $annasTreffer->getId());
        self::assertNotNull($sichtung);
        $sichtung->standWechseln(Bewerbungsstand::Verworfen, new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();
        $this->api('GET', '/api/abo/auftraege', $schluessel);
        self::assertSame([], $this->jsonAntwort()['auftraege'] ?? null, 'kein Auftrag mehr für einen verworfenen Treffer');

        $bensTreffer = $this->weitererTreffer($ben, $anzeige->getStelle(), Bewerbungsstand::Interessant);
        $this->ersetzenLaeuft();
        self::assertSame($bensTreffer->getId(), $this->originalanzeige($anzeige)->auswahl->sichtungId);
        self::assertCount(1, $this->asyncNachrichten(AdressauswahlErsatz::class));
    }

    public function testEineAuswahlEinesRuhendenKontosIstVerwaist(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::ApiKey);
        $this->kontoAendern($anna, static fn (Jobsuchender $j) => $j->setTageslimitAnschreiben(0));
        [$annasTreffer, $anzeige] = $this->trefferMitLink($anna);
        $this->abrufen($annasTreffer);
        self::assertSame($annasTreffer->getId(), $this->originalanzeige($anzeige)->auswahl->sichtungId);

        $this->kontoAendern($anna, static function (Jobsuchender $j): void {
            $j->setTageslimitAnschreiben(5);
            $j->loeschungBeantragen(new \DateTimeImmutable('2026-12-30 09:00:00'));
        });
        $this->ersetzenLaeuft();
        self::assertSame([], $this->asyncNachrichten(AdressauswahlErsatz::class), 'kein Versuch über den Key eines ruhenden Kontos');

        $ben = $this->anmelden('ben@example.org', AnschreibenUeber::ApiKey);
        $bensTreffer = $this->weitererTreffer($ben, $anzeige->getStelle(), Bewerbungsstand::Interessant);
        $this->ersetzenLaeuft();
        self::assertSame($bensTreffer->getId(), $this->originalanzeige($anzeige)->auswahl->sichtungId);
        $this->workerArbeitet();
        self::assertCount(1, $this->anbieter->anfragen);
        self::assertSame($ben->getId(), $this->anbieter->anfragen[0]->jobsuchender->getId());
        self::assertSame('jobs@firma.example', $this->originalanzeige($anzeige)->auswahl->adresse);
    }

    public function testNachEinemAbgelehntenKeyEinNeuerVersuchMitNeuemKey(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::ApiKey);
        [$treffer, $anzeige] = $this->trefferMitLink($anna);
        $this->anbieter->fehler = new LlmFehler(LlmFehlergrund::Zugang, 'HTTP 401');
        $this->abrufen($treffer);
        self::assertTrue($this->originalanzeige($anzeige)->auswahl->istOffen());

        $this->ersetzenLaeuft();
        self::assertSame([], $this->asyncNachrichten(AdressauswahlErsatz::class), 'der Key gilt als ungültig, bis ein neuer da ist');

        $this->anbieter->fehler = null;
        $this->apiKeyHinterlegen($anna);
        $this->ersetzenLaeuft();
        $this->workerArbeitet();
        self::assertCount(2, $this->anbieter->anfragen);
        self::assertSame('jobs@firma.example', $this->originalanzeige($anzeige)->auswahl->adresse);
    }

    public function testNachEinemFehlerDerAnfrageEinNeuerVersuchNachEinemTag(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::ApiKey);
        [$treffer, $anzeige] = $this->trefferMitLink($anna);
        $this->anbieter->fehler = new LlmFehler(LlmFehlergrund::Anfrage, 'HTTP 404: unbekanntes Modell');
        $this->abrufen($treffer);
        self::assertTrue($this->originalanzeige($anzeige)->auswahl->istOffen());

        $this->uhrStellen('2026-12-31 09:45:00');
        $this->ersetzenLaeuft();
        self::assertSame([], $this->asyncNachrichten(AdressauswahlErsatz::class), 'nicht alle 15 Minuten');

        $this->anbieter->fehler = null;
        $this->uhrStellen('2026-12-31 10:01:00');
        $this->ersetzenLaeuft();
        $this->workerArbeitet();
        self::assertCount(2, $this->anbieter->anfragen);
        self::assertSame('jobs@firma.example', $this->originalanzeige($anzeige)->auswahl->adresse);
    }

    private function trefferLoeschen(Sichtung $treffer): void
    {
        $sichtung = $this->em()->find(Sichtung::class, $treffer->getId());
        self::assertNotNull($sichtung);
        $this->em()->remove($sichtung);
        $this->em()->flush();
        $this->em()->clear();
    }

    private function abrufen(Sichtung $treffer): void
    {
        $container = self::getContainer();
        $uhr = $container->get(ClockInterface::class);
        $drossel = new Hostdrossel($uhr);
        $abruf = new Originalanzeigenabruf(
            $this->seiten,
            new RobotsPruefung($this->seiten, $drossel),
            $drossel,
            new Bewerbungsadresssuche(),
            $container->get(Bewerbungsadressenablage::class),
            $container->get(Originalanzeigenablage::class),
            new LlmAdresswahl($container->get(Llm::class), $container->get(Prompts::class), $uhr, new NullLogger(), $container->get(AboAufgabeAnstossen::class)),
            // Die KI hat den Anzeigentext schon gelesen und keine Adresse gefunden (#326, F1): erst dann gilt die Originalanzeige
            new Textlesungen(new TextwahlAttrappe(Adressauswahl::gewaehlt(null, 'Keine eindeutige.')), $container->get(Textlesungsablage::class), $container->get(OffeneAdressauswahlen::class), $container->get(Bewerbungsadressenablage::class), $container->get(AnsprechpartnerAusAnzeige::class), new NullLogger()),
            $uhr,
            new NullLogger(),
        );
        $sichtung = $this->em()->find(Sichtung::class, $treffer->getId());
        self::assertNotNull($sichtung);
        self::assertSame(Abrufausgang::Gelesen, $abruf->fuerTreffer($sichtung));
        $this->em()->flush();
        $this->em()->clear();
    }

    private function originalanzeige(Anzeige $anzeige): Originalanzeige
    {
        $this->em()->clear();
        $frisch = $this->em()->find(Anzeige::class, $anzeige->getId());
        self::assertNotNull($frisch);
        $originalanzeige = self::getContainer()->get(Originalanzeigenablage::class)->lesen($frisch);
        self::assertNotNull($originalanzeige);

        return $originalanzeige;
    }

    private function ersetzenLaeuft(): void
    {
        self::getContainer()->get(AboAuftraegeErsetzenMessageHandler::class)(new AboAuftraegeErsetzen());
        $this->em()->clear();
    }

    private function workerArbeitet(): void
    {
        $async = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(ListableReceiverInterface::class, $async);
        foreach ([...$async->all()] as $umschlag) {
            $nachricht = $umschlag->getMessage();
            if ($nachricht instanceof AdressauswahlErsatz) {
                self::getContainer()->get(AdressauswahlErsatzMessageHandler::class)($nachricht);
            }
            $async->ack($umschlag);
        }
        $this->em()->clear();
    }

    /**
     * @param array<string, mixed>|null $koerper
     */
    private function api(string $methode, string $pfad, string $schluessel, ?array $koerper = null): void
    {
        $this->client->request($methode, $pfad, server: ['HTTP_AUTHORIZATION' => 'Bearer '.$schluessel, 'CONTENT_TYPE' => 'application/json'], content: null === $koerper ? null : json_encode($koerper, \JSON_THROW_ON_ERROR));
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

    private function einzigeAuftragsId(string $schluessel): string
    {
        $this->api('GET', '/api/abo/auftraege', $schluessel);
        $auftraege = $this->jsonAntwort()['auftraege'] ?? null;
        self::assertIsArray($auftraege);
        self::assertCount(1, $auftraege);
        self::assertIsArray($auftraege[0]);
        self::assertIsString($auftraege[0]['id']);

        return $auftraege[0]['id'];
    }

    private function uhrStellen(string $zeit): void
    {
        self::mockTime(new \DateTimeImmutable($zeit, new \DateTimeZone('Europe/Berlin')));
    }

    private function anmelden(string $email, AnschreibenUeber $ueber, bool $apiKey = true): Jobsuchender
    {
        $jobsuchender = $this->jobsuchendenAnlegen($email);
        if ($apiKey) {
            $this->apiKeyHinterlegen($jobsuchender);
        }
        $this->kontoAendern($jobsuchender, static function (Jobsuchender $j) use ($ueber): void {
            $j->automatischBewerbenFreigeben(new \DateTimeImmutable('2026-12-29 09:00:00'));
            $j->anschreibenUeberAendern($ueber);
        });
        $this->client->loginUser($jobsuchender);

        return $jobsuchender;
    }

    /**
     * @param callable(Jobsuchender): void $aenderung
     */
    private function kontoAendern(Jobsuchender $jobsuchender, callable $aenderung): void
    {
        $verwaltet = $this->em()->find(Jobsuchender::class, $jobsuchender->getId());
        self::assertNotNull($verwaltet);
        $aenderung($verwaltet);
        $this->em()->flush();
    }

    private function schluesselAnlegen(Jobsuchender $jobsuchender): string
    {
        $klartext = 'jfabo_'.bin2hex(random_bytes(16));
        $verwaltet = $this->em()->find(Jobsuchender::class, $jobsuchender->getId());
        self::assertNotNull($verwaltet);
        $this->em()->persist(new AboSchluessel($verwaltet, AboSchluessel::hashFuer($klartext), new \DateTimeImmutable('2026-12-29 09:00:00')));
        $this->em()->flush();

        return $klartext;
    }

    /**
     * @return array{Sichtung, Anzeige}
     */
    private function trefferMitLink(Jobsuchender $jobsuchender): array
    {
        $am = new \DateTimeImmutable('2026-12-01 10:00:00');
        $stelle = new Stelle('Muster GmbH', 'PHP-Entwickler (m/w/d)', $am);
        $stelle->setBeschreibung('Wir freuen uns auf dich.', $am);
        $anzeige = new Anzeige($stelle, 'ba', '10000-4711', $am);
        $anzeige->setUrl(self::LINK);
        $anzeige->setRohdaten(['suche' => [], 'details' => ['stellenangebotsBeschreibung' => 'Wir freuen uns auf dich.']]);
        $this->em()->persist($stelle);
        $this->em()->persist($anzeige);
        // „Interessant“: ein passender Treffer, für den die Originalanzeige abgerufen wird
        $sichtung = $this->weitererTreffer($jobsuchender, $stelle, Bewerbungsstand::Interessant);

        return [$sichtung, $anzeige];
    }

    private function weitererTreffer(Jobsuchender $jobsuchender, Stelle $stelle, ?Bewerbungsstand $stand = null): Sichtung
    {
        $verwaltet = $this->em()->find(Jobsuchender::class, $jobsuchender->getId());
        self::assertNotNull($verwaltet);
        $am = new \DateTimeImmutable('2026-12-01 10:00:00');
        // Nach clear() ist die Stelle nicht mehr verwaltet
        $stelle = null === $stelle->getId() ? $stelle : $this->em()->find(Stelle::class, $stelle->getId());
        self::assertNotNull($stelle);
        $sichtung = new Sichtung($verwaltet, $stelle, $am);
        $sichtung->ergebnisUebernehmen(new Sichtungsergebnis([1], []), $am);
        if (null !== $stand) {
            $sichtung->standWechseln($stand, $am);
        }
        // „Gemerkt“ allein passt seit #344 nur ab der Schwelle; passend ohne Score macht erst der Wunsch „Bewerben“
        if (Bewerbungsstand::Interessant === $stand) {
            $sichtung->bewerbenWuenschen($am);
        }
        $this->em()->persist($sichtung);
        $this->em()->flush();

        return $sichtung;
    }

    private function anthropic(): AboAufgabeStarterAttrappe
    {
        $starter = self::getContainer()->get(AboAufgabeStarter::class);
        self::assertInstanceOf(AboAufgabeStarterAttrappe::class, $starter);

        return $starter;
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
