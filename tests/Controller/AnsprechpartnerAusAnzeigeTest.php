<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\AboSchluessel;
use App\Entity\AnschreibenUeber;
use App\Entity\Ansprechpartner;
use App\Entity\Anzeige;
use App\Entity\AutomatischeBewerbung;
use App\Entity\AutomatischeBewerbungZustand;
use App\Entity\Bewerbungsstand;
use App\Entity\Bewertung;
use App\Entity\Jobsuchender;
use App\Entity\Kandidatenprofil;
use App\Entity\LlmVerbrauch;
use App\Entity\LlmZweck;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Message\AboAuftraegeErsetzen;
use App\Message\AutomatischeBewerbungVorbereiten;
use App\Message\TextlesungErsatz;
use App\MessageHandler\AboAuftraegeErsetzenMessageHandler;
use App\MessageHandler\AutomatischeBewerbungVorbereitenMessageHandler;
use App\MessageHandler\TextlesungErsatzMessageHandler;
use App\Service\Ansprechpartner\AnsprechpartnerAngaben;
use App\Service\Ansprechpartner\Ansprechpartnerlauf;
use App\Service\Ansprechpartner\Ansprechpartnerverwaltung;
use App\Service\AutomatischeBewerbung\Bewerbungsvorbereitung;
use App\Service\Bewerbungsadresse\Abrufergebnis;
use App\Service\Bewerbungsadresse\Adressauswahl;
use App\Service\Bewerbungsadresse\Bewerbungsadressen;
use App\Service\Bewerbungsadresse\Bewerbungsadresssuche;
use App\Service\Bewerbungsadresse\OffeneAdressauswahlen;
use App\Service\Bewerbungsadresse\Originalanzeige;
use App\Service\Bewerbungsadresse\Originalanzeigenablage;
use App\Service\Bewerbungsadresse\Textlesestand;
use App\Service\Bewerbungsadresse\Textlesung;
use App\Service\Bewerbungsadresse\Textlesungen;
use App\Service\Bewerbungsadresse\Textlesungsablage;
use App\Service\Bewertung\Bewertungsantwort;
use App\Service\Llm\Llm;
use App\Service\Llm\LlmAnfrage;
use App\Service\Sichtung\Sichtungsergebnis;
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
 * Die KI liest den Ansprechpartner aus der Anzeige (#331, Konzept § 4.11, F9 bis F13): Dieselbe Antwort wie beim Lesen
 * des Anzeigentexts (#326) nennt bis zu 3 Personen; sie werden Ansprechpartner der betroffenen Treffer freigegebener
 * Konten, gekennzeichnet mit „aus der Anzeige“, nur wenn der Treffer noch keinen hat, und nie wieder, wenn sie einmal
 * berücksichtigt sind. Die Adresse der festen Regeln bleibt. LLM ist eine Attrappe, ohne Netz.
 */
final class AnsprechpartnerAusAnzeigeTest extends WebTestCase
{
    use AsyncNachrichten;
    use ClockSensitiveTrait;
    use JobsuchendeAnlegen;
    use LlmBauen;
    use TestzustandZuruecksetzen;

    private const string JETZT = '2026-12-31 10:00:00';
    private const string LINK = 'https://karriere.firma.example/jobs/4711';
    private const string MIT_REGELADRESSE = self::TEXT."\n\nIhre Bewerbung senden Sie bitte an jobs@firma.example.";
    private const string TEXT = "Wir suchen einen PHP-Entwickler (m/w/d).\n\nIhre Ansprechpartnerin:\nFrau Erika\nMuster, Personalreferentin\nTelefon: +49 000 0000000\nerika.muster@firma.example\n\nFachliche Fragen beantwortet Max Beispiel, Teamleitung Entwicklung.";
    private const array PERSONEN = [
        ['name' => 'Frau Erika Muster', 'rolle' => 'Personalreferentin', 'email' => 'erika.muster@firma.example', 'telefon' => '+49 000 0000000'],
        ['name' => 'Max Beispiel', 'rolle' => 'Teamleitung Entwicklung', 'email' => '', 'telefon' => ''],
    ];

    private KernelBrowser $client;
    private LlmAnbieterAttrappe $anbieter;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        self::mockTime(new \DateTimeImmutable(self::JETZT, new \DateTimeZone('Europe/Berlin')));
        $this->anbieter = new LlmAnbieterAttrappe(daten: self::antwort(''));
        self::getContainer()->set(Llm::class, $this->llmBauen($this->anbieter));
    }

    public function testDieKiNenntDieAnsprechpartnerUndSieStehenGekennzeichnetAmTreffer(): void
    {
        $anna = $this->anmelden('anna@example.org');
        [$treffer, $anzeige] = $this->treffer($anna);

        self::assertSame(Textlesestand::KeineAdresse, $this->lesen($treffer));
        $gespeichert = $this->em()->getConnection()->fetchOne('SELECT textlesung FROM anzeige WHERE id = ?', [$anzeige->getId()]);
        self::assertIsString($gespeichert);
        self::assertStringNotContainsString('Muster', $gespeichert, 'die Personen stehen verschlüsselt an der Anzeige');
        self::assertCount(2, $this->textlesung($anzeige)->personen() ?? []);

        self::assertCount(1, $this->anbieter->anfragen);
        self::assertSame(LlmZweck::BewerbungsadresseText, $this->anbieter->anfragen[0]->zweck);
        self::assertSame(1, $this->em()->getRepository(LlmVerbrauch::class)->count(['zweck' => LlmZweck::BewerbungsadresseText]), 'Verbrauch wie in #326');
        self::assertSame([
            ['Frau Erika Muster', 'Personalreferentin', 'erika.muster@firma.example', '+49 000 0000000', true],
            ['Max Beispiel', 'Teamleitung Entwicklung', null, null, true],
        ], $this->ansprechpartner($treffer));

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        $eintraege = $crawler->filter('#ansprechpartner li.ansprechpartner');
        self::assertCount(2, $eintraege);
        self::assertSame('aus der Anzeige', $eintraege->first()->filter('.ansprechpartner-herkunft')->text());
        self::assertSame('Frau Erika Muster', $eintraege->first()->filter('.ansprechpartner-name')->text());
        self::assertCount(1, $eintraege->first()->filter('a.ansprechpartner-bearbeiten'), 'bearbeiten wie bisher');
        self::assertCount(1, $eintraege->first()->filter('form.ansprechpartner-loeschen'), 'löschen wie bisher');

        $crawler = $this->client->click($eintraege->first()->filter('a.ansprechpartner-bearbeiten')->link());
        $this->client->submit($crawler->selectButton('Speichern')->form(), ['ansprechpartner[name]' => 'Erika Muster', 'ansprechpartner[rolle]' => 'Recruiting']);
        self::assertResponseRedirects('/treffer/'.$treffer->getId().'#ansprechpartner', 303);
        $crawler = $this->client->followRedirect();
        self::assertSame('Erika Muster', $crawler->filter('#ansprechpartner li.ansprechpartner')->first()->filter('.ansprechpartner-name')->text());

        $this->client->submit($crawler->filter('#ansprechpartner li.ansprechpartner')->last()->filter('form.ansprechpartner-loeschen')->form());
        self::assertResponseRedirects();
        self::assertCount(1, $this->ansprechpartner($treffer));
    }

    public function testDieAdresseDerRegelnBleibtUndDaraufWartetNichts(): void
    {
        $text = self::TEXT."\n\nIhre Bewerbung senden Sie bitte an jobs@firma.example.";
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::Abo, apiKey: false);
        [$wartet] = $this->treffer($anna, 'Abo GmbH', text: $text);

        self::assertSame(Textlesestand::NichtNoetig, $this->lesen($wartet), 'die Regeln entscheiden; nichts wartet');
        self::assertCount(1, self::getContainer()->get(OffeneAdressauswahlen::class)->imText($anna), 'die KI liest trotzdem, wegen der Ansprechpartner');
        self::assertFalse($this->bewerbungsadressen()->textlesungStehtAus($this->frisch($wartet)), 'Versand wartet nicht (F13)');
        self::assertSame('jobs@firma.example', $this->erkannt($wartet));

        $ben = $this->anmelden('ben@example.org');
        [$gelesen] = $this->treffer($ben, 'Key GmbH', text: $text);
        $this->anbieter->daten = self::antwort('erika.muster@firma.example');

        self::assertSame(Textlesestand::NichtNoetig, $this->lesen($gelesen));

        self::assertCount(1, $this->anbieter->anfragen, 'die KI liest auch bei einer Adresse nach den Regeln');
        self::assertSame('jobs@firma.example', $this->erkannt($gelesen), 'eine Adresse der Regeln ändert sich nicht');
        self::assertCount(2, $this->ansprechpartner($gelesen));
        $crawler = $this->client->request('GET', '/treffer/'.$gelesen->getId());
        self::assertCount(0, $crawler->filter('#textlesung'), 'kein Hinweis auf eine Wahl der KI, die nicht zählt');
    }

    public function testAuchWennDieAnzeigeDasPortalVerlangt(): void
    {
        $anna = $this->anmelden('anna@example.org');
        [$treffer] = $this->treffer($anna, text: self::TEXT."\n\nBitte bewerben Sie sich ausschließlich über unser Bewerberportal.");

        self::assertSame(Textlesestand::NichtNoetig, $this->lesen($treffer));

        self::assertCount(1, $this->anbieter->anfragen);
        self::assertCount(2, $this->ansprechpartner($treffer));
        self::assertNull($this->erkannt($treffer));
    }

    /**
     * Je Fall ein eigener Treffer: abgeschlossen (sonst passend), nicht mehr ausgeschrieben (sonst passend), unter dem
     * Mindest-Score und laufend; dazu, was nicht gelesen wird.
     */
    public function testFuerBewerbungenAuchAbgeschlosseneNichtMehrAusgeschriebeneUndUnterDemMindestScore(): void
    {
        $anna = $this->anmelden('anna@example.org');
        [$abgeschlossen] = $this->treffer($anna, 'Absage GmbH', stand: Bewerbungsstand::Beworben, score: 90);
        $this->standWechseln($abgeschlossen, Bewerbungsstand::Absage);
        [$nichtAusgeschrieben, $beendet] = $this->treffer($anna, 'Beendet GmbH', stand: Bewerbungsstand::Beworben, score: 90);
        $this->ausschreibungBeenden($beendet);
        [$unterScore] = $this->treffer($anna, 'Score GmbH', stand: Bewerbungsstand::Beworben, score: 40);
        [$laufend] = $this->treffer($anna, 'Laufend GmbH', stand: Bewerbungsstand::Gespraech, score: 90);
        [$nichtPassend] = $this->treffer($anna, 'Neu GmbH', stand: Bewerbungsstand::Neu, score: 40);
        [$passendNichtAusgeschrieben, $alt] = $this->treffer($anna, 'Alt GmbH', score: 90);
        $this->ausschreibungBeenden($alt);
        [$ohneText] = $this->treffer($anna, 'Leer GmbH', text: '', stand: Bewerbungsstand::Beworben);

        $this->laufen();

        self::assertCount(4, $this->anbieter->anfragen, 'nur die vier Bewerbungen');
        self::assertCount(2, $this->ansprechpartner($abgeschlossen), 'abgeschlossen');
        self::assertCount(2, $this->ansprechpartner($nichtAusgeschrieben), 'nicht mehr ausgeschrieben');
        self::assertCount(2, $this->ansprechpartner($unterScore), 'unter dem Mindest-Score');
        self::assertCount(2, $this->ansprechpartner($laufend));
        self::assertSame([], $this->ansprechpartner($nichtPassend), 'unter dem Mindest-Score und keine Bewerbung');
        self::assertSame([], $this->ansprechpartner($passendNichtAusgeschrieben), 'ein passender Treffer nur, solange ausgeschrieben (E3)');
        self::assertSame([], $this->ansprechpartner($ohneText), 'ohne Beschreibung übersprungen');
    }

    /**
     * F13 und Entscheidung des PO vom 01.01.2027 (Frage 1): Lesungen nur wegen der Ansprechpartner (Bewerbungen, Adresse
     * nach den Regeln) laufen über den API-Key nur, solange heute weniger als die Hälfte des Tageslimits für Anschreiben
     * verbraucht ist; sie zählen in Tageslimit und Verbrauch. Die andere Hälfte bleibt der Vorbereitung, die deshalb
     * auch bei knappem Tageslimit schreibt und prüft. Den Rest holt ein späterer Tag nach.
     */
    public function testNurWegenDerAnsprechpartnerHoechstensDasHalbeTageslimitDieVorbereitungLaeuftTrotzdem(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->kontoAendern($anna, static fn (Jobsuchender $j) => $j->setTageslimitAnschreiben(4));
        $this->profilAnlegen($anna);
        [$erste] = $this->treffer($anna, 'Beworben 1', stand: Bewerbungsstand::Beworben);
        [$zweite] = $this->treffer($anna, 'Beworben 2', stand: Bewerbungsstand::Beworben);
        [$dritte] = $this->treffer($anna, 'Beworben 3', stand: Bewerbungsstand::Beworben);
        [$passend] = $this->treffer($anna, 'Regeladresse GmbH', text: self::MIT_REGELADRESSE);

        $this->laufen();

        self::assertCount(2, $this->anbieter->anfragen, 'die Hälfte von 4');
        self::assertSame(2, $this->llm()->callsAnschreibenHeute($anna), 'zählt im Tageslimit für Anschreiben');
        self::assertSame(2, $this->em()->getRepository(LlmVerbrauch::class)->count(['zweck' => LlmZweck::BewerbungsadresseText]), 'und im Verbrauch');
        self::assertCount(2, $this->ansprechpartner($erste));
        self::assertCount(2, $this->ansprechpartner($zweite));
        self::assertSame([], $this->ansprechpartner($dritte), 'scheitert am halben Tageslimit');
        self::assertSame([], $this->ansprechpartner($passend), 'auch bei einer Adresse nach den Regeln');
        self::assertSame([], self::getContainer()->get(OffeneAdressauswahlen::class)->imText($anna), 'nichts wartet');
        self::assertSame('jobs@firma.example', $this->erkannt($passend));
        $this->laufen();
        self::assertCount(2, $this->anbieter->anfragen, 'heute nicht mehr');

        // Die Vorbereitung hat die andere Hälfte: Schreiben und Prüfen
        $this->anbieter->beiAnfrage = function (LlmAnfrage $anfrage): void {
            $this->anbieter->daten = match ($anfrage->zweck) {
                LlmZweck::BewerbungSchreiben => ['anschreiben' => "Sehr geehrte Damen und Herren,\n\nich arbeite seit 2015 mit PHP.\n\nMit freundlichen Grüßen\nErika Musterfrau", 'referenznummer' => '', 'fragt_gehaltswunsch' => false, 'fragt_startdatum' => false],
                LlmZweck::BewerbungPruefen => ['bestanden' => true, 'maengel' => []],
                default => self::antwort(''),
            };
        };
        self::getContainer()->get(Bewerbungsvorbereitung::class)->anstossen($this->frisch($passend));
        $this->em()->flush();
        $this->workerArbeitet();

        self::assertSame([LlmZweck::BewerbungSchreiben, LlmZweck::BewerbungPruefen], array_map(static fn (LlmAnfrage $anfrage): LlmZweck => $anfrage->zweck, \array_slice($this->anbieter->anfragen, 2)));
        $bewerbung = $this->em()->getRepository(AutomatischeBewerbung::class)->findOneBy(['sichtung' => $passend->getId()]) ?? self::fail();
        self::assertContains($bewerbung->getZustand(), [AutomatischeBewerbungZustand::Bereit, AutomatischeBewerbungZustand::Wartet], 'vorbereitet, nicht am Tageslimit angehalten');

        // Am nächsten Tag holt der Lauf den Rest nach
        $this->uhrStellen('2027-01-01 10:00:00');
        $this->laufen();
        self::assertCount(6, $this->anbieter->anfragen);
        self::assertCount(2, $this->ansprechpartner($dritte));
        self::assertCount(2, $this->ansprechpartner($passend));
    }

    /**
     * Das Lesen für die Adresse (#326: passender Treffer, ausgeschrieben, keine Adresse nach den Regeln) bleibt
     * unverändert: Es läuft auch, wenn die Hälfte des Tageslimits schon verbraucht ist, bis zum Tageslimit.
     */
    public function testDasLesenFuerDieAdresseBleibtAuchUeberDemHalbenTageslimit(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->kontoAendern($anna, static fn (Jobsuchender $j) => $j->setTageslimitAnschreiben(4));
        [$erste] = $this->treffer($anna, 'Beworben 1', stand: Bewerbungsstand::Beworben);
        $this->treffer($anna, 'Beworben 2', stand: Bewerbungsstand::Beworben);
        [$dritte] = $this->treffer($anna, 'Beworben 3', stand: Bewerbungsstand::Beworben);
        [$passend] = $this->treffer($anna, 'Passend GmbH');

        $this->laufen();

        self::assertCount(3, $this->anbieter->anfragen, 'zwei Bewerbungen, dann der passende Treffer');
        self::assertCount(2, $this->ansprechpartner($erste));
        self::assertSame([], $this->ansprechpartner($dritte));
        self::assertCount(2, $this->ansprechpartner($passend));
        self::assertSame(LlmZweck::BewerbungsadresseText, $this->anbieter->anfragen[2]->zweck);
        self::assertStringContainsString('Passend GmbH', $this->anbieter->anfragen[2]->eingabe, 'der dritte Call liest für den passenden Treffer');
    }

    /**
     * Entscheidung des PO vom 01.01.2027 (Frage 2), E3: Liest die KI nur für eine Bewerbung bei nicht mehr
     * ausgeschriebener Stelle, gilt ihre Adresse nicht, auch nicht ihr „Mail ausgeschlossen“. Die Lesung trägt das
     * Kennzeichen „nur wegen der Ansprechpartner“ und sperrt, solange sie offen ist, die Adresse aus der Originalanzeige
     * nicht.
     */
    public function testDieAdresseDerKiGiltNichtBeiEinerLesungNurFuerEineBewerbung(): void
    {
        $anna = $this->anmelden('anna@example.org');
        [$gelesen, $anzeige] = $this->treffer($anna, 'Key GmbH', stand: Bewerbungsstand::Beworben);
        $this->originalanzeigeFrueherAbgerufen($anzeige);
        $this->ausschreibungBeenden($anzeige);
        [$ausgeschlossen, $zweite] = $this->treffer($anna, 'Portal GmbH', stand: Bewerbungsstand::Beworben);
        $this->originalanzeigeFrueherAbgerufen($zweite);
        $this->ausschreibungBeenden($zweite);
        $this->anbieter->daten = self::antwort('erika.muster@firma.example');

        self::assertSame(Textlesestand::NichtNoetig, $this->lesen($gelesen));
        $this->anbieter->daten = ['bewerbungsadresse' => '', 'mail_ausgeschlossen' => true, 'begruendung' => 'Nur über das Portal.', 'ansprechpartner' => self::PERSONEN];
        self::assertSame(Textlesestand::NichtNoetig, $this->lesen($ausgeschlossen));

        self::assertCount(2, $this->anbieter->anfragen);
        self::assertTrue($this->textlesung($anzeige)->nurAnsprechpartner);
        self::assertSame('erika.muster@firma.example', $this->textlesung($anzeige)->auswahl->adresse, 'die Antwort steht an der Anzeige');
        self::assertSame('jobs@firma.example', $this->erkannt($gelesen), 'die Adresse der KI gilt nicht (E3), die der Originalanzeige schon');
        self::assertSame('jobs@firma.example', $this->erkannt($ausgeschlossen), 'auch „Mail ausgeschlossen“ gilt nicht');
        self::assertCount(2, $this->ansprechpartner($gelesen));
        $crawler = $this->client->request('GET', '/treffer/'.$gelesen->getId());
        self::assertCount(0, $crawler->filter('#textlesung'), 'kein Hinweis auf eine Wahl der KI, die nicht gilt');

        // Über das Abo offen: sperrt die Adresse aus der Originalanzeige nicht
        $ben = $this->anmelden('ben@example.org', AnschreibenUeber::Abo, apiKey: false);
        [$offen, $dritte] = $this->treffer($ben, 'Abo GmbH', stand: Bewerbungsstand::Beworben);
        $this->originalanzeigeFrueherAbgerufen($dritte);
        $this->ausschreibungBeenden($dritte);

        self::assertSame(Textlesestand::NichtNoetig, $this->lesen($offen));

        self::assertTrue($this->textlesung($dritte)->auswahl->istOffen());
        self::assertTrue($this->textlesung($dritte)->nurAnsprechpartner);
        self::assertFalse($this->bewerbungsadressen()->textlesungStehtAus($this->frisch($offen)));
        self::assertSame('jobs@firma.example', $this->erkannt($offen));
    }

    /**
     * Entscheidung des PO vom 01.01.2027 (Frage 2): Sieht später ein passender Treffer bei ausgeschriebener Stelle den
     * Text, den die KI nur für eine Bewerbung gelesen hat, gilt ihre Adresse aus derselben Antwort ab dann wie in #326,
     * ohne neuen Call.
     */
    public function testSiehtEinPassenderTrefferDenTextGiltDieAdresseOhneNeuenCall(): void
    {
        $anna = $this->anmelden('anna@example.org');
        [$bewerbung, $anzeige] = $this->treffer($anna, stand: Bewerbungsstand::Beworben);
        $this->anbieter->daten = self::antwort('erika.muster@firma.example');
        $this->laufen();
        self::assertTrue($this->textlesung($anzeige)->nurAnsprechpartner);
        self::assertNull($this->erkannt($bewerbung));

        $ben = $this->anmelden('ben@example.org');
        $passend = $this->weitererTreffer($ben, $anzeige->getStelle(), Bewerbungsstand::Interessant);

        self::assertSame(Textlesestand::AdresseGefunden, $this->lesen($passend));

        self::assertCount(1, $this->anbieter->anfragen, 'ohne neuen Call');
        self::assertFalse($this->textlesung($anzeige)->nurAnsprechpartner);
        self::assertSame('erika.muster@firma.example', $this->erkannt($passend));
        self::assertSame('erika.muster@firma.example', $this->erkannt($bewerbung), 'ab dann für jeden, der den Text sieht');
        self::assertCount(2, $this->ansprechpartner($passend));
    }

    /**
     * Ersatz nach 4 Stunden (wie in #326) auch für eine Bewerbung bei nicht mehr ausgeschriebener Stelle, ohne passenden
     * Treffer; über den API-Key nur bis zur Hälfte des Tageslimits für Anschreiben (hier 2: ein Call).
     */
    public function testErsatzNachVierStundenFuerEineBewerbungBeiNichtMehrAusgeschriebenerStelle(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::AboMitErsatz);
        $this->kontoAendern($anna, static fn (Jobsuchender $j) => $j->setTageslimitAnschreiben(2));
        [$erste, $anzeige] = $this->treffer($anna, 'Erste GmbH', stand: Bewerbungsstand::Beworben);
        $this->standWechseln($erste, Bewerbungsstand::Absage);
        $this->ausschreibungBeenden($anzeige);
        [$zweite, $andere] = $this->treffer($anna, 'Zweite GmbH', stand: Bewerbungsstand::Beworben);
        $this->ausschreibungBeenden($andere);
        $this->laufen();
        self::assertCount(2, self::getContainer()->get(OffeneAdressauswahlen::class)->imText($anna));

        $this->uhrStellen('2026-12-31 13:59:00');
        $this->ersetzenLaeuft();
        self::assertSame([], $this->asyncNachrichten(TextlesungErsatz::class), 'vor 4 Stunden kein Ersatz');

        $this->uhrStellen('2026-12-31 14:00:01');
        $this->ersetzenLaeuft();
        self::assertCount(2, $this->asyncNachrichten(TextlesungErsatz::class));
        $this->workerArbeitet();

        self::assertCount(1, $this->anbieter->anfragen, 'die zweite erst, wenn wieder weniger als die Hälfte verbraucht ist');
        self::assertSame([self::TEST_API_KEY], $this->anbieter->apiKeys);
        self::assertSame(1, $this->em()->getRepository(LlmVerbrauch::class)->count(['zweck' => LlmZweck::BewerbungsadresseText]));
        self::assertFalse($this->textlesung($anzeige)->auswahl->istOffen());
        self::assertTrue($this->textlesung($andere)->auswahl->istOffen());
        $this->laufen();
        self::assertCount(2, $this->ansprechpartner($erste));
        self::assertSame([], $this->ansprechpartner($zweite));
    }

    /**
     * Übernahme (wie in #326) auch für eine Bewerbung bei nicht mehr ausgeschriebener Stelle: Die Lesung des gelöschten
     * Treffers übernimmt die Bewerbung eines anderen freigegebenen Kontos; das Kennzeichen bleibt.
     */
    public function testUebernahmeFuerEineBewerbungBeiNichtMehrAusgeschriebenerStelle(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::Abo, apiKey: false);
        $ben = $this->anmelden('ben@example.org');
        [$annasTreffer, $anzeige] = $this->treffer($anna, stand: Bewerbungsstand::Beworben);
        $bensTreffer = $this->weitererTreffer($ben, $anzeige->getStelle(), Bewerbungsstand::Beworben);
        $this->standWechseln($bensTreffer, Bewerbungsstand::Absage);
        $this->ausschreibungBeenden($anzeige);
        $this->anbieter->daten = self::antwort('erika.muster@firma.example');
        self::assertSame(Textlesestand::NichtNoetig, $this->lesen($annasTreffer));
        self::assertSame($annasTreffer->getId(), $this->textlesung($anzeige)->auswahl->sichtungId);

        $this->em()->remove($this->frisch($annasTreffer));
        $this->em()->flush();
        $this->em()->clear();
        $this->ersetzenLaeuft();
        self::assertSame($bensTreffer->getId(), $this->textlesung($anzeige)->auswahl->sichtungId);
        $this->workerArbeitet();

        self::assertCount(1, $this->anbieter->anfragen);
        self::assertSame($ben->getId(), $this->anbieter->anfragen[0]->jobsuchender->getId());
        self::assertTrue($this->textlesung($anzeige)->nurAnsprechpartner, 'das Kennzeichen bleibt');
        self::assertNull($this->erkannt($bensTreffer), 'die Adresse der KI gilt nicht (E3)');
        $this->laufen();
        self::assertCount(2, $this->ansprechpartner($bensTreffer));
    }

    public function testEinKontoOhneFreigabeBekommtKeinenUndLoestKeinenKiSchrittAus(): void
    {
        $ben = $this->jobsuchendenAnlegen('ben@example.org');
        $this->apiKeyHinterlegen($ben);
        [$bensTreffer, $anzeige] = $this->treffer($ben, stand: Bewerbungsstand::Beworben);

        $this->laufen();
        self::assertSame([], $this->anbieter->anfragen, 'kein KI-Schritt für ein Konto ohne Freigabe');
        self::assertSame([], $this->ansprechpartner($bensTreffer));

        $anna = $this->anmelden('anna@example.org');
        $annasTreffer = $this->weitererTreffer($anna, $anzeige->getStelle(), Bewerbungsstand::Interessant);
        $this->laufen();

        self::assertCount(1, $this->anbieter->anfragen);
        self::assertSame($anna->getId(), $this->anbieter->anfragen[0]->jobsuchender->getId());
        self::assertCount(2, $this->ansprechpartner($annasTreffer));
        self::assertSame([], $this->ansprechpartner($bensTreffer), 'auch nicht aus dem Ergebnis eines anderen Kontos');
    }

    public function testJederBetroffeneTrefferFreigegebenerKontenBekommtSieAusEinemCall(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $ben = $this->anmelden('ben@example.org');
        [$annasTreffer, $anzeige] = $this->treffer($anna);
        $bensTreffer = $this->weitererTreffer($ben, $anzeige->getStelle(), Bewerbungsstand::Beworben);

        $this->laufen();

        self::assertCount(1, $this->anbieter->anfragen, 'je Anzeige einmal');
        self::assertSame($ben->getId(), $this->anbieter->anfragen[0]->jobsuchender->getId(), 'Bewerbungen zuerst');
        self::assertCount(2, $this->ansprechpartner($annasTreffer));
        self::assertCount(2, $this->ansprechpartner($bensTreffer));
    }

    public function testHatDerTrefferSchonEinenKommtKeinerDazuBearbeiteteBleibenGeloeschteKommenNichtWieder(): void
    {
        $anna = $this->anmelden('anna@example.org');
        [$mitEigenem] = $this->treffer($anna, 'Eigen GmbH');
        $this->verwaltung()->anlegen($this->frisch($mitEigenem), self::angaben('Eigene Notiz'));
        [$treffer, $anzeige] = $this->treffer($anna, 'Muster GmbH');

        $this->laufen();
        self::assertSame([['Eigene Notiz', null, null, null, false]], $this->ansprechpartner($mitEigenem), 'keiner kommt dazu');
        self::assertCount(2, $this->ansprechpartner($treffer));

        $alle = $this->em()->getRepository(Ansprechpartner::class)->findBy(['sichtung' => $treffer->getId()], ['id' => 'ASC']);
        $this->verwaltung()->aendern($alle[0], self::angaben('Erika Geändert'));
        $this->em()->remove($alle[1]);
        $this->em()->flush();
        // Auch ein neuer Text mit neuen Personen bringt nichts zurück
        $this->textAendern($anzeige, self::TEXT."\n\nNeu: Lisa Platzhalter, Recruiting.");
        $this->anbieter->daten = self::antwort('', [['name' => 'Lisa Platzhalter', 'rolle' => 'Recruiting', 'email' => '', 'telefon' => '']]);

        $this->laufen();
        $this->lesen($treffer);

        self::assertSame([['Erika Geändert', null, null, null, true]], $this->ansprechpartner($treffer));
    }

    /**
     * F12: Sind alle Einträge gelöscht, aus der Anzeige wie ein vorher eigener, kommt trotzdem keiner wieder, auch nicht
     * mit einem neuen Text und neuen Personen.
     */
    public function testSindAlleGeloeschtKommtKeinerWieder(): void
    {
        $anna = $this->anmelden('anna@example.org');
        [$mitEigenem, $eigeneAnzeige] = $this->treffer($anna, 'Eigen GmbH');
        $this->verwaltung()->anlegen($this->frisch($mitEigenem), self::angaben('Eigene Notiz'));
        [$treffer, $anzeige] = $this->treffer($anna, 'Muster GmbH');
        $this->em()->flush();
        $this->laufen();
        self::assertCount(1, $this->ansprechpartner($mitEigenem));
        self::assertCount(2, $this->ansprechpartner($treffer));

        foreach ($this->em()->getRepository(Ansprechpartner::class)->findAll() as $eintrag) {
            $this->em()->remove($eintrag);
        }
        $this->em()->flush();
        $neuerText = self::TEXT."\n\nNeu: Lisa Platzhalter, Recruiting.";
        $this->textAendern($anzeige, $neuerText);
        $this->textAendern($eigeneAnzeige, $neuerText);
        $this->anbieter->daten = self::antwort('', [['name' => 'Lisa Platzhalter', 'rolle' => 'Recruiting', 'email' => '', 'telefon' => '']]);

        $this->laufen();
        $this->lesen($treffer);
        $this->lesen($mitEigenem);

        self::assertSame([], $this->ansprechpartner($treffer));
        self::assertSame([], $this->ansprechpartner($mitEigenem));
    }

    /**
     * Übernimmt eine Bewerbung bei nicht mehr ausgeschriebener Stelle eine Lesung aus #326 (ohne Kennzeichen), geht sie
     * nur wegen der Ansprechpartner weiter: Kennzeichen, über den API-Key höchstens das halbe Tageslimit, und ihre Adresse
     * gilt nicht (PO, 01.01.2027, Fragen 1 und 2; Konzept § 4.12).
     */
    public function testUebernimmtEineBewerbungEineLesungAus326GehtSieNurWegenDerAnsprechpartnerWeiter(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::Abo, apiKey: false);
        $ben = $this->anmelden('ben@example.org');
        $this->kontoAendern($ben, static fn (Jobsuchender $j) => $j->setTageslimitAnschreiben(2));
        [$annasTreffer, $anzeige] = $this->treffer($anna);
        $bensTreffer = $this->weitererTreffer($ben, $anzeige->getStelle(), Bewerbungsstand::Beworben);
        $this->anbieter->daten = self::antwort('erika.muster@firma.example');
        self::assertSame(Textlesestand::Aussteht, $this->lesen($annasTreffer));
        self::assertFalse($this->textlesung($anzeige)->nurAnsprechpartner, 'das Lesen aus #326');
        $this->ausschreibungBeenden($anzeige);
        $this->verbrauchAnlegen($ben);

        $this->em()->remove($this->frisch($annasTreffer));
        $this->em()->flush();
        $this->em()->clear();
        $this->ersetzenLaeuft();
        self::assertSame($bensTreffer->getId(), $this->textlesung($anzeige)->auswahl->sichtungId);
        self::assertTrue($this->textlesung($anzeige)->nurAnsprechpartner, 'Kennzeichen bei der Übernahme');
        $this->workerArbeitet();
        self::assertSame([], $this->anbieter->anfragen, 'die Hälfte des Tageslimits ist verbraucht');
        self::assertTrue($this->textlesung($anzeige)->auswahl->istOffen());

        $this->uhrStellen('2027-01-01 10:00:00');
        $this->ersetzenLaeuft();
        $this->workerArbeitet();
        self::assertCount(1, $this->anbieter->anfragen);
        self::assertTrue($this->textlesung($anzeige)->nurAnsprechpartner);
        self::assertNull($this->erkannt($bensTreffer), 'die Adresse der KI gilt nicht (E3)');
        $this->laufen();
        self::assertCount(2, $this->ansprechpartner($bensTreffer));
    }

    /**
     * Wird der Treffer einer Lesung aus #326 selbst zur Bewerbung und endet die Ausschreibung, geht sie beim Ersatz nur
     * wegen der Ansprechpartner weiter, wie bei der Übernahme.
     */
    public function testWirdDerTrefferEinerLesungAus326ZurBewerbungGehtDerErsatzNurWegenDerAnsprechpartnerWeiter(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::AboMitErsatz);
        $this->kontoAendern($anna, static fn (Jobsuchender $j) => $j->setTageslimitAnschreiben(2));
        [$treffer, $anzeige] = $this->treffer($anna);
        $this->anbieter->daten = self::antwort('erika.muster@firma.example');
        self::assertSame(Textlesestand::Aussteht, $this->lesen($treffer));
        self::assertFalse($this->textlesung($anzeige)->nurAnsprechpartner, 'das Lesen aus #326');
        $this->standWechseln($treffer, Bewerbungsstand::Beworben);
        $this->ausschreibungBeenden($anzeige);
        $this->verbrauchAnlegen($anna);

        $this->uhrStellen('2026-12-31 14:00:01');
        $this->ersetzenLaeuft();
        $this->workerArbeitet();
        self::assertSame([], $this->anbieter->anfragen, 'die Hälfte des Tageslimits ist verbraucht');
        self::assertTrue($this->textlesung($anzeige)->auswahl->istOffen());

        $this->uhrStellen('2027-01-01 10:00:00');
        $this->ersetzenLaeuft();
        $this->workerArbeitet();
        self::assertCount(1, $this->anbieter->anfragen);
        self::assertTrue($this->textlesung($anzeige)->nurAnsprechpartner);
        self::assertNull($this->erkannt($treffer), 'die Adresse der KI gilt nicht (E3)');
    }

    /**
     * Über das Abo ebenso: Liefert das Abo für eine Lesung aus #326, deren Treffer inzwischen eine Bewerbung bei nicht
     * mehr ausgeschriebener Stelle ist, gilt ihre Adresse nicht.
     */
    public function testUeberDasAboGiltDieAdresseEinerLesungAus326NichtMehrWennNurEineBewerbungSieSieht(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::Abo, apiKey: false);
        $schluessel = $this->schluesselAnlegen($anna);
        [$treffer, $anzeige] = $this->treffer($anna);
        self::assertSame(Textlesestand::Aussteht, $this->lesen($treffer));
        $this->standWechseln($treffer, Bewerbungsstand::Beworben);
        $this->ausschreibungBeenden($anzeige);

        $this->client->request('GET', '/api/abo/auftraege', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$schluessel]);
        $auftraege = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($auftraege);
        self::assertIsArray($auftraege['auftraege']);
        self::assertCount(1, $auftraege['auftraege']);
        self::assertIsArray($auftraege['auftraege'][0]);
        self::assertIsString($auftraege['auftraege'][0]['id']);
        $this->client->request('POST', '/api/abo/auftraege/'.$auftraege['auftraege'][0]['id'], server: ['HTTP_AUTHORIZATION' => 'Bearer '.$schluessel, 'CONTENT_TYPE' => 'application/json'], content: json_encode(['antwort' => self::antwort('erika.muster@firma.example')], \JSON_THROW_ON_ERROR));
        self::assertResponseIsSuccessful();

        self::assertTrue($this->textlesung($anzeige)->nurAnsprechpartner);
        self::assertNull($this->erkannt($treffer), 'die Adresse der KI gilt nicht (E3)');
    }

    public function testSchonGeleseneAnzeigenWerdenEinmalNachgelesenUndIhreAdresseBleibt(): void
    {
        $anna = $this->anmelden('anna@example.org');
        [$treffer, $anzeige] = $this->treffer($anna);
        // Ein Ergebnis aus #326: nur die Adresse, ohne Personen
        $ablage = self::getContainer()->get(Textlesungsablage::class);
        $ablage->speichern($this->em()->find(Anzeige::class, $anzeige->getId()) ?? self::fail(), new Textlesung(Textlesungsablage::pruefsumme(self::TEXT), Adressauswahl::gewaehlt('erika.muster@firma.example', 'Bewerbungen an die Personalreferentin.', fundstelle: 'erika.muster@firma.example')));
        $this->em()->flush();
        $this->em()->clear();
        self::assertSame('erika.muster@firma.example', $this->erkannt($treffer));
        $this->anbieter->daten = self::antwort('');

        self::assertSame(Textlesestand::AdresseGefunden, $this->lesen($treffer));

        self::assertCount(1, $this->anbieter->anfragen, 'einmal nachgelesen');
        self::assertCount(2, $this->ansprechpartner($treffer));
        self::assertSame('erika.muster@firma.example', $this->erkannt($treffer), 'die Adresse aus #326 bleibt');
        $this->laufen();
        $this->lesen($treffer);
        self::assertCount(1, $this->anbieter->anfragen, 'nur einmal');
    }

    public function testNachholenBewerbungenZuerstDannInteressantDannDerHoehereScore(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->treffer($anna, 'Neu 80', stand: Bewerbungsstand::Neu, score: 80);
        $this->treffer($anna, 'Neu 95', stand: Bewerbungsstand::Neu, score: 95);
        $this->treffer($anna, 'Interessant 50', score: 50);
        $this->treffer($anna, 'Beworben 20', stand: Bewerbungsstand::Beworben, score: 20);
        $this->treffer($anna, 'Neu 30', stand: Bewerbungsstand::Neu, score: 30);

        $reihenfolge = array_map(static fn (Sichtung $sichtung): string => $sichtung->getStelle()->getFirma(), self::getContainer()->get(Ansprechpartnerlauf::class)->treffer());

        self::assertSame(['Beworben 20', 'Interessant 50', 'Neu 95', 'Neu 80'], $reihenfolge);
    }

    public function testHoechstens20WartendeAuftraegeJeKonto(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::Abo, apiKey: false);
        for ($i = 1; $i <= 21; ++$i) {
            $this->treffer($anna, \sprintf('Firma %02d', $i), stand: Bewerbungsstand::Beworben);
        }

        $this->laufen();

        self::assertCount(Textlesungen::HOECHSTENS_WARTEND, self::getContainer()->get(OffeneAdressauswahlen::class)->imText($anna));
        self::assertSame([], $this->anbieter->anfragen, 'über das Abo kein Call');
    }

    public function testUeberDasAboKommenDieAnsprechpartnerMitDemNaechstenLauf(): void
    {
        $anna = $this->anmelden('anna@example.org', AnschreibenUeber::Abo, apiKey: false);
        $schluessel = $this->schluesselAnlegen($anna);
        [$treffer] = $this->treffer($anna, stand: Bewerbungsstand::Beworben);
        $this->laufen();

        $this->client->request('GET', '/api/abo/auftraege', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$schluessel]);
        $auftraege = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($auftraege);
        self::assertIsArray($auftraege['auftraege']);
        self::assertCount(1, $auftraege['auftraege']);
        self::assertIsArray($auftraege['auftraege'][0]);
        self::assertIsString($auftraege['auftraege'][0]['id']);
        $this->client->request('POST', '/api/abo/auftraege/'.$auftraege['auftraege'][0]['id'], server: ['HTTP_AUTHORIZATION' => 'Bearer '.$schluessel, 'CONTENT_TYPE' => 'application/json'], content: json_encode(['antwort' => self::antwort('')], \JSON_THROW_ON_ERROR));
        self::assertResponseIsSuccessful();
        $this->em()->clear();

        $this->laufen();

        self::assertCount(2, $this->ansprechpartner($treffer));
        self::assertSame(0, $this->em()->getRepository(LlmVerbrauch::class)->count([]), 'das Abo zählt nicht im Verbrauch');
    }

    /**
     * @param list<array<string, string>> $personen
     *
     * @return array<string, mixed>
     */
    private static function antwort(string $adresse, array $personen = self::PERSONEN): array
    {
        return ['bewerbungsadresse' => $adresse, 'mail_ausgeschlossen' => false, 'begruendung' => 'Gelesen.', 'ansprechpartner' => $personen];
    }

    private static function angaben(string $name): AnsprechpartnerAngaben
    {
        $angaben = new AnsprechpartnerAngaben();
        $angaben->name = $name;

        return $angaben;
    }

    /**
     * Die Ansprechpartner des Treffers in der Reihenfolge des Anlegens: Name, Rolle, E-Mail, Telefon, aus der Anzeige.
     *
     * @return list<array{?string, ?string, ?string, ?string, bool}>
     */
    private function ansprechpartner(Sichtung $treffer): array
    {
        $this->em()->clear();

        return array_map(static fn ($eintrag): array => [$eintrag->name, $eintrag->rolle, $eintrag->email, $eintrag->telefon, $eintrag->ausAnzeige], $this->verwaltung()->liste($this->frisch($treffer)));
    }

    private function lesen(Sichtung $treffer): Textlesestand
    {
        $stand = self::getContainer()->get(Textlesungen::class)->fuerTreffer($this->frisch($treffer));
        $this->em()->flush();
        $this->em()->clear();

        return $stand;
    }

    private function laufen(): void
    {
        self::getContainer()->get(Ansprechpartnerlauf::class)->laufen();
        $this->em()->clear();
    }

    private function erkannt(Sichtung $treffer): ?string
    {
        $this->em()->clear();

        return $this->bewerbungsadressen()->erkannt($this->frisch($treffer))->bewerbungsadresse()?->adresse;
    }

    private function bewerbungsadressen(): Bewerbungsadressen
    {
        return self::getContainer()->get(Bewerbungsadressen::class);
    }

    private function verwaltung(): Ansprechpartnerverwaltung
    {
        return self::getContainer()->get(Ansprechpartnerverwaltung::class);
    }

    private function frisch(Sichtung $treffer): Sichtung
    {
        return $this->em()->find(Sichtung::class, $treffer->getId()) ?? self::fail();
    }

    private function anmelden(string $email, AnschreibenUeber $ueber = AnschreibenUeber::ApiKey, bool $apiKey = true): Jobsuchender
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
     * Ein Treffer zu einer BA-Anzeige mit dem Text, ohne $stand bei „Interessant“, mit Bewertung, wenn $score angegeben.
     *
     * @return array{Sichtung, Anzeige}
     */
    private function treffer(Jobsuchender $jobsuchender, string $firma = 'Muster GmbH', string $text = self::TEXT, Bewerbungsstand $stand = Bewerbungsstand::Interessant, ?int $score = null): array
    {
        $am = new \DateTimeImmutable('2026-12-01 10:00:00');
        $stelle = new Stelle($firma, 'PHP-Entwickler (m/w/d)', $am);
        $stelle->setBeschreibung('' === $text ? null : $text, $am);
        $anzeige = new Anzeige($stelle, 'ba', 'ref-'.bin2hex(random_bytes(4)), $am);
        $this->em()->persist($stelle);
        $this->em()->persist($anzeige);
        $sichtung = $this->weitererTreffer($jobsuchender, $stelle, $stand);
        if (null !== $score) {
            $this->em()->persist(new Bewertung($this->frisch($sichtung), Bewertungsantwort::pruefen([
                'score' => $score, 'begruendung' => 'Passt.', 'pro' => [], 'contra' => [], 'datengrundlage' => 'gut', 'aus_text' => [],
            ]), 'claude-haiku-5-5', 1, $am));
            $this->em()->flush();
        }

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
        if (Bewerbungsstand::Neu !== $stand) {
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

    private function standWechseln(Sichtung $treffer, Bewerbungsstand $nach): void
    {
        $this->frisch($treffer)->standWechseln($nach, new \DateTimeImmutable('2026-12-10 10:00:00'));
        $this->em()->flush();
        $this->em()->clear();
    }

    private function ausschreibungBeenden(Anzeige $anzeige): void
    {
        $stelle = $this->em()->find(Stelle::class, $anzeige->getStelle()->getId()) ?? self::fail();
        $stelle->alsNichtMehrAusgeschriebenMarkieren(new \DateTimeImmutable('2026-12-30 10:00:00'));
        $this->em()->flush();
        $this->em()->clear();
    }

    private function textAendern(Anzeige $anzeige, string $text): void
    {
        $stelle = $this->em()->find(Stelle::class, $anzeige->getStelle()->getId()) ?? self::fail();
        $stelle->setBeschreibung($text, new \DateTimeImmutable('2026-12-31 09:00:00'));
        $this->em()->flush();
        $this->em()->clear();
    }

    private function profilAnlegen(Jobsuchender $jobsuchender): void
    {
        $verwaltet = $this->em()->find(Jobsuchender::class, $jobsuchender->getId()) ?? self::fail();
        $this->em()->persist(new Kandidatenprofil($verwaltet, 'Erika Musterfrau, PHP seit 2015', 'Remote bevorzugt', new \DateTimeImmutable('2026-12-01 09:00:00')));
        $this->em()->flush();
    }

    /**
     * Vor #326 abgerufen: Die Originalanzeige nennt eine Bewerbungsadresse.
     */
    private function originalanzeigeFrueherAbgerufen(Anzeige $anzeige): void
    {
        $anzeige = $this->em()->find(Anzeige::class, $anzeige->getId()) ?? self::fail();
        $anzeige->setUrl(self::LINK);
        $gefunden = (new Bewerbungsadresssuche())->imText('Bewerbungen bitte an jobs@firma.example senden.')->ausOriginalanzeige(null);
        self::getContainer()->get(Originalanzeigenablage::class)->speichern($anzeige, new Originalanzeige(self::LINK, new \DateTimeImmutable('2026-12-30 10:00:00'), Abrufergebnis::Gelesen, $gefunden));
        $this->em()->flush();
        $this->em()->clear();
    }

    private function verbrauchAnlegen(Jobsuchender $jobsuchender): void
    {
        $verwaltet = $this->em()->find(Jobsuchender::class, $jobsuchender->getId()) ?? self::fail();
        $this->em()->persist(new LlmVerbrauch($verwaltet, LlmZweck::Anschreiben, 'claude-sonnet-5-5', 1, 1, new \DateTimeImmutable('2026-12-31 09:00:00')));
        $this->em()->flush();
        $this->em()->clear();
    }

    private function textlesung(Anzeige $anzeige): Textlesung
    {
        $this->em()->clear();
        $frisch = $this->em()->find(Anzeige::class, $anzeige->getId()) ?? self::fail();

        return self::getContainer()->get(Textlesungsablage::class)->lesen($frisch) ?? self::fail('keine Textlesung');
    }

    private function ersetzenLaeuft(): void
    {
        self::getContainer()->get(AboAuftraegeErsetzenMessageHandler::class)(new AboAuftraegeErsetzen());
        $this->em()->clear();
    }

    /**
     * Der Worker: Ersatz über den API-Key und Vorbereitungen.
     */
    private function workerArbeitet(): void
    {
        $async = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(ListableReceiverInterface::class, $async);
        foreach ([...$async->all()] as $umschlag) {
            $nachricht = $umschlag->getMessage();
            if ($nachricht instanceof TextlesungErsatz) {
                self::getContainer()->get(TextlesungErsatzMessageHandler::class)($nachricht);
            } elseif ($nachricht instanceof AutomatischeBewerbungVorbereiten) {
                self::getContainer()->get(AutomatischeBewerbungVorbereitenMessageHandler::class)($nachricht);
            }
            $async->ack($umschlag);
        }
        $this->em()->clear();
    }

    private function uhrStellen(string $zeit): void
    {
        self::mockTime(new \DateTimeImmutable($zeit, new \DateTimeZone('Europe/Berlin')));
    }

    private function llm(): Llm
    {
        return self::getContainer()->get(Llm::class);
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
