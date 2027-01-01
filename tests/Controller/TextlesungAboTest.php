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
use App\Message\AboAuftraegeErsetzen;
use App\Message\TextlesungErsatz;
use App\MessageHandler\AboAuftraegeErsetzenMessageHandler;
use App\MessageHandler\TextlesungErsatzMessageHandler;
use App\Service\Bewerbungsadresse\Abrufausgang;
use App\Service\Bewerbungsadresse\Abrufergebnis;
use App\Service\Bewerbungsadresse\Adressergebnis;
use App\Service\Bewerbungsadresse\Auswahlstand;
use App\Service\Bewerbungsadresse\Bewerbungsadressen;
use App\Service\Bewerbungsadresse\Bewerbungsadressenablage;
use App\Service\Bewerbungsadresse\Bewerbungsadresssuche;
use App\Service\Bewerbungsadresse\Hostdrossel;
use App\Service\Bewerbungsadresse\LlmTextwahl;
use App\Service\Bewerbungsadresse\OffeneAdressauswahlen;
use App\Service\Bewerbungsadresse\Originalanzeige;
use App\Service\Bewerbungsadresse\Originalanzeigenablage;
use App\Service\Bewerbungsadresse\Originalanzeigenabruf;
use App\Service\Bewerbungsadresse\RobotsPruefung;
use App\Service\Bewerbungsadresse\Textlesestand;
use App\Service\Bewerbungsadresse\Textlesung;
use App\Service\Bewerbungsadresse\Textlesungen;
use App\Service\Bewerbungsadresse\Textlesungsablage;
use App\Service\Llm\Llm;
use App\Service\Llm\Prompts;
use App\Service\Sichtung\Sichtungsergebnis;
use App\Service\StelleHinzufuegen\AbgerufeneSeite;
use App\Service\StelleHinzufuegen\SeitenabrufFehlgeschlagen;
use App\Tests\AdresswahlAttrappe;
use App\Tests\AsyncNachrichten;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\LlmAnbieterAttrappe;
use App\Tests\LlmBauen;
use App\Tests\SeitenabrufAttrappe;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;

/**
 * Die KI liest den Anzeigentext (#326, Konzept § 4.12): Weg, Ersatz nach 4 Stunden, Tageslimit, Verbrauch und Übernahme
 * durch ein anderes Konto wie bei der Auswahl in der Originalanzeige; je Anzeige einmal, höchstens 20 wartende je
 * Konto; die Originalanzeige wird erst danach und nur ohne Fund abgerufen (F1); die Detailansicht zeigt Fundstelle und
 * Begründung. LLM und Seitenabruf sind Attrappen, ohne Netz.
 */
final class TextlesungAboTest extends WebTestCase
{
    use AsyncNachrichten;
    use ClockSensitiveTrait;
    use JobsuchendeAnlegen;
    use LlmBauen;
    use TestzustandZuruecksetzen;

    private const string JETZT = '2026-12-31 10:00:00';
    private const string LINK = 'https://karriere.firma.example/jobs/4711';
    /** Typischer Fehlschlag der festen Regeln: die Adresse erst nach der Anschrift */
    private const string TEXT = "Wir suchen einen PHP-Entwickler (m/w/d).\n\nIhre Bewerbung richten Sie bitte an:\n\nMuster GmbH\nPersonalabteilung\nMusterstr. 1\n00000 Musterstadt\n\npersonal@firma.example";
    private const array ANTWORT = ['bewerbungsadresse' => 'personal@firma.example', 'mail_ausgeschlossen' => false, 'begruendung' => 'Die Anzeige bittet um Bewerbungen an die Personalabteilung.'];

    private KernelBrowser $client;
    private LlmAnbieterAttrappe $anbieter;
    private SeitenabrufAttrappe $seiten;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->uhrStellen(self::JETZT);
        $this->anbieter = new LlmAnbieterAttrappe(daten: self::ANTWORT);
        self::getContainer()->set(Llm::class, $this->llmBauen($this->anbieter));
        $this->seiten = new SeitenabrufAttrappe();
        $this->seiten->proUrl['https://karriere.firma.example/robots.txt'] = SeitenabrufFehlgeschlagen::httpStatus(404);
        $this->seiten->proUrl[self::LINK] = new AbgerufeneSeite('<p>Bewerbungen an jobs@firma.example.</p>', 'text/html', 'utf-8');
    }

    public function testLesenUeberDasAboAlsAuftragOhneVerbrauchUndDetailansicht(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::Abo, apiKey: false);
        $schluessel = $this->schluesselAnlegen($anna);
        [$treffer, $anzeige] = $this->treffer($anna);

        self::assertSame(Textlesestand::Aussteht, $this->lesen($treffer));
        self::assertSame([], $this->anbieter->anfragen, 'über das Abo kein Call');
        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertStringContainsString('liest den Anzeigentext noch', $crawler->filter('#bewerbungsadresse #textlesung')->text());
        self::assertStringContainsString('Keine erkannt', $crawler->filter('#bewerbungsadresse-wirksam')->text());

        $this->api('GET', '/api/abo/auftraege', $schluessel);
        $auftraege = $this->jsonAntwort()['auftraege'];
        self::assertIsArray($auftraege);
        self::assertCount(1, $auftraege);
        $auftrag = $auftraege[0];
        self::assertIsArray($auftrag);
        self::assertSame('adresse_aus_text', $auftrag['art']);
        self::assertSame('Bewerbungsadresse im Anzeigentext suchen', $auftrag['bezeichnung']);
        self::assertSame(LlmTextwahl::schema(), $auftrag['schema']);
        self::assertSame(self::getContainer()->get(Prompts::class)->laden(LlmTextwahl::PROMPT)->text, $auftrag['systemprompt']);
        self::assertIsString($auftrag['eingabe']);
        self::assertStringContainsString('00000 Musterstadt', $auftrag['eingabe'], 'der ganze Text');
        self::assertSame(\sprintf('anzeigetext-%d-20261231100000', $anzeige->getId()), $auftrag['id']);
        self::assertIsString($auftrag['id']);

        $this->api('POST', '/api/abo/auftraege/'.$auftrag['id'], $schluessel, ['antwort' => self::ANTWORT]);
        self::assertResponseIsSuccessful();
        self::assertSame(['ergebnis' => 'uebernommen'], $this->jsonAntwort());

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertSame('personal@firma.example', $crawler->filter('#bewerbungsadresse-wirksam .bewerbungsadresse-adresse')->text());
        self::assertStringContainsString('im Anzeigentext', $crawler->filter('#bewerbungsadresse-wirksam')->text());
        self::assertSame('von der KI gewählt', $crawler->filter('#bewerbungsadresse-von-ki')->text());
        self::assertSame('personal@firma.example', $crawler->filter('#bewerbungsadresse .bewerbungsadresse-fundstelle')->first()->text(), 'Fundstelle');
        self::assertStringContainsString('Begründung: Die Anzeige bittet um Bewerbungen an die Personalabteilung.', $crawler->filter('#textlesung')->text());

        $this->api('POST', '/api/abo/auftraege/'.$auftrag['id'], $schluessel, ['antwort' => self::ANTWORT]);
        self::assertResponseStatusCodeSame(409);
        self::assertSame(0, $this->em()->getRepository(LlmVerbrauch::class)->count([]), 'das Abo zählt weder in Verbrauch noch Tageslimit');
        self::assertSame(Textlesestand::AdresseGefunden, $this->lesen($treffer), 'je Anzeige einmal');
    }

    public function testEineAdresseAusDemAboDieNichtImTextStehtWirdVerworfen(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::Abo, apiKey: false);
        $schluessel = $this->schluesselAnlegen($anna);
        [$treffer, $anzeige] = $this->treffer($anna);
        $this->lesen($treffer);

        $this->api('POST', '/api/abo/auftraege/'.$this->einzigeAuftragsId($schluessel), $schluessel, ['antwort' => ['bewerbungsadresse' => 'erfunden@andere.example', 'mail_ausgeschlossen' => false, 'begruendung' => '…']]);

        self::assertSame(['ergebnis' => 'uebernommen'], $this->jsonAntwort());
        $auswahl = $this->textlesung($anzeige)->auswahl;
        self::assertSame(Auswahlstand::Gewaehlt, $auswahl->stand);
        self::assertNull($auswahl->adresse);
        self::assertNull($this->erkannt($treffer));
    }

    public function testErsatzUeberDenApiKeyNachVierStunden(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::AboMitErsatz);
        $schluessel = $this->schluesselAnlegen($anna);
        [$treffer, $anzeige] = $this->treffer($anna);
        $this->lesen($treffer);
        $id = $this->einzigeAuftragsId($schluessel);

        $this->uhrStellen('2026-12-31 13:59:00');
        $this->ersetzenLaeuft();
        self::assertSame([], $this->asyncNachrichten(TextlesungErsatz::class), 'vor 4 Stunden kein Ersatz');

        $this->uhrStellen('2026-12-31 14:00:01');
        $this->ersetzenLaeuft();
        self::assertCount(1, $this->asyncNachrichten(TextlesungErsatz::class));
        $this->workerArbeitet();

        self::assertCount(1, $this->anbieter->anfragen);
        self::assertSame(LlmZweck::BewerbungsadresseText, $this->anbieter->anfragen[0]->zweck);
        self::assertSame([self::TEST_API_KEY], $this->anbieter->apiKeys);
        self::assertSame('personal@firma.example', $this->textlesung($anzeige)->auswahl->adresse);
        self::assertSame(1, $this->em()->getRepository(LlmVerbrauch::class)->count(['zweck' => LlmZweck::BewerbungsadresseText]));
        $this->api('POST', '/api/abo/auftraege/'.$id, $schluessel, ['antwort' => self::ANTWORT]);
        self::assertResponseStatusCodeSame(409);
    }

    public function testUeberDenApiKeySofortUndNachErreichtemTageslimitSpaeter(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::ApiKey);
        $this->kontoAendern($anna, static fn (Jobsuchender $j) => $j->setTageslimitAnschreiben(0));
        [$treffer, $anzeige] = $this->treffer($anna);

        self::assertSame(Textlesestand::Aussteht, $this->lesen($treffer));
        self::assertSame([], $this->anbieter->anfragen, 'Tageslimit für Anschreiben erreicht');
        $this->ersetzenLaeuft();
        self::assertSame([], $this->asyncNachrichten(TextlesungErsatz::class));

        $this->kontoAendern($anna, static fn (Jobsuchender $j) => $j->setTageslimitAnschreiben(5));
        $this->ersetzenLaeuft();
        $this->workerArbeitet();
        self::assertCount(1, $this->anbieter->anfragen);
        self::assertSame('personal@firma.example', $this->erkannt($treffer));
        self::assertSame(1, $this->llm()->callsAnschreibenHeute($anna), 'zählt im Tageslimit für Anschreiben');
    }

    public function testEineVerwaisteLesungUebernimmtEinAnderesFreigegebenesKonto(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::Abo, apiKey: false);
        $ben = $this->anmelden('ben@example.org', AnschreibenUeber::ApiKey);
        [$annasTreffer, $anzeige] = $this->treffer($anna);
        $bensTreffer = $this->weitererTreffer($ben, $anzeige->getStelle(), Bewerbungsstand::Interessant);
        $this->lesen($annasTreffer);

        $this->trefferLoeschen($annasTreffer);
        $this->ersetzenLaeuft();
        self::assertSame($bensTreffer->getId(), $this->textlesung($anzeige)->auswahl->sichtungId);
        $this->workerArbeitet();

        self::assertCount(1, $this->anbieter->anfragen);
        self::assertSame($ben->getId(), $this->anbieter->anfragen[0]->jobsuchender->getId());
        self::assertSame('personal@firma.example', $this->textlesung($anzeige)->auswahl->adresse);
    }

    public function testEineLiegengebliebeneLesungUebernimmtNachVierStundenEinAnderesKonto(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::Abo, apiKey: false);
        $ben = $this->anmelden('ben@example.org', AnschreibenUeber::ApiKey);
        [$annasTreffer, $anzeige] = $this->treffer($anna);
        $bensTreffer = $this->weitererTreffer($ben, $anzeige->getStelle(), Bewerbungsstand::Interessant);
        $this->lesen($annasTreffer);

        $this->uhrStellen('2026-12-31 13:59:59');
        $this->ersetzenLaeuft();
        self::assertSame($annasTreffer->getId(), $this->textlesung($anzeige)->auswahl->sichtungId, 'vor 4 Stunden bleibt sie bei Anna');

        $this->uhrStellen('2026-12-31 14:00:00');
        $this->ersetzenLaeuft();
        self::assertSame($bensTreffer->getId(), $this->textlesung($anzeige)->auswahl->sichtungId);
        $this->workerArbeitet();
        self::assertSame('personal@firma.example', $this->textlesung($anzeige)->auswahl->adresse);
    }

    public function testHoechstens20WartendeJeKonto(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::Abo, apiKey: false);
        $treffer = [];
        for ($i = 1; $i <= 21; ++$i) {
            $treffer[] = $this->treffer($anna, 'Firma '.$i)[1];
        }

        foreach ($treffer as $nr => $anzeige) {
            $sichtung = $this->em()->getRepository(Sichtung::class)->findOneBy(['stelle' => $anzeige->getStelle()]);
            self::assertNotNull($sichtung);
            self::assertSame(Textlesestand::Aussteht, $this->lesen($sichtung), 'Treffer '.($nr + 1));
        }

        self::assertCount(Textlesungen::HOECHSTENS_WARTEND, self::getContainer()->get(OffeneAdressauswahlen::class)->imText($anna));
        $this->em()->clear();
        self::assertNull($this->em()->find(Anzeige::class, $treffer[20]->getId())?->getTextlesung(), 'der 21. wartet auf einen späteren Lauf');
    }

    public function testDieOriginalanzeigeWirdErstNachDemLesenUndNurOhneFundAbgerufen(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::Abo, apiKey: false);
        $schluessel = $this->schluesselAnlegen($anna);
        [$mitFund] = $this->treffer($anna, 'Mit Fund GmbH', self::LINK);
        [$ohneFund] = $this->treffer($anna, 'Ohne Fund GmbH', self::LINK.'?b');
        $this->seiten->proUrl[self::LINK.'?b'] = new AbgerufeneSeite('<p>Bewerbungen an jobs@firma.example.</p>', 'text/html', 'utf-8');

        self::assertSame(Abrufausgang::KiLiestText, $this->abrufen($mitFund));
        self::assertSame(Abrufausgang::KiLiestText, $this->abrufen($ohneFund));
        self::assertSame([], $this->seiten->urls, 'solange die KI liest, wird nichts abgerufen');

        $this->api('GET', '/api/abo/auftraege', $schluessel);
        $auftraege = $this->jsonAntwort()['auftraege'];
        self::assertIsArray($auftraege);
        self::assertCount(2, $auftraege);
        foreach ($auftraege as $nr => $auftrag) {
            self::assertIsArray($auftrag);
            self::assertIsString($auftrag['id']);
            $antwort = 0 === $nr ? self::ANTWORT : ['bewerbungsadresse' => '', 'mail_ausgeschlossen' => false, 'begruendung' => 'Keine eindeutige.'];
            $this->api('POST', '/api/abo/auftraege/'.$auftrag['id'], $schluessel, ['antwort' => $antwort]);
            self::assertResponseIsSuccessful();
        }

        self::assertSame(Abrufausgang::AdresseImText, $this->abrufen($mitFund), 'die KI fand eine Adresse: kein Abruf');
        self::assertSame([], $this->seiten->urls);
        self::assertSame(Abrufausgang::Gelesen, $this->abrufen($ohneFund), 'ohne Fund danach die Originalanzeige');
        self::assertContains(self::LINK.'?b', $this->seiten->urls);
    }

    public function testDieKiLiestAuchFuerSchonAbgerufeneOriginalanzeigen(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::ApiKey);
        [$treffer, $anzeige] = $this->treffer($anna, link: self::LINK);
        // Vor #326 abgerufen, ohne Lesen des Texts
        $ablage = self::getContainer()->get(Originalanzeigenablage::class);
        $anzeige = $this->em()->find(Anzeige::class, $anzeige->getId()) ?? self::fail();
        $ablage->speichern($anzeige, new Originalanzeige(self::LINK, new \DateTimeImmutable('2026-12-30 10:00:00'), Abrufergebnis::Fehlgeschlagen, new Adressergebnis([], false)));
        $this->em()->flush();
        $this->em()->clear();

        self::assertSame(Abrufausgang::AdresseImText, $this->abrufen($treffer));
        self::assertCount(1, $this->anbieter->anfragen);
        self::assertSame('personal@firma.example', $this->erkannt($treffer));
    }

    /**
     * E3: nur solange die Stelle ausgeschrieben ist. Eine nicht mehr ausgeschriebene liest die KI nicht, auch eine schon
     * wartende Lesung nicht (kein Ersatz, keine Übernahme).
     */
    public function testNichtMehrAusgeschriebeneStellenLiestDieKiNicht(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::ApiKey);
        [$treffer, $anzeige] = $this->treffer($anna);
        $this->ausschreibungBeenden($anzeige);

        self::assertSame(Textlesestand::NichtNoetig, $this->lesen($treffer));
        self::assertSame([], $this->anbieter->anfragen, 'kein Call');
        $this->em()->clear();
        self::assertNull($this->em()->find(Anzeige::class, $anzeige->getId())?->getTextlesung());
    }

    public function testEineWartendeLesungEinerNichtMehrAusgeschriebenenStelleBleibtOhneCall(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::AboMitErsatz);
        $ben = $this->anmelden('ben@example.org', AnschreibenUeber::ApiKey);
        [$annasTreffer, $anzeige] = $this->treffer($anna);
        $this->weitererTreffer($ben, $anzeige->getStelle(), Bewerbungsstand::Interessant);
        self::assertSame(Textlesestand::Aussteht, $this->lesen($annasTreffer));
        $this->ausschreibungBeenden($anzeige);

        $this->uhrStellen('2026-12-31 14:00:00');
        $this->ersetzenLaeuft();
        $this->workerArbeitet();

        self::assertSame([], $this->anbieter->anfragen, 'weder Ersatz noch Übernahme');
        self::assertSame($annasTreffer->getId(), $this->textlesung($anzeige)->auswahl->sichtungId);
    }

    /**
     * Schließt die Anzeige Mail aus, wird die Originalanzeige nur noch wegen des Bewerbungslinks abgerufen: keine
     * Auswahl der Adresse dort, also auch kein LLM-Call dafür.
     */
    public function testNachMailAusgeschlossenKeineAdressauswahlInDerOriginalanzeige(): void
    {
        $this->anbieter->daten = ['bewerbungsadresse' => '', 'mail_ausgeschlossen' => true, 'begruendung' => 'Nur über das Portal.'];
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::ApiKey);
        [$treffer] = $this->treffer($anna, link: self::LINK);
        $wahl = new AdresswahlAttrappe();

        self::assertSame(Abrufausgang::Gelesen, $this->abrufen($treffer, $wahl));

        self::assertContains(self::LINK, $this->seiten->urls, 'abgerufen wegen des Bewerbungslinks');
        self::assertSame([], $wahl->aufrufe, 'keine Adressauswahl');
        self::assertNull($this->erkannt($treffer));
    }

    public function testDieZaehlungNenntDieFundeDerKiGetrennt(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::ApiKey);
        [$treffer] = $this->treffer($anna);
        $this->lesen($treffer);
        $this->treffer($anna, 'Regeln GmbH', null, 'Bewerbungen bitte an jobs@regeln.example senden.');

        $tester = new CommandTester((new Application(self::$kernel ?? self::fail()))->find('app:bewerbungsadressen:zaehlen'));
        $tester->execute([]);
        $ausgabe = $tester->getDisplay();

        self::assertMatchesRegularExpression('/aus dem Anzeigentext \(feste Regeln\)\s+1\s/', $ausgabe);
        self::assertMatchesRegularExpression('/aus dem Anzeigentext \(von der KI gewählt\)\s+1\s/', $ausgabe);
        self::assertMatchesRegularExpression('/Bewerbungsadresse gewählt\s+1\s/', $ausgabe);
        self::assertStringNotContainsString('personal@firma.example', $ausgabe);
    }

    /**
     * F1 an allen Stellen gleich (Bewerbungsadressen::geltend()): Solange die KI den Text noch lesen wird (nicht begonnen,
     * etwa wegen 20 wartender) oder liest, gilt die Adresse einer früher abgerufenen Originalanzeige weder in der
     * Detailansicht noch in der Zählung; erst nach dem Lesen ohne Fund.
     */
    public function testVorDemLesenGiltDieAdresseEinerFrueherAbgerufenenOriginalanzeigeNirgends(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::Abo, apiKey: false);
        $schluessel = $this->schluesselAnlegen($anna);
        [$treffer, $anzeige] = $this->treffer($anna, link: self::LINK);
        $this->originalanzeigeFrueherAbgerufen($anzeige);

        // Nicht begonnen
        $this->keineAdresseAusDerOriginalanzeige($treffer, 'noch nicht gelesen');
        // Begonnen, die Antwort steht aus
        self::assertSame(Textlesestand::Aussteht, $this->lesen($treffer));
        $this->keineAdresseAusDerOriginalanzeige($treffer, 'liest den Anzeigentext noch');

        // Gelesen ohne Fund: Jetzt gilt die Adresse aus der Originalanzeige
        $this->api('POST', '/api/abo/auftraege/'.$this->einzigeAuftragsId($schluessel), $schluessel, ['antwort' => ['bewerbungsadresse' => '', 'mail_ausgeschlossen' => false, 'begruendung' => 'Keine eindeutige.']]);
        self::assertResponseIsSuccessful();
        self::assertSame('jobs@firma.example', $this->erkannt($treffer));
        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertSame('jobs@firma.example', $crawler->filter('#bewerbungsadresse-wirksam .bewerbungsadresse-adresse')->text());
        self::assertMatchesRegularExpression('/aus der Originalanzeige der Firma\s+1\s/', $this->zaehlung());
    }

    /**
     * F1 nur, wo die KI wirklich lesen wird: Sie liest nur für passende Treffer (neu mit Score ab der Schwelle oder
     * „Interessant“). Für einen Treffer, der nicht passt und dessen Text niemand liest, steht nichts aus; die Adresse aus
     * der früher abgerufenen Originalanzeige gilt, und die Detailansicht kündigt kein Lesen an.
     */
    public function testFuerEinenNichtPassendenTrefferStehtKeinLesenAus(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::ApiKey);
        [$treffer, $anzeige] = $this->treffer($anna, link: self::LINK, stand: Bewerbungsstand::Neu);
        $this->originalanzeigeFrueherAbgerufen($anzeige);

        self::assertSame('jobs@firma.example', $this->erkannt($treffer), 'neu ohne Score passt nicht');
        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertSame('jobs@firma.example', $crawler->filter('#bewerbungsadresse-wirksam .bewerbungsadresse-adresse')->text());
        self::assertCount(0, $crawler->filter('#bewerbungsadresse #textlesung'), 'kein angekündigtes Lesen');
        self::assertMatchesRegularExpression('/aus der Originalanzeige der Firma\s+1\s/', $this->zaehlung());
        $sichtung = $this->em()->find(Sichtung::class, $treffer->getId()) ?? self::fail();
        self::assertFalse(self::getContainer()->get(Bewerbungsadressen::class)->textlesungStehtAus($sichtung));
    }

    /**
     * Zwischen dem Ersatzlauf und dem Worker kann der Treffer aufhören zu passen oder die Ausschreibung enden: Dann geht
     * kein Call über den API-Key, wie beim Ersatzlauf selbst (OffeneAdressauswahlen::imText()).
     */
    public function testDerErsatzLiestNichtMehrFuerEinenTrefferDerNichtMehrPasst(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::AboMitErsatz);
        [$treffer, $anzeige] = $this->treffer($anna);
        self::assertSame(Textlesestand::Aussteht, $this->lesen($treffer));
        $this->uhrStellen('2026-12-31 14:00:01');
        $this->ersetzenLaeuft();
        self::assertCount(1, $this->asyncNachrichten(TextlesungErsatz::class));

        $sichtung = $this->em()->find(Sichtung::class, $treffer->getId()) ?? self::fail();
        $sichtung->standWechseln(Bewerbungsstand::Verworfen, new \DateTimeImmutable('2026-12-31 14:00:02'));
        $this->em()->flush();
        $this->em()->clear();
        $this->workerArbeitet();

        self::assertSame([], $this->anbieter->anfragen, 'kein Call');
        self::assertTrue($this->textlesung($anzeige)->auswahl->istOffen());
    }

    public function testDerErsatzLiestNichtMehrNachEndeDerAusschreibung(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::AboMitErsatz);
        [$treffer, $anzeige] = $this->treffer($anna);
        self::assertSame(Textlesestand::Aussteht, $this->lesen($treffer));
        $this->uhrStellen('2026-12-31 14:00:01');
        $this->ersetzenLaeuft();
        self::assertCount(1, $this->asyncNachrichten(TextlesungErsatz::class));

        $this->ausschreibungBeenden($anzeige);
        $this->workerArbeitet();

        self::assertSame([], $this->anbieter->anfragen, 'kein Call');
    }

    /**
     * Vor #326 abgerufen: Die Originalanzeige nennt eine Bewerbungsadresse.
     */
    private function originalanzeigeFrueherAbgerufen(Anzeige $anzeige): void
    {
        $anzeige = $this->em()->find(Anzeige::class, $anzeige->getId()) ?? self::fail();
        $gefunden = (new Bewerbungsadresssuche())->imText('Bewerbungen bitte an jobs@firma.example senden.')->ausOriginalanzeige(null);
        self::getContainer()->get(Originalanzeigenablage::class)->speichern($anzeige, new Originalanzeige(self::LINK, new \DateTimeImmutable('2026-12-30 10:00:00'), Abrufergebnis::Gelesen, $gefunden));
        $this->em()->flush();
        $this->em()->clear();
    }

    private function keineAdresseAusDerOriginalanzeige(Sichtung $treffer, string $hinweis): void
    {
        self::assertNull($this->erkannt($treffer));
        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertStringContainsString('Keine erkannt', $crawler->filter('#bewerbungsadresse-wirksam')->text());
        self::assertStringNotContainsString('in der Originalanzeige der Firma', $crawler->filter('#bewerbungsadresse-wirksam')->text());
        self::assertStringNotContainsString('jobs@firma.example', $crawler->filter('#bewerbungsadresse-wirksam')->text());
        self::assertSame('', $crawler->filter('#bewerbungsadresse-eingabe')->attr('value'), 'nicht als geltende Adresse vorbelegt');
        self::assertCount(0, $crawler->filter('#bewerbungsadresse form.bewerbungsadresse-entfernen'));
        self::assertStringContainsString($hinweis, $crawler->filter('#bewerbungsadresse #textlesung')->text());
        self::assertStringContainsString('Die Adresse aus der Originalanzeige der Firma (jobs@firma.example) gilt erst, wenn die KI im Anzeigentext keine gefunden hat; bis dahin geht nichts an sie.', $crawler->filter('#bewerbungsadresse #textlesung')->text());
        $ausgabe = $this->zaehlung();
        self::assertMatchesRegularExpression('/aus der Originalanzeige der Firma\s+0\s/', $ausgabe);
        self::assertMatchesRegularExpression('/keine Bewerbungsadresse\s+1\s/', $ausgabe);
        self::assertMatchesRegularExpression('/Bewerbungsadresse in der Originalanzeige\s+1\s/', $ausgabe, 'der Abruf selbst zählt weiter');
    }

    private function zaehlung(): string
    {
        $tester = new CommandTester((new Application(self::$kernel ?? self::fail()))->find('app:bewerbungsadressen:zaehlen'));
        $tester->execute([]);

        return $tester->getDisplay();
    }

    private function lesen(Sichtung $treffer): Textlesestand
    {
        $sichtung = $this->em()->find(Sichtung::class, $treffer->getId()) ?? self::fail();
        $stand = self::getContainer()->get(Textlesungen::class)->fuerTreffer($sichtung);
        $this->em()->flush();
        $this->em()->clear();

        return $stand;
    }

    private function abrufen(Sichtung $treffer, AdresswahlAttrappe $wahl = new AdresswahlAttrappe()): Abrufausgang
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
            $wahl,
            $container->get(Textlesungen::class),
            $uhr,
            new NullLogger(),
        );
        $sichtung = $this->em()->find(Sichtung::class, $treffer->getId()) ?? self::fail();
        $ausgang = $abruf->fuerTreffer($sichtung);
        $this->em()->flush();
        $this->em()->clear();

        return $ausgang;
    }

    private function erkannt(Sichtung $treffer): ?string
    {
        $this->em()->clear();
        $sichtung = $this->em()->find(Sichtung::class, $treffer->getId()) ?? self::fail();

        return self::getContainer()->get(Bewerbungsadressen::class)->erkannt($sichtung)->bewerbungsadresse()?->adresse;
    }

    private function textlesung(Anzeige $anzeige): Textlesung
    {
        $this->em()->clear();
        $frisch = $this->em()->find(Anzeige::class, $anzeige->getId()) ?? self::fail();

        return self::getContainer()->get(Textlesungsablage::class)->lesen($frisch) ?? self::fail('keine Textlesung');
    }

    private function ausschreibungBeenden(Anzeige $anzeige): void
    {
        $stelle = $this->em()->find(Stelle::class, $anzeige->getStelle()->getId()) ?? self::fail();
        $stelle->alsNichtMehrAusgeschriebenMarkieren(new \DateTimeImmutable('2026-12-30 10:00:00'));
        $this->em()->flush();
        $this->em()->clear();
    }

    private function trefferLoeschen(Sichtung $treffer): void
    {
        $sichtung = $this->em()->find(Sichtung::class, $treffer->getId()) ?? self::fail();
        $this->em()->remove($sichtung);
        $this->em()->flush();
        $this->em()->clear();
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
            if ($nachricht instanceof TextlesungErsatz) {
                self::getContainer()->get(TextlesungErsatzMessageHandler::class)($nachricht);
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

    private function llm(): Llm
    {
        return self::getContainer()->get(Llm::class);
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
        $verwaltet = $this->em()->find(Jobsuchender::class, $jobsuchender->getId()) ?? self::fail();
        $aenderung($verwaltet);
        $this->em()->flush();
    }

    private function schluesselAnlegen(Jobsuchender $jobsuchender): string
    {
        $klartext = 'jfabo_'.bin2hex(random_bytes(16));
        $verwaltet = $this->em()->find(Jobsuchender::class, $jobsuchender->getId()) ?? self::fail();
        $this->em()->persist(new AboSchluessel($verwaltet, AboSchluessel::hashFuer($klartext), new \DateTimeImmutable('2026-12-29 09:00:00')));
        $this->em()->flush();

        return $klartext;
    }

    /**
     * Ein Treffer, ohne $stand bei „Interessant“ (passend), zu einer BA-Anzeige mit dem Text.
     *
     * @return array{Sichtung, Anzeige}
     */
    private function treffer(Jobsuchender $jobsuchender, string $firma = 'Muster GmbH', ?string $link = null, string $text = self::TEXT, Bewerbungsstand $stand = Bewerbungsstand::Interessant): array
    {
        $am = new \DateTimeImmutable('2026-12-01 10:00:00');
        $stelle = new Stelle($firma, 'PHP-Entwickler (m/w/d)', $am);
        $stelle->setBeschreibung($text, $am);
        $anzeige = new Anzeige($stelle, 'ba', 'ref-'.bin2hex(random_bytes(4)), $am);
        if (null !== $link) {
            $anzeige->setUrl($link);
        }
        $anzeige->setRohdaten(['suche' => [], 'details' => ['stellenangebotsBeschreibung' => $text]]);
        $this->em()->persist($stelle);
        $this->em()->persist($anzeige);
        $sichtung = $this->weitererTreffer($jobsuchender, $stelle, $stand);

        return [$sichtung, $anzeige];
    }

    private function weitererTreffer(Jobsuchender $jobsuchender, Stelle $stelle, Bewerbungsstand $stand): Sichtung
    {
        $verwaltet = $this->em()->find(Jobsuchender::class, $jobsuchender->getId()) ?? self::fail();
        $am = new \DateTimeImmutable('2026-12-01 10:00:00');
        $stelle = null === $stelle->getId() ? $stelle : $this->em()->find(Stelle::class, $stelle->getId());
        self::assertNotNull($stelle);
        $sichtung = new Sichtung($verwaltet, $stelle, $am);
        $sichtung->ergebnisUebernehmen(new Sichtungsergebnis([1], []), $am);
        $sichtung->standWechseln($stand, $am);
        // „Gemerkt“ allein passt seit #344 nur ab der Schwelle; passend ohne Score macht erst der Wunsch „Bewerben“
        if (Bewerbungsstand::Interessant === $stand) {
            $sichtung->bewerbenWuenschen($am);
        }
        $this->em()->persist($sichtung);
        $this->em()->flush();

        return $sichtung;
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
