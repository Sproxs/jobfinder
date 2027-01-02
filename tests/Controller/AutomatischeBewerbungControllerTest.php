<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Anschreiben;
use App\Entity\AutomatischeBewerbung;
use App\Entity\AutomatischeBewerbungZustand;
use App\Entity\Jobsuchender;
use App\Entity\Kandidatenprofil;
use App\Entity\KiFunktion;
use App\Entity\LlmVerbrauch;
use App\Entity\LlmZweck;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Entity\Versandmodus;
use App\Entity\Wartegrund;
use App\Message\AnschreibenEntwerfen;
use App\Message\AnschreibenUeberarbeiten;
use App\Message\AutomatischeBewerbungenFortsetzen;
use App\Message\AutomatischeBewerbungVorbereiten;
use App\MessageHandler\AutomatischeBewerbungenFortsetzenMessageHandler;
use App\MessageHandler\AutomatischeBewerbungVorbereitenMessageHandler;
use App\Repository\AnschreibenRepository;
use App\Repository\AutomatischeBewerbungRepository;
use App\Service\Anschreiben\Anschreibenverwaltung;
use App\Service\Ansprechpartner\AnsprechpartnerAngaben;
use App\Service\Ansprechpartner\Ansprechpartnerverwaltung;
use App\Service\AutomatischeBewerbung\Bewerbungsangaben;
use App\Service\AutomatischeBewerbung\Bewerbungsvorbereitung;
use App\Service\Llm\ApiKeyVerschluesselung;
use App\Service\Llm\Llm;
use App\Service\Llm\LlmAnfrage;
use App\Service\Llm\LlmFehler;
use App\Service\Llm\LlmFehlergrund;
use App\Service\Sichtung\Sichtungsergebnis;
use App\Tests\AsyncNachrichten;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\LlmAnbieterAttrappe;
use App\Tests\LlmBauen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/**
 * Automatische Bewerbung vorbereiten (Konzept § 4.12, #302): Knopf in der Detailansicht, Mailtext schreiben und von
 * einer zweiten KI prüfen lassen, bei Mängeln genau einmal neu schreiben, sonst „wartet auf dich“ mit den Mängeln;
 * Gehaltswunsch und Startdatum gehen immer an die schreibende KI, in die Mail nur, wenn die Anzeige danach fragt (das
 * meldet die KI); ein Ansprechpartner geht als eigenes Feld mit; ein vorhandenes Anschreiben wird nur geprüft;
 * Verbrauch getrennt, am Tageslimit geht es am nächsten Tag weiter. Das LLM ist eine Attrappe, ohne Netz.
 */
final class AutomatischeBewerbungControllerTest extends WebTestCase
{
    use AsyncNachrichten;
    use ClockSensitiveTrait;
    use JobsuchendeAnlegen;
    use LlmBauen;
    use TestzustandZuruecksetzen;

    private const string JETZT = '2026-12-29 14:00:00';
    private const string MAILTEXT = "Sehr geehrte Damen und Herren,\n\nich habe drei Jahre mit Symfony gearbeitet.\n\nMit freundlichen Grüßen\nErika Musterfrau";
    private const string MAILTEXT_NEU = "Sehr geehrte Damen und Herren,\n\nich arbeite seit 2015 mit PHP.\n\nMit freundlichen Grüßen\nErika Musterfrau";
    private const string BESCHREIBUNG = 'Wir suchen eine PHP-Entwicklerin mit Symfony-Erfahrung. Kennziffer 2026-17.';
    private const array BESTANDEN = ['bestanden' => true, 'maengel' => []];
    private const array MANGEL = ['bestanden' => false, 'maengel' => [['art' => 'nicht_belegt', 'beschreibung' => 'Der Text nennt drei Jahre Symfony, der Lebenslauf belegt keine.']]];

    private KernelBrowser $client;
    private LlmAnbieterAttrappe $anbieter;

    /** @var array<string, list<array<string, mixed>>> Antworten je Zweck, in der Reihenfolge der Calls */
    private array $antworten = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        self::mockTime(new \DateTimeImmutable(self::JETZT, new \DateTimeZone('Europe/Berlin')));
        $this->anbieter = new LlmAnbieterAttrappe(modell: 'claude-sonnet-5-5', beiAnfrage: function (LlmAnfrage $anfrage): void {
            $naechste = array_shift($this->antworten[$anfrage->zweck->value]);
            self::assertNotNull($naechste, 'unerwarteter Call für '.$anfrage->zweck->value);
            $this->anbieter->daten = $naechste;
        });
    }

    public function testNichtFreigegebeneKontenSehenNichtsUndBekommen404(): void
    {
        $this->llmEinsetzen();
        $anna = $this->anmelden('anna@example.org', freigegeben: false);
        $treffer = $this->trefferAnlegen($anna);

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('#automatische-bewerbung'));

        $this->client->request('GET', '/treffer/'.$treffer->getId().'/bewerbung');
        self::assertResponseStatusCodeSame(404);
        $this->client->request('POST', '/treffer/'.$treffer->getId().'/bewerbung/vorbereiten', ['_token' => 'egal']);
        self::assertResponseStatusCodeSame(404);
        self::assertSame([], $this->asyncNachrichten(AutomatischeBewerbungVorbereiten::class));
    }

    public function testFremderTrefferErgibt404(): void
    {
        $this->llmEinsetzen();
        $bernd = $this->jobsuchendenAnlegen('bernd@example.org');
        $fremd = $this->trefferAnlegen($bernd);
        $this->anmelden('anna@example.org');

        $this->client->request('GET', '/treffer/'.$fremd->getId().'/bewerbung');
        self::assertResponseStatusCodeSame(404);
    }

    public function testBestandenBeimErstenMalIstVersandfertigMitTextImAnschreibenUndBetreff(): void
    {
        $this->llmEinsetzen();
        $anna = $this->anmelden('anna@example.org');
        $this->angabenSpeichern($anna, 'Gehalt: 62.000 € brutto', 'ab 1. April 2027');
        $treffer = $this->trefferAnlegen($anna);
        $this->antworten = [
            'bewerbung_schreiben' => [self::geschrieben(self::MAILTEXT, '2026-17')],
            'bewerbung_pruefen' => [self::BESTANDEN],
        ];

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        $knopf = $crawler->filter('#automatische-bewerbung form.automatische-bewerbung-vorbereiten button');
        self::assertSame('Bewerbung vorbereiten', trim($knopf->text()));
        self::assertNull($knopf->attr('disabled'));
        $this->client->submit($knopf->form());
        self::assertResponseRedirects('/treffer/'.$treffer->getId().'#automatische-bewerbung', 303);
        self::assertSame([], $this->anbieter->anfragen, 'geschrieben wird erst im Worker');

        $crawler = $this->client->followRedirect();
        self::assertCount(1, $crawler->filter('#automatische-bewerbung .automatische-bewerbung-laeuft[data-controller="nachladen"]'));

        $this->workerArbeitet();

        self::assertCount(2, $this->anbieter->anfragen);
        [$schreiben, $pruefen] = $this->anbieter->anfragen;
        self::assertSame(LlmZweck::BewerbungSchreiben, $schreiben->zweck);
        self::assertSame(Bewerbungsvorbereitung::SCHEMA_SCHREIBEN, $schreiben->schema);
        self::assertSame('claude-sonnet-5-5', $schreiben->modell);
        self::assertStringContainsString('Bewerbungsmail', $schreiben->systemprompt);
        self::assertStringContainsString('Erika Musterfrau, PHP seit 2015', $schreiben->eingabe);
        self::assertStringContainsString(self::BESCHREIBUNG, $schreiben->eingabe);
        // Gehaltswunsch und Startdatum gehen immer an die schreibende KI; ob die Anzeige danach fragt, entscheidet sie
        self::assertStringContainsString("<angaben>\n<gehaltswunsch>Gehalt: 62.000 € brutto</gehaltswunsch>\n<startdatum>ab 1. April 2027</startdatum>\n</angaben>", $schreiben->eingabe);
        self::assertStringNotContainsString('<maengel>', $schreiben->eingabe);
        // Ohne Ansprechpartner am Treffer fehlt das Feld
        self::assertStringNotContainsString('<ansprechpartner', $schreiben->eingabe);
        self::assertSame(LlmZweck::BewerbungPruefen, $pruefen->zweck);
        self::assertSame(Bewerbungsvorbereitung::schemaPruefen(), $pruefen->schema);
        self::assertNotSame($schreiben->schema, $pruefen->schema);
        self::assertSame('claude-sonnet-5-5', $pruefen->modell);
        self::assertStringContainsString('prüfst', $pruefen->systemprompt);
        self::assertStringContainsString("<mailtext>\n".self::MAILTEXT."\n</mailtext>", $pruefen->eingabe);
        // Die schreibende KI meldet keine Nachfrage: Die Prüfung bekommt die Angaben nicht
        self::assertStringNotContainsString('62.000', $pruefen->eingabe);
        self::assertStringNotContainsString('April 2027', $pruefen->eingabe);
        self::assertStringContainsString('<gehaltswunsch>(nicht gefragt)</gehaltswunsch>', $pruefen->eingabe);
        self::assertStringNotContainsString('<ansprechpartner', $pruefen->eingabe);
        self::assertSame([self::TEST_API_KEY, self::TEST_API_KEY], $this->anbieter->apiKeys);

        $bewerbung = $this->bewerbung($treffer);
        self::assertSame(AutomatischeBewerbungZustand::Bereit, $bewerbung->getZustand());
        self::assertSame([], $bewerbung->getGruende());
        self::assertNull($bewerbung->getMaengel());
        self::assertSame('Bewerbung als PHP-Entwickler (m/w/d), Referenznummer 2026-17', $bewerbung->getBetreff());
        self::assertSame(self::MAILTEXT, $this->anschreibenText($treffer));

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertStringContainsString('Geprüft und versandfertig', $crawler->filter('#automatische-bewerbung .automatische-bewerbung-stand')->text());
        self::assertStringContainsString('Referenznummer 2026-17', $crawler->filter('#automatische-bewerbung .automatische-bewerbung-betreff')->text());
        self::assertSame(self::MAILTEXT, $crawler->filter('#anschreiben textarea#anschreiben_text')->text(null, false));
        self::assertSame('Erneut vorbereiten', trim($crawler->filter('#automatische-bewerbung form.automatische-bewerbung-vorbereiten button')->text()));
        // #366, Regel 5: „Erneut vorbereiten“ sucht keine Adresse
        self::assertStringContainsString('Schreibt nur den Text neu und prüft ihn; eine Bewerbungsadresse sucht es nicht', $crawler->filter('#automatische-bewerbung .erneut-vorbereiten-hinweis')->text());
    }

    public function testBeiMaengelnWirdGenauEinmalNeuGeschriebenUndBestehtDann(): void
    {
        $this->llmEinsetzen();
        $anna = $this->anmelden('anna@example.org');
        $treffer = $this->trefferAnlegen($anna);
        $this->antworten = [
            'bewerbung_schreiben' => [self::geschrieben(self::MAILTEXT), self::geschrieben(self::MAILTEXT_NEU)],
            'bewerbung_pruefen' => [self::MANGEL, self::BESTANDEN],
        ];

        $this->vorbereiten($treffer);
        $this->workerArbeitet();

        self::assertSame(
            [LlmZweck::BewerbungSchreiben, LlmZweck::BewerbungPruefen, LlmZweck::BewerbungSchreiben, LlmZweck::BewerbungPruefen],
            array_map(static fn (LlmAnfrage $anfrage): LlmZweck => $anfrage->zweck, $this->anbieter->anfragen),
        );
        $zweitesSchreiben = $this->anbieter->anfragen[2]->eingabe;
        self::assertStringContainsString("<maengel>\n- Nicht belegt: Der Text nennt drei Jahre Symfony, der Lebenslauf belegt keine.\n</maengel>", $zweitesSchreiben);
        self::assertStringContainsString("<bisheriger_text>\n".self::MAILTEXT."\n</bisheriger_text>", $zweitesSchreiben);
        self::assertStringContainsString(self::MAILTEXT_NEU, $this->anbieter->anfragen[3]->eingabe);

        $bewerbung = $this->bewerbung($treffer);
        self::assertSame(AutomatischeBewerbungZustand::Bereit, $bewerbung->getZustand());
        self::assertNull($bewerbung->getMaengel());
        self::assertSame('Bewerbung als PHP-Entwickler (m/w/d)', $bewerbung->getBetreff());
        self::assertSame(self::MAILTEXT_NEU, $this->anschreibenText($treffer));
    }

    public function testBestehtAuchDerZweiteTextNichtWartetSieMitDenMaengelnImKlartext(): void
    {
        $this->llmEinsetzen();
        $anna = $this->anmelden('anna@example.org');
        $treffer = $this->trefferAnlegen($anna);
        $zweiterMangel = ['bestanden' => false, 'maengel' => [['art' => 'falsche_anrede', 'beschreibung' => 'Die Anrede nennt Herrn Beispiel, die Anzeige niemanden.']]];
        $this->antworten = [
            'bewerbung_schreiben' => [self::geschrieben(self::MAILTEXT), self::geschrieben(self::MAILTEXT_NEU)],
            'bewerbung_pruefen' => [self::MANGEL, $zweiterMangel],
        ];

        $this->vorbereiten($treffer);
        $this->workerArbeitet();

        self::assertCount(4, $this->anbieter->anfragen, 'genau einmal neu geschrieben, nicht öfter');
        $bewerbung = $this->bewerbung($treffer);
        self::assertSame(AutomatischeBewerbungZustand::Wartet, $bewerbung->getZustand());
        self::assertSame([Wartegrund::PruefungNichtBestanden], $bewerbung->getGruende());
        self::assertStringNotContainsString('Beispiel', (string) $bewerbung->getMaengel(), 'Mängel nur verschlüsselt');

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertStringContainsString('Wartet auf dich', $crawler->filter('#automatische-bewerbung .automatische-bewerbung-stand')->text());
        self::assertSame('Prüfung nicht bestanden', trim($crawler->filter('#automatische-bewerbung .automatische-bewerbung-grund')->text()));
        self::assertSame(['Falsche Anrede: Die Anrede nennt Herrn Beispiel, die Anzeige niemanden.'], $crawler->filter('#automatische-bewerbung .automatische-bewerbung-mangel')->each(static fn ($li): string => trim($li->text())));
        self::assertSame(self::MAILTEXT_NEU, $this->anschreibenText($treffer), 'der zweite Text bleibt im Anschreiben');
    }

    public function testEinVorhandenesAnschreibenWirdNichtUeberschriebenSondernGeprueft(): void
    {
        $this->llmEinsetzen();
        $anna = $this->anmelden('anna@example.org');
        $treffer = $this->trefferAnlegen($anna);
        $eigenerText = "Hallo Team,\n\nmein eigener Text.\n\nErika";
        $this->anschreibenAnlegen($treffer, $eigenerText);
        $this->antworten = ['bewerbung_pruefen' => [self::geprueft(self::MANGEL)]];

        $this->vorbereiten($treffer);
        $this->workerArbeitet();

        self::assertCount(1, $this->anbieter->anfragen, 'kein Schreiben, keine zweite Runde');
        self::assertSame(LlmZweck::BewerbungPruefen, $this->anbieter->anfragen[0]->zweck);
        self::assertStringContainsString("<mailtext>\n".$eigenerText."\n</mailtext>", $this->anbieter->anfragen[0]->eingabe);
        // Ohne Schreiben meldet keine schreibende KI, ob die Anzeige fragt: Die Prüfung beurteilt es selbst
        self::assertStringContainsString('<nachfrage>selbst beurteilen</nachfrage>', $this->anbieter->anfragen[0]->eingabe);
        self::assertStringNotContainsString('(nicht gefragt)', $this->anbieter->anfragen[0]->eingabe);
        self::assertSame($eigenerText, $this->anschreibenText($treffer));
        $bewerbung = $this->bewerbung($treffer);
        self::assertSame(AutomatischeBewerbungZustand::Wartet, $bewerbung->getZustand());
        self::assertSame([Wartegrund::EigenesAnschreiben, Wartegrund::PruefungNichtBestanden], $bewerbung->getGruende());
        self::assertSame(['Nicht belegt: Der Text nennt drei Jahre Symfony, der Lebenslauf belegt keine.'], $this->vorbereitung()->maengel($bewerbung));
        self::assertSame('Bewerbung als PHP-Entwickler (m/w/d)', $bewerbung->getBetreff());
    }

    public function testEinVorhandenesAnschreibenOhneMaengelWartetTrotzdem(): void
    {
        $this->llmEinsetzen();
        $anna = $this->anmelden('anna@example.org');
        $treffer = $this->trefferAnlegen($anna);
        $this->anschreibenAnlegen($treffer, 'Mein eigener Text.');
        $this->antworten = ['bewerbung_pruefen' => [self::geprueft(self::BESTANDEN)]];

        $this->vorbereiten($treffer);
        $this->workerArbeitet();

        $bewerbung = $this->bewerbung($treffer);
        self::assertSame(AutomatischeBewerbungZustand::Wartet, $bewerbung->getZustand());
        self::assertSame([Wartegrund::EigenesAnschreiben], $bewerbung->getGruende());
        self::assertSame('Mein eigener Text.', $this->anschreibenText($treffer));
    }

    public function testErneutVorbereitenSchreibtEinenUnveraendertenTextNeuUndPrueftEinenGeaenderten(): void
    {
        $this->llmEinsetzen();
        $anna = $this->anmelden('anna@example.org');
        $treffer = $this->trefferAnlegen($anna);
        $this->antworten = [
            'bewerbung_schreiben' => [self::geschrieben(self::MAILTEXT), self::geschrieben(self::MAILTEXT_NEU)],
            'bewerbung_pruefen' => [self::BESTANDEN, self::BESTANDEN, self::geprueft(self::BESTANDEN)],
        ];
        $this->vorbereiten($treffer);
        $this->workerArbeitet();

        // Unverändert: Der eigene Text der Vorbereitung gilt nicht als eigenes Anschreiben
        $this->vorbereiten($treffer);
        $this->workerArbeitet();
        self::assertSame(self::MAILTEXT_NEU, $this->anschreibenText($treffer));
        self::assertSame(AutomatischeBewerbungZustand::Bereit, $this->bewerbung($treffer)->getZustand());

        // Von Hand geändert: nur prüfen, wartet mit „eigenes Anschreiben“
        self::mockTime(new \DateTimeImmutable('2026-12-29 14:05:00', new \DateTimeZone('Europe/Berlin')));
        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        $formular = $crawler->filter('#anschreiben form.anschreiben-formular')->form(['text' => 'Von Hand geändert.']);
        $this->client->submit($formular);
        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertCount(1, $crawler->filter('#automatische-bewerbung .automatische-bewerbung-geaendert'), 'die Seite sagt, dass die Prüfung nicht mehr für den Text gilt');

        $this->vorbereiten($treffer);
        $this->workerArbeitet();
        self::assertCount(5, $this->anbieter->anfragen);
        self::assertSame(LlmZweck::BewerbungPruefen, $this->anbieter->anfragen[4]->zweck);
        self::assertSame('Von Hand geändert.', $this->anschreibenText($treffer));
        self::assertSame([Wartegrund::EigenesAnschreiben], $this->bewerbung($treffer)->getGruende());
    }

    public function testEinUnveraendertGespeicherterTextDerVorbereitungWirdBeimErneutVorbereitenNeuGeschrieben(): void
    {
        $this->llmEinsetzen();
        $anna = $this->anmelden('anna@example.org');
        $treffer = $this->trefferAnlegen($anna);
        $this->antworten = [
            'bewerbung_schreiben' => [self::geschrieben(self::MAILTEXT), self::geschrieben(self::MAILTEXT_NEU)],
            'bewerbung_pruefen' => [self::BESTANDEN, self::BESTANDEN],
        ];
        $this->vorbereiten($treffer);
        $this->workerArbeitet();

        // Von Hand gespeichert, aber unverändert: Es bleibt der Text der Vorbereitung (Prüfsumme), kein eigenes Anschreiben
        self::mockTime(new \DateTimeImmutable('2026-12-29 14:05:00', new \DateTimeZone('Europe/Berlin')));
        $this->anschreibenAendern($treffer, self::MAILTEXT);
        $this->vorbereiten($treffer);
        $this->workerArbeitet();

        self::assertCount(4, $this->anbieter->anfragen);
        self::assertSame(LlmZweck::BewerbungSchreiben, $this->anbieter->anfragen[2]->zweck, 'die KI schreibt neu, wie bei jedem unveränderten Text der Vorbereitung');
        self::assertSame(self::MAILTEXT_NEU, $this->anschreibenText($treffer));
        $bewerbung = $this->bewerbung($treffer);
        self::assertSame(AutomatischeBewerbungZustand::Bereit, $bewerbung->getZustand());
        self::assertSame([], $bewerbung->getGruende());
    }

    public function testImProbelaufBearbeitetesAnschreibenWirdGeprueftUndIstNachBestandenerPruefungVersandfertig(): void
    {
        $this->llmEinsetzen();
        $anna = $this->anmelden('anna@example.org');
        $anna->versandSchalten(Versandmodus::Probelauf, new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();
        $treffer = $this->trefferAnlegen($anna);
        $this->antworten = [
            'bewerbung_schreiben' => [self::geschrieben(self::MAILTEXT)],
            'bewerbung_pruefen' => [self::BESTANDEN, self::geprueft(self::BESTANDEN)],
        ];
        $this->vorbereiten($treffer);
        $this->workerArbeitet();

        // Im Probelauf von Hand geändert, dann erneut vorbereitet: nur geprüft, nicht neu geschrieben
        self::mockTime(new \DateTimeImmutable('2026-12-29 14:05:00', new \DateTimeZone('Europe/Berlin')));
        $this->anschreibenAendern($treffer, 'Im Probelauf von Hand geändert.');
        $this->vorbereiten($treffer);
        $this->workerArbeitet();

        self::assertCount(3, $this->anbieter->anfragen);
        self::assertSame(LlmZweck::BewerbungPruefen, $this->anbieter->anfragen[2]->zweck);
        self::assertSame('Im Probelauf von Hand geändert.', $this->anschreibenText($treffer));
        $bewerbung = $this->bewerbung($treffer);
        self::assertSame(AutomatischeBewerbungZustand::Bereit, $bewerbung->getZustand(), 'besteht der geänderte Text, ist sie versandfertig');
        self::assertSame([], $bewerbung->getGruende());
        self::assertSame(Bewerbungsvorbereitung::pruefsumme('Im Probelauf von Hand geändert.'), $bewerbung->getMailtextPruefsumme(), 'der geprüfte Text ist jetzt der geänderte');
    }

    public function testEinUebernommenerTextBleibtBeimNaechstenErneutVorbereitenGeschuetztUndWirdNurWiederGeprueft(): void
    {
        $this->llmEinsetzen();
        $anna = $this->anmelden('anna@example.org');
        $anna->versandSchalten(Versandmodus::Probelauf, new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();
        $treffer = $this->trefferAnlegen($anna);
        $this->antworten = [
            'bewerbung_schreiben' => [self::geschrieben(self::MAILTEXT), self::geschrieben(self::MAILTEXT_NEU)],
            'bewerbung_pruefen' => [self::BESTANDEN, self::geprueft(self::BESTANDEN), self::geprueft(self::BESTANDEN), self::geprueft(self::MANGEL)],
        ];
        $this->vorbereiten($treffer);
        $this->workerArbeitet();
        $this->probelaufMailVermerken($treffer);
        self::mockTime(new \DateTimeImmutable('2026-12-29 14:05:00', new \DateTimeZone('Europe/Berlin')));
        $this->anschreibenAendern($treffer, 'Im Probelauf von Hand geändert.');
        $this->vorbereiten($treffer);
        $this->workerArbeitet();
        self::assertSame(AutomatischeBewerbungZustand::Bereit, $this->bewerbung($treffer)->getZustand(), 'Ausgangslage: der geänderte Text ist übernommen');

        // Noch einmal „Erneut vorbereiten“: Der übernommene Text ist weiter der des Jobsuchenden, die KI schreibt nicht darüber
        self::mockTime(new \DateTimeImmutable('2026-12-29 14:10:00', new \DateTimeZone('Europe/Berlin')));
        $this->vorbereiten($treffer);
        $this->workerArbeitet();

        self::assertCount(4, $this->anbieter->anfragen);
        self::assertSame(LlmZweck::BewerbungPruefen, $this->anbieter->anfragen[3]->zweck, 'nur wieder geprüft, nicht neu geschrieben');
        self::assertSame('Im Probelauf von Hand geändert.', $this->anschreibenText($treffer));
        self::assertSame(AutomatischeBewerbungZustand::Bereit, $this->bewerbung($treffer)->getZustand(), 'besteht er wieder, bleibt sie versandfertig');

        // Und noch einmal, diesmal mit Mängeln: Auch dann wird er nicht neu geschrieben, die Bewerbung wartet
        self::mockTime(new \DateTimeImmutable('2026-12-29 14:15:00', new \DateTimeZone('Europe/Berlin')));
        $this->vorbereiten($treffer);
        $this->workerArbeitet();

        self::assertCount(5, $this->anbieter->anfragen, 'kein zweiter Schreibversuch über den eigenen Text');
        self::assertSame(LlmZweck::BewerbungPruefen, $this->anbieter->anfragen[4]->zweck);
        self::assertSame('Im Probelauf von Hand geändert.', $this->anschreibenText($treffer));
        $bewerbung = $this->bewerbung($treffer);
        self::assertSame(AutomatischeBewerbungZustand::Wartet, $bewerbung->getZustand());
        self::assertSame([Wartegrund::EigenesAnschreiben, Wartegrund::PruefungNichtBestanden], $bewerbung->getGruende());
    }

    public function testNachDemProbelaufBearbeitetesAnschreibenMitMaengelnWartetWeiter(): void
    {
        $this->llmEinsetzen();
        $anna = $this->anmelden('anna@example.org');
        $anna->versandSchalten(Versandmodus::Probelauf, new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();
        $treffer = $this->trefferAnlegen($anna);
        $this->antworten = [
            'bewerbung_schreiben' => [self::geschrieben(self::MAILTEXT)],
            'bewerbung_pruefen' => [self::BESTANDEN, self::geprueft(self::MANGEL)],
        ];
        $this->vorbereiten($treffer);
        $this->workerArbeitet();
        $this->probelaufMailVermerken($treffer);
        $konto = $this->em()->find(Jobsuchender::class, $anna->getId()) ?? self::fail();
        $konto->versandSchalten(Versandmodus::Echt, new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();

        self::mockTime(new \DateTimeImmutable('2026-12-29 14:05:00', new \DateTimeZone('Europe/Berlin')));
        $this->anschreibenAendern($treffer, 'Nach dem Probelauf geändert.');
        $this->vorbereiten($treffer);
        $this->workerArbeitet();

        self::assertCount(3, $this->anbieter->anfragen, 'ein eigener Text wird nicht neu geschrieben');
        $bewerbung = $this->bewerbung($treffer);
        self::assertSame(AutomatischeBewerbungZustand::Wartet, $bewerbung->getZustand());
        self::assertSame([Wartegrund::EigenesAnschreiben, Wartegrund::PruefungNichtBestanden], $bewerbung->getGruende());
        self::assertSame('Nach dem Probelauf geändert.', $this->anschreibenText($treffer));
    }

    public function testNachDemProbelaufBearbeitetesAnschreibenIstAuchBeiEchtNachBestandenerPruefungVersandfertig(): void
    {
        $this->llmEinsetzen();
        $anna = $this->anmelden('anna@example.org');
        $anna->versandSchalten(Versandmodus::Probelauf, new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();
        $treffer = $this->trefferAnlegen($anna);
        $this->antworten = [
            'bewerbung_schreiben' => [self::geschrieben(self::MAILTEXT)],
            'bewerbung_pruefen' => [self::BESTANDEN, self::geprueft(self::BESTANDEN)],
        ];
        $this->vorbereiten($treffer);
        $this->workerArbeitet();
        $this->probelaufMailVermerken($treffer);
        $konto = $this->em()->find(Jobsuchender::class, $anna->getId()) ?? self::fail();
        $konto->versandSchalten(Versandmodus::Echt, new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();

        self::mockTime(new \DateTimeImmutable('2026-12-29 14:05:00', new \DateTimeZone('Europe/Berlin')));
        $this->anschreibenAendern($treffer, 'Nach dem Probelauf geändert.');
        $this->vorbereiten($treffer);
        $this->workerArbeitet();

        $bewerbung = $this->bewerbung($treffer);
        self::assertSame(AutomatischeBewerbungZustand::Bereit, $bewerbung->getZustand(), 'sie wird nachgeholt');
        self::assertSame([], $bewerbung->getGruende());
    }

    public function testBeiEchtBearbeitetesAnschreibenOhneProbelaufWartetWeiterAlsEigenesAnschreiben(): void
    {
        $this->llmEinsetzen();
        $anna = $this->anmelden('anna@example.org');
        $anna->versandSchalten(Versandmodus::Echt, new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();
        $treffer = $this->trefferAnlegen($anna);
        $this->antworten = [
            'bewerbung_schreiben' => [self::geschrieben(self::MAILTEXT)],
            'bewerbung_pruefen' => [self::BESTANDEN, self::geprueft(self::BESTANDEN)],
        ];
        $this->vorbereiten($treffer);
        $this->workerArbeitet();

        self::mockTime(new \DateTimeImmutable('2026-12-29 14:05:00', new \DateTimeZone('Europe/Berlin')));
        $this->anschreibenAendern($treffer, 'Bei Echt von Hand geändert.');
        $this->vorbereiten($treffer);
        $this->workerArbeitet();

        self::assertSame([Wartegrund::EigenesAnschreiben], $this->bewerbung($treffer)->getGruende());
    }

    public function testEinVorhandenesAnschreibenWartetAuchImProbelauf(): void
    {
        $this->llmEinsetzen();
        $anna = $this->anmelden('anna@example.org');
        $anna->versandSchalten(Versandmodus::Probelauf, new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();
        $treffer = $this->trefferAnlegen($anna);
        $this->anschreibenAnlegen($treffer, 'Mein eigener Text von vorher.');
        $this->antworten = ['bewerbung_pruefen' => [self::geprueft(self::BESTANDEN)]];

        $this->vorbereiten($treffer);
        $this->workerArbeitet();

        self::assertSame([Wartegrund::EigenesAnschreiben], $this->bewerbung($treffer)->getGruende(), 'ein Anschreiben von vor der Vorbereitung geht nie automatisch raus');
    }

    /**
     * Option A des PO (30.12.2026, nach Prüfung 1 von PR #316): Bei einem Text, den die KI nicht geschrieben hat (hier
     * im Probelauf bearbeitet), meldet keine schreibende KI, ob die Anzeige fragt. Die Prüfung bekommt deshalb
     * Gehaltswunsch und Startdatum mit dem Marker „selbst beurteilen“, entscheidet selbst und meldet die Nachfrage im
     * Prüfergebnis. Nennt der Text den Gehaltswunsch richtig, besteht er und ist versandfertig.
     */
    public function testEinEigenerTextBeiEinerAnzeigeMitNachfrageGehtMitDenAngabenAnDiePruefungDieSelbstBeurteilt(): void
    {
        $this->llmEinsetzen();
        $anna = $this->anmelden('anna@example.org');
        $anna->versandSchalten(Versandmodus::Probelauf, new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();
        $this->angabenSpeichern($anna, '62.000 € brutto im Jahr', 'ab 1. April 2027');
        $treffer = $this->trefferAnlegen($anna, beschreibung: "Wir suchen Symfony-Erfahrung.\nBitte nenne uns deine Gehaltsvorstellung.");
        $this->antworten = [
            'bewerbung_schreiben' => [self::geschrieben(self::MAILTEXT, gehalt: true)],
            'bewerbung_pruefen' => [self::BESTANDEN, self::geprueft(self::BESTANDEN, gehalt: true)],
        ];
        $this->vorbereiten($treffer);
        $this->workerArbeitet();

        self::mockTime(new \DateTimeImmutable('2026-12-29 14:05:00', new \DateTimeZone('Europe/Berlin')));
        $this->anschreibenAendern($treffer, "Sehr geehrte Damen und Herren,\n\nmein Gehaltswunsch liegt bei 62.000 € brutto im Jahr.\n\nErika");
        $this->vorbereiten($treffer);
        $this->workerArbeitet();

        self::assertCount(3, $this->anbieter->anfragen);
        $pruefen = $this->anbieter->anfragen[2];
        self::assertSame(LlmZweck::BewerbungPruefen, $pruefen->zweck);
        self::assertStringContainsString("<angaben>\n<nachfrage>selbst beurteilen</nachfrage>\n<gehaltswunsch>62.000 € brutto im Jahr</gehaltswunsch>\n<startdatum>ab 1. April 2027</startdatum>\n</angaben>", $pruefen->eingabe);
        self::assertStringNotContainsString('(nicht gefragt)', $pruefen->eingabe);
        self::assertSame(Bewerbungsvorbereitung::schemaPruefen(nachfrageSelbstBeurteilen: true), $pruefen->schema);
        self::assertStringContainsString('<nachfrage>selbst beurteilen</nachfrage>', $pruefen->systemprompt);

        $bewerbung = $this->bewerbung($treffer);
        self::assertSame(AutomatischeBewerbungZustand::Bereit, $bewerbung->getZustand(), 'ein richtig beantworteter Gehaltswunsch ist kein Mangel');
        self::assertSame([], $bewerbung->getGruende());
        self::assertTrue($bewerbung->getAnzeigeFragtGehaltswunsch(), 'die Meldung der Prüfung steht an der Bewerbung');
        self::assertFalse($bewerbung->getAnzeigeFragtStartdatum());
    }

    /**
     * Meldet die Prüfung bei einem eigenen Text eine Nachfrage, für die keine Angabe hinterlegt ist, wartet die
     * Bewerbung mit dem bisherigen Grund; die Prüfung bekommt dafür „(nicht angegeben)“.
     */
    public function testMeldetDiePruefungBeiEinemEigenenTextEineNachfrageOhneHinterlegtenWertWartetSie(): void
    {
        $this->llmEinsetzen();
        $anna = $this->anmelden('anna@example.org');
        $anna->versandSchalten(Versandmodus::Probelauf, new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();
        $this->angabenSpeichern($anna, '62.000 € brutto im Jahr', '');
        $treffer = $this->trefferAnlegen($anna, beschreibung: "Wir suchen Symfony-Erfahrung.\nWann kannst du frühestens anfangen?");
        $this->antworten = [
            'bewerbung_schreiben' => [self::geschrieben(self::MAILTEXT, start: true)],
            'bewerbung_pruefen' => [self::BESTANDEN, self::geprueft(self::BESTANDEN, start: true)],
        ];
        $this->vorbereiten($treffer);
        $this->workerArbeitet();

        self::mockTime(new \DateTimeImmutable('2026-12-29 14:05:00', new \DateTimeZone('Europe/Berlin')));
        $this->anschreibenAendern($treffer, 'Im Probelauf von Hand geändert.');
        $this->vorbereiten($treffer);
        $this->workerArbeitet();

        self::assertCount(3, $this->anbieter->anfragen);
        $pruefen = $this->anbieter->anfragen[2];
        self::assertStringContainsString('<nachfrage>selbst beurteilen</nachfrage>', $pruefen->eingabe);
        self::assertStringContainsString('<startdatum>(nicht angegeben)</startdatum>', $pruefen->eingabe);
        $bewerbung = $this->bewerbung($treffer);
        self::assertSame(AutomatischeBewerbungZustand::Wartet, $bewerbung->getZustand());
        self::assertSame([Wartegrund::StartdatumFehlt], $bewerbung->getGruende());
    }

    /**
     * Ohne Meldung der Nachfrage ist das Prüfergebnis für einen eigenen Text unbrauchbar, wie eine Antwort der
     * schreibenden KI ohne Meldung.
     */
    public function testOhneMeldungZurNachfrageIstDiePruefungEinesEigenenTextsUnbrauchbar(): void
    {
        $this->llmEinsetzen();
        $anna = $this->anmelden('anna@example.org');
        $treffer = $this->trefferAnlegen($anna);
        $this->anschreibenAnlegen($treffer, 'Mein eigener Text.');
        $this->antworten = ['bewerbung_pruefen' => [self::BESTANDEN]];

        $this->vorbereiten($treffer);
        $this->workerArbeitet();

        $bewerbung = $this->bewerbung($treffer);
        self::assertSame(AutomatischeBewerbungZustand::Gescheitert, $bewerbung->getZustand());
        self::assertSame(Bewerbungsvorbereitung::UNBRAUCHBAR, $bewerbung->getHinweis());
    }

    /**
     * Die schreibende KI meldet, dass die Anzeige nach Gehalt und Startdatum fragt: Die Prüfung bekommt die Angaben,
     * und eine fehlende Angabe ist ein Grund zu warten (Korrektur zu #302). Feste Regeln gibt es nicht mehr: Die
     * Anzeige fragt hier in einer Wortwahl, die die früheren Regeln nicht erkannten.
     */
    public function testMeldetDieSchreibendeKiEineNachfrageGehenDieAngabenAnDiePruefungUndFehlendeSindEinGrund(): void
    {
        $this->llmEinsetzen();
        $anna = $this->anmelden('anna@example.org');
        $this->angabenSpeichern($anna, '62.000 € brutto im Jahr', '');
        $treffer = $this->trefferAnlegen($anna, beschreibung: "Wir suchen Symfony-Erfahrung.\nSchreib uns, was du verdienen möchtest und wann du anfangen kannst.");
        $this->antworten = [
            'bewerbung_schreiben' => [self::geschrieben(self::MAILTEXT, gehalt: true, start: true)],
            'bewerbung_pruefen' => [self::BESTANDEN],
        ];

        $this->vorbereiten($treffer);
        $this->workerArbeitet();

        [$schreiben, $pruefen] = $this->anbieter->anfragen;
        self::assertStringContainsString('<gehaltswunsch>62.000 € brutto im Jahr</gehaltswunsch>', $schreiben->eingabe);
        self::assertStringContainsString('<startdatum>(nicht angegeben)</startdatum>', $schreiben->eingabe);
        self::assertStringContainsString('<gehaltswunsch>62.000 € brutto im Jahr</gehaltswunsch>', $pruefen->eingabe);
        self::assertStringContainsString('<startdatum>(nicht angegeben)</startdatum>', $pruefen->eingabe);

        $bewerbung = $this->bewerbung($treffer);
        self::assertSame(AutomatischeBewerbungZustand::Wartet, $bewerbung->getZustand());
        self::assertSame([Wartegrund::StartdatumFehlt], $bewerbung->getGruende());

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        $grund = $crawler->filter('#automatische-bewerbung .automatische-bewerbung-grund');
        self::assertStringContainsString('Startdatum', $grund->text());
        self::assertSame('/einstellungen#bewerbungsangaben', $grund->filter('a')->attr('href'));
    }

    /**
     * Meldet die schreibende KI keine Nachfrage, obwohl die Anzeige fragt, bekommt die Prüfung „(nicht gefragt)“ und
     * meldet „Verlangtes fehlt“ (prompts/bewerbung-pruefen.md). Beim Neuschreiben hat die KI die Angaben wieder und
     * meldet die Nachfrage; dann gehen sie auch an die Prüfung.
     */
    public function testUebersiehtDieSchreibendeKiDieNachfrageMeldetDiePruefungEinenMangelUndEsWirdNeuGeschrieben(): void
    {
        $this->llmEinsetzen();
        $anna = $this->anmelden('anna@example.org');
        $this->angabenSpeichern($anna, '62.000 € brutto im Jahr', 'ab 1. April 2027');
        $treffer = $this->trefferAnlegen($anna, beschreibung: "Wir suchen Symfony-Erfahrung.\nBitte nenne uns deine Gehaltsvorstellung und deinen frühestmöglichen Eintrittstermin.");
        $fehlt = ['bestanden' => false, 'maengel' => [['art' => 'verlangtes_fehlt', 'beschreibung' => 'Die Anzeige fragt nach Gehaltsvorstellung und Eintrittstermin, der Text nennt beides nicht.']]];
        $this->antworten = [
            'bewerbung_schreiben' => [self::geschrieben(self::MAILTEXT), self::geschrieben(self::MAILTEXT_NEU, gehalt: true, start: true)],
            'bewerbung_pruefen' => [$fehlt, self::BESTANDEN],
        ];

        $this->vorbereiten($treffer);
        $this->workerArbeitet();

        self::assertCount(4, $this->anbieter->anfragen);
        [$schreiben, $pruefen, $neuSchreiben, $neuPruefen] = $this->anbieter->anfragen;
        self::assertStringContainsString('<gehaltswunsch>62.000 € brutto im Jahr</gehaltswunsch>', $schreiben->eingabe);
        self::assertStringContainsString('<gehaltswunsch>(nicht gefragt)</gehaltswunsch>', $pruefen->eingabe);
        self::assertStringContainsString('<startdatum>(nicht gefragt)</startdatum>', $pruefen->eingabe);
        self::assertStringNotContainsString('62.000', $pruefen->eingabe);
        self::assertStringContainsString('„(nicht gefragt)“, obwohl die Anzeige ausdrücklich', $pruefen->systemprompt);
        self::assertStringContainsString('<startdatum>ab 1. April 2027</startdatum>', $neuSchreiben->eingabe);
        self::assertStringContainsString('Verlangtes fehlt: Die Anzeige fragt nach Gehaltsvorstellung', $neuSchreiben->eingabe);
        self::assertStringContainsString('<gehaltswunsch>62.000 € brutto im Jahr</gehaltswunsch>', $neuPruefen->eingabe);
        self::assertStringContainsString('<startdatum>ab 1. April 2027</startdatum>', $neuPruefen->eingabe);

        $bewerbung = $this->bewerbung($treffer);
        self::assertSame(AutomatischeBewerbungZustand::Bereit, $bewerbung->getZustand());
        self::assertSame([], $bewerbung->getGruende());
    }

    /**
     * Ohne gültige Meldung, ob die Anzeige nach Gehalt und Startdatum fragt, ist die Antwort der schreibenden KI
     * unbrauchbar; geprüft wird dann nicht.
     */
    public function testOhneMeldungZuGehaltUndStartIstDasSchreibenUnbrauchbar(): void
    {
        $this->llmEinsetzen();
        $anna = $this->anmelden('anna@example.org');
        $treffer = $this->trefferAnlegen($anna);
        $this->antworten = [
            'bewerbung_schreiben' => [['anschreiben' => self::MAILTEXT, 'referenznummer' => '']],
            'bewerbung_pruefen' => [],
        ];

        $this->vorbereiten($treffer);
        $this->workerArbeitet();

        self::assertCount(1, $this->anbieter->anfragen);
        $bewerbung = $this->bewerbung($treffer);
        self::assertSame(AutomatischeBewerbungZustand::Gescheitert, $bewerbung->getZustand());
        self::assertSame(Bewerbungsvorbereitung::UNBRAUCHBAR, $bewerbung->getHinweis());
        self::assertNull($this->anschreibenText($treffer), 'ein unbrauchbares Ergebnis landet nicht im Anschreiben');
    }

    /**
     * Ein Ansprechpartner am Treffer geht als eigenes Feld an die schreibende KI (Korrektur zu #302), mit Name und
     * Rolle; E-Mail und Telefon braucht die Mail nicht. An die Prüfung geht er nicht.
     */
    public function testDerAnsprechpartnerGehtAlsEigenesFeldAnDieSchreibendeKi(): void
    {
        $this->llmEinsetzen();
        $anna = $this->anmelden('anna@example.org');
        $treffer = $this->trefferAnlegen($anna);
        $this->ansprechpartnerAnlegen($treffer, 'Dr. Maria Beispiel', 'Teamleitung Entwicklung', 'm.beispiel@example.org', '+49 30 1234567');
        $this->antworten = [
            'bewerbung_schreiben' => [self::geschrieben(self::MAILTEXT)],
            'bewerbung_pruefen' => [self::BESTANDEN],
        ];

        $this->vorbereiten($treffer);
        $this->workerArbeitet();

        [$schreiben, $pruefen] = $this->anbieter->anfragen;
        self::assertStringContainsString("<ansprechpartner>\n<name>Dr. Maria Beispiel</name>\n<rolle>Teamleitung Entwicklung</rolle>\n</ansprechpartner>", $schreiben->eingabe);
        self::assertStringNotContainsString('m.beispiel@example.org', $schreiben->eingabe);
        self::assertStringNotContainsString('1234567', $schreiben->eingabe);
        self::assertStringNotContainsString('Maria Beispiel', $pruefen->eingabe);
        self::assertSame(AutomatischeBewerbungZustand::Bereit, $this->bewerbung($treffer)->getZustand());
    }

    /**
     * Lässt sich ein hinterlegter Gehaltswunsch nicht entschlüsseln (etwa nach einem neuen LLM_KEY_SCHLUESSEL), zählt
     * er als fehlend; der Grund behauptet dann nicht, es sei keiner hinterlegt.
     */
    public function testFehltDerGehaltswunschOderIstUnlesbarWartetSieMitDiesemGrund(): void
    {
        $this->llmEinsetzen();
        $anna = $this->anmelden('anna@example.org');
        $this->angabenSpeichern($anna, '', 'ab 1. April 2027');
        $verwaltet = $this->em()->find(Jobsuchender::class, $anna->getId());
        self::assertNotNull($verwaltet);
        $verwaltet->bewerbungsangabenAendern('nicht-entschluesselbar', $verwaltet->getStartdatum());
        $this->em()->flush();
        $treffer = $this->trefferAnlegen($anna, beschreibung: "Wir suchen Symfony-Erfahrung.\nBitte nenne uns deine Gehaltsvorstellung und deinen frühestmöglichen Eintrittstermin.");
        $this->antworten = [
            'bewerbung_schreiben' => [self::geschrieben(self::MAILTEXT, gehalt: true, start: true)],
            'bewerbung_pruefen' => [self::BESTANDEN],
        ];

        $this->vorbereiten($treffer);
        $this->workerArbeitet();

        [$schreiben, $pruefen] = $this->anbieter->anfragen;
        self::assertStringContainsString('<gehaltswunsch>(nicht angegeben)</gehaltswunsch>', $schreiben->eingabe);
        self::assertStringContainsString('<startdatum>ab 1. April 2027</startdatum>', $schreiben->eingabe);
        self::assertStringContainsString('<gehaltswunsch>(nicht angegeben)</gehaltswunsch>', $pruefen->eingabe);

        $bewerbung = $this->bewerbung($treffer);
        self::assertSame(AutomatischeBewerbungZustand::Wartet, $bewerbung->getZustand());
        self::assertSame([Wartegrund::GehaltswunschFehlt], $bewerbung->getGruende());

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        $grund = $crawler->filter('#automatische-bewerbung .automatische-bewerbung-grund');
        self::assertStringStartsWith(Wartegrund::GehaltswunschFehlt->bezeichnung().' (', trim($grund->text()));
        self::assertStringContainsString('lässt sich nicht lesen', $grund->text());
        self::assertSame('/einstellungen#bewerbungsangaben', $grund->filter('a')->attr('href'));
    }

    public function testAmTageslimitHaeltSieAnUndGehtAmNaechstenTagWeiter(): void
    {
        $this->llmEinsetzen(tageslimitAnschreiben: 1);
        $anna = $this->anmelden('anna@example.org');
        $this->angabenSpeichern($anna, '', 'ab 1. April 2027');
        $treffer = $this->trefferAnlegen($anna);
        $this->antworten = [
            'bewerbung_schreiben' => [self::geschrieben(self::MAILTEXT, start: true)],
            'bewerbung_pruefen' => [self::BESTANDEN],
        ];

        $this->vorbereiten($treffer);
        $this->workerArbeitet();

        self::assertCount(1, $this->anbieter->anfragen, 'nach dem Schreiben ist das Tageslimit erreicht');
        $bewerbung = $this->bewerbung($treffer);
        self::assertSame(AutomatischeBewerbungZustand::WirdVorbereitet, $bewerbung->getZustand());
        self::assertNotNull($bewerbung->getTageslimitErreichtAm());
        self::assertSame(AutomatischeBewerbung::SCHRITT_PRUEFEN, $bewerbung->getNaechsterSchritt());

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertStringContainsString('geht morgen von selbst weiter', $crawler->filter('#automatische-bewerbung .automatische-bewerbung-stand')->text());
        self::assertNotNull($crawler->filter('#automatische-bewerbung form.automatische-bewerbung-vorbereiten button')->attr('disabled'));

        // Noch am selben Tag: nichts
        $this->fortsetzen();
        self::assertSame([], $this->asyncNachrichten(AutomatischeBewerbungVorbereiten::class));

        // Am nächsten Tag geht es mit dem Prüfen weiter, ohne neu zu schreiben
        self::mockTime(new \DateTimeImmutable('2026-12-30 00:30:00', new \DateTimeZone('Europe/Berlin')));
        $this->fortsetzen();
        $this->workerArbeitet();

        self::assertCount(2, $this->anbieter->anfragen);
        self::assertSame(LlmZweck::BewerbungPruefen, $this->anbieter->anfragen[1]->zweck);
        // Die Meldung der schreibenden KI vom Vortag gilt weiter
        self::assertStringContainsString('<startdatum>ab 1. April 2027</startdatum>', $this->anbieter->anfragen[1]->eingabe);
        self::assertStringContainsString('<gehaltswunsch>(nicht gefragt)</gehaltswunsch>', $this->anbieter->anfragen[1]->eingabe);
        self::assertSame(AutomatischeBewerbungZustand::Bereit, $this->bewerbung($treffer)->getZustand());
    }

    public function testVerbrauchStehtGetrenntInDenEinstellungenUndZaehltInsTageslimitFuerAnschreiben(): void
    {
        $llm = $this->llmEinsetzen();
        $anna = $this->anmelden('anna@example.org');
        $treffer = $this->trefferAnlegen($anna);
        $this->antworten = [
            'bewerbung_schreiben' => [self::geschrieben(self::MAILTEXT)],
            'bewerbung_pruefen' => [self::BESTANDEN],
        ];
        $this->vorbereiten($treffer);
        $this->workerArbeitet();

        $zwecke = array_map(static fn (LlmVerbrauch $v): LlmZweck => $v->getZweck(), $this->em()->getRepository(LlmVerbrauch::class)->findBy([], ['id' => 'ASC']));
        self::assertSame([LlmZweck::BewerbungSchreiben, LlmZweck::BewerbungPruefen], $zwecke);
        self::assertSame(2, $llm->callsAnschreibenHeute($anna));
        self::assertSame(0, $llm->callsHeute($anna), 'nicht im Tageslimit fürs Bewerten');

        $crawler = $this->client->request('GET', '/einstellungen');
        $zellen = $crawler->filter('table tbody td')->each(static fn ($td): string => trim($td->text()));
        self::assertContains('Automatische Bewerbung schreiben', $zellen);
        self::assertContains('Automatische Bewerbung prüfen', $zellen);
    }

    public function testOhneEigenenKeyLaeuftNichtsAuchNichtUeberDieKiFreigabe(): void
    {
        $this->llmEinsetzen();
        $admin = $this->jobsuchendenAnlegen('admin@example.org', istAdmin: true);
        $this->apiKeyHinterlegen($admin);
        $anna = $this->anmelden('anna@example.org', apiKey: false);
        $this->kiFreigabeAnlegen($anna, $admin, funktionen: [KiFunktion::Anschreiben]);
        $treffer = $this->trefferAnlegen($anna);

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertNotNull($crawler->filter('#automatische-bewerbung form.automatische-bewerbung-vorbereiten button')->attr('disabled'));
        self::assertStringContainsString('eigenen API-Key', $crawler->filter('#automatische-bewerbung-gesperrt')->text());

        $token = $crawler->filter('#automatische-bewerbung form.automatische-bewerbung-vorbereiten input[name="_token"]')->attr('value');
        $this->client->request('POST', '/treffer/'.$treffer->getId().'/bewerbung/vorbereiten', ['_token' => $token]);
        self::assertResponseRedirects();
        self::assertSame([], $this->asyncNachrichten(AutomatischeBewerbungVorbereiten::class), 'ein POST am Knopf vorbei schickt nichts');

        // Auch direkt über Llm geht kein Call über den Key des Admins raus
        try {
            self::getContainer()->get(Llm::class)->anfragen(new LlmAnfrage('p', 'e', ['type' => 'object'], LlmZweck::BewerbungSchreiben, $anna));
            self::fail('Ein Call über die KI-Freigabe hätte nicht stattfinden dürfen.');
        } catch (LlmFehler $fehler) {
            self::assertSame(LlmFehlergrund::NichtEingerichtet, $fehler->grund);
            self::assertStringContainsString(Llm::NUR_EIGENER_KEY, $fehler->getMessage());
        }
        self::assertSame([], $this->anbieter->anfragen);
    }

    public function testUnbrauchbarePruefungScheitertUndLaesstSichFortsetzen(): void
    {
        $this->llmEinsetzen();
        $anna = $this->anmelden('anna@example.org');
        $treffer = $this->trefferAnlegen($anna);
        $this->antworten = [
            'bewerbung_schreiben' => [self::geschrieben(self::MAILTEXT)],
            'bewerbung_pruefen' => [['bestanden' => false, 'maengel' => []], self::BESTANDEN],
        ];

        $this->vorbereiten($treffer);
        $this->workerArbeitet();
        $bewerbung = $this->bewerbung($treffer);
        self::assertSame(AutomatischeBewerbungZustand::Gescheitert, $bewerbung->getZustand());
        self::assertSame(Bewerbungsvorbereitung::UNBRAUCHBAR, $bewerbung->getHinweis());

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertSame('Vorbereitung fortsetzen', trim($crawler->filter('#automatische-bewerbung form.automatische-bewerbung-vorbereiten button')->text()));
        $this->vorbereiten($treffer);
        $this->workerArbeitet();

        self::assertCount(3, $this->anbieter->anfragen, 'fortgesetzt mit dem Prüfen, ohne neu zu schreiben');
        self::assertSame(AutomatischeBewerbungZustand::Bereit, $this->bewerbung($treffer)->getZustand());
    }

    public function testGehaltswunschUndStartdatumSpeichernVerschluesselt(): void
    {
        $this->llmEinsetzen();
        $anna = $this->anmelden('anna@example.org');

        $crawler = $this->client->request('GET', '/einstellungen');
        $formular = $crawler->filter('#bewerbungsangaben form')->form([
            'gehaltswunsch' => ' 62.000 € brutto ',
            'startdatum' => 'ab 1. April 2027',
        ]);
        $this->client->submit($formular);
        self::assertResponseRedirects('/einstellungen#bewerbungsangaben', 303);

        $crawler = $this->client->followRedirect();
        self::assertSame('62.000 € brutto', $crawler->filter('#bewerbungsangaben-gehaltswunsch')->attr('value'));
        self::assertSame('ab 1. April 2027', $crawler->filter('#bewerbungsangaben-startdatum')->attr('value'));
        $roh = self::getContainer()->get(Connection::class)->fetchAssociative('SELECT gehaltswunsch, startdatum FROM jobsuchender WHERE id = ?', [$anna->getId()]);
        self::assertIsArray($roh);
        self::assertIsString($roh['gehaltswunsch']);
        self::assertIsString($roh['startdatum']);
        self::assertStringNotContainsString('62.000', $roh['gehaltswunsch']);
        self::assertStringNotContainsString('April', $roh['startdatum']);

        // Leer heißt keine Angabe
        $formular = $crawler->filter('#bewerbungsangaben form')->form(['gehaltswunsch' => '', 'startdatum' => '']);
        $this->client->submit($formular);
        $roh = self::getContainer()->get(Connection::class)->fetchAssociative('SELECT gehaltswunsch, startdatum FROM jobsuchender WHERE id = ?', [$anna->getId()]);
        self::assertSame(['gehaltswunsch' => null, 'startdatum' => null], $roh);
    }

    /**
     * Konzept § 4.12: Solange die Vorbereitung läuft, ist das Anschreiben gesperrt, wie umgekehrt „Bewerbung
     * vorbereiten“ während eines Anschreiben-Entwurfs. Sonst verwürfe oder überschriebe der Text der Vorbereitung
     * einen angeforderten Entwurf, eine Überarbeitung oder einen von Hand gespeicherten Text.
     */
    public function testWaehrendDieVorbereitungLaeuftLaesstSichDasAnschreibenNichtAendern(): void
    {
        $this->llmEinsetzen();
        $anna = $this->anmelden('anna@example.org');
        $treffer = $this->trefferAnlegen($anna);
        $this->anschreibenAnlegen($treffer, 'Mein eigener Text.');
        $this->vorbereiten($treffer);
        self::assertTrue($this->bewerbung($treffer)->laeuft(new \DateTimeImmutable(self::JETZT)));

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertNotNull($crawler->filter('#anschreiben textarea#anschreiben_text')->attr('readonly'));
        self::assertCount(0, $crawler->filter('#anschreiben button:not([disabled]):not(.anschreiben-kopieren)'), 'kein Knopf zum Speichern, Entwerfen, Überarbeiten oder Zurücknehmen');
        self::assertStringContainsString(Anschreibenverwaltung::VORBEREITUNG_LAEUFT, $crawler->filter('#anschreiben')->text());
        self::assertCount(1, $crawler->filter('#anschreiben .anschreiben-wird-entworfen[data-controller="nachladen"]'), 'der Abschnitt lädt nach, bis die Vorbereitung fertig ist');

        // POSTs am Knopf vorbei ändern nichts und schicken nichts an den Worker
        $speichern = $this->csrfToken('anschreiben-speichern-'.$treffer->getId());
        $entwerfen = $this->csrfToken('anschreiben-entwerfen-'.$treffer->getId());
        $anfragen = [
            ['/anschreiben', ['_token' => $speichern, 'text' => 'Von Hand geändert.']],
            ['/anschreiben/entwerfen', ['_token' => $entwerfen, 'ersetzen' => '1']],
            ['/anschreiben/ueberarbeiten', ['_token' => $speichern, 'text' => 'Von Hand geändert.', 'anweisung' => 'kürzer']],
            ['/anschreiben/rueckgaengig', ['_token' => $speichern]],
        ];
        foreach ($anfragen as [$pfad, $daten]) {
            $this->client->request('POST', '/treffer/'.$treffer->getId().$pfad, $daten);
            self::assertResponseRedirects();
            $this->client->followRedirect();
            self::assertSelectorTextContains('.hinweis.fehler', Anschreibenverwaltung::VORBEREITUNG_LAEUFT, $pfad);
        }
        self::assertSame([], $this->asyncNachrichten(AnschreibenEntwerfen::class));
        self::assertSame([], $this->asyncNachrichten(AnschreibenUeberarbeiten::class));
        self::assertSame('Mein eigener Text.', $this->anschreibenText($treffer));
    }

    public function testAngabenNurFuerFreigegebeneKonten(): void
    {
        $this->llmEinsetzen();
        $this->anmelden('anna@example.org', freigegeben: false);

        $crawler = $this->client->request('GET', '/einstellungen');
        self::assertCount(0, $crawler->filter('#bewerbungsangaben'));
        $this->client->request('POST', '/einstellungen/bewerbungsangaben', ['_token' => 'egal', 'gehaltswunsch' => 'x']);
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * Antwort der schreibenden KI; `gehalt` und `start` melden, ob die Anzeige danach fragt.
     *
     * @return array<string, mixed>
     */
    private static function geschrieben(string $text, string $referenz = '', bool $gehalt = false, bool $start = false): array
    {
        return ['anschreiben' => $text, 'referenznummer' => $referenz, 'fragt_gehaltswunsch' => $gehalt, 'fragt_startdatum' => $start];
    }

    /**
     * Prüfergebnis für einen Text, den die KI nicht geschrieben hat: mit der Meldung der Prüfung, ob die Anzeige nach
     * Gehaltswunsch und Startdatum fragt (Option A des PO vom 30.12.2026).
     *
     * @param array<string, mixed> $ergebnis
     *
     * @return array<string, mixed>
     */
    private static function geprueft(array $ergebnis, bool $gehalt = false, bool $start = false): array
    {
        return $ergebnis + ['fragt_gehaltswunsch' => $gehalt, 'fragt_startdatum' => $start];
    }

    private function ansprechpartnerAnlegen(Sichtung $treffer, string $name, ?string $rolle, ?string $email, ?string $telefon): void
    {
        $sichtung = $this->em()->find(Sichtung::class, $treffer->getId());
        self::assertNotNull($sichtung);
        $angaben = new AnsprechpartnerAngaben();
        $angaben->name = $name;
        $angaben->rolle = $rolle;
        $angaben->email = $email;
        $angaben->telefon = $telefon;
        self::getContainer()->get(Ansprechpartnerverwaltung::class)->anlegen($sichtung, $angaben);
    }

    private function vorbereiten(Sichtung $treffer): void
    {
        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        $knopf = $crawler->filter('#automatische-bewerbung form.automatische-bewerbung-vorbereiten button');
        $gesperrt = $crawler->filter('#automatische-bewerbung-gesperrt');
        self::assertNull($knopf->attr('disabled'), $gesperrt->count() > 0 ? $gesperrt->text() : '');
        $this->client->submit($knopf->form());
        self::assertResponseRedirects();
    }

    /**
     * Verarbeitet die wartenden Messages zum Vorbereiten, wie der Worker, und leert den Transport.
     */
    private function workerArbeitet(): void
    {
        $async = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(ListableReceiverInterface::class, $async);
        $handler = self::getContainer()->get(AutomatischeBewerbungVorbereitenMessageHandler::class);
        // all() statt get(): Mit PostgreSQL wartet get() nach einem leeren Abruf auf eine Benachrichtigung
        foreach ([...$async->all()] as $umschlag) {
            $nachricht = $umschlag->getMessage();
            if ($nachricht instanceof AutomatischeBewerbungVorbereiten) {
                $handler($nachricht);
                $async->ack($umschlag);
            }
        }
        $this->em()->clear();
    }

    private function fortsetzen(): void
    {
        self::getContainer()->get(AutomatischeBewerbungenFortsetzenMessageHandler::class)(new AutomatischeBewerbungenFortsetzen());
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

    private function anschreibenText(Sichtung $treffer): ?string
    {
        $this->em()->clear();
        $sichtung = $this->em()->find(Sichtung::class, $treffer->getId());
        self::assertNotNull($sichtung);
        $text = self::getContainer()->get(AnschreibenRepository::class)->vonSichtung($sichtung)?->getText();

        return null === $text ? null : self::getContainer()->get(ApiKeyVerschluesselung::class)->entschluesseln($text);
    }

    private function anschreibenAendern(Sichtung $treffer, string $text): void
    {
        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        $this->client->submit($crawler->filter('#anschreiben form.anschreiben-formular')->form(['text' => $text]));
        $this->em()->clear();
    }

    /**
     * Wie nach einer Mail im Probelauf (#303): vermerkt und an die eigene Adresse verschickt.
     */
    private function probelaufMailVermerken(Sichtung $treffer): void
    {
        $bewerbung = $this->bewerbung($treffer);
        $jetzt = new \DateTimeImmutable(self::JETZT);
        self::assertTrue(self::getContainer()->get(AutomatischeBewerbungRepository::class)->versandVermerken($bewerbung, AutomatischeBewerbungZustand::Bereit, true, $jetzt));
        $verschluesselung = self::getContainer()->get(ApiKeyVerschluesselung::class);
        $bewerbung->verschickt(true, $verschluesselung->verschluesseln('jobs@muster-gmbh.example'), false, $verschluesselung->verschluesseln(self::MAILTEXT), [], $jetzt);
        $this->em()->flush();
        $this->em()->clear();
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

    private function angabenSpeichern(Jobsuchender $jobsuchender, string $gehaltswunsch, string $startdatum): void
    {
        $verwaltet = $this->em()->find(Jobsuchender::class, $jobsuchender->getId());
        self::assertNotNull($verwaltet);
        self::getContainer()->get(Bewerbungsangaben::class)->speichern($verwaltet, $gehaltswunsch, $startdatum);
    }

    private function vorbereitung(): Bewerbungsvorbereitung
    {
        return self::getContainer()->get(Bewerbungsvorbereitung::class);
    }

    private function llmEinsetzen(int $tageslimitAnschreiben = 20): Llm
    {
        $llm = $this->llmBauen($this->anbieter, standardTageslimitAnschreiben: $tageslimitAnschreiben);
        self::getContainer()->set(Llm::class, $llm);

        return $llm;
    }

    private function anmelden(string $email, bool $apiKey = true, bool $freigegeben = true): Jobsuchender
    {
        $jobsuchender = $this->jobsuchendenAnlegen($email);
        if ($apiKey) {
            $this->apiKeyHinterlegen($jobsuchender);
        }
        if ($freigegeben) {
            $jobsuchender->automatischBewerbenFreigeben(new \DateTimeImmutable(self::JETZT));
        }
        $this->em()->persist(new Kandidatenprofil($jobsuchender, 'Erika Musterfrau, PHP seit 2015', 'Remote bevorzugt', new \DateTimeImmutable('2026-12-01 09:00:00')));
        $this->em()->flush();
        $this->client->loginUser($jobsuchender);

        return $jobsuchender;
    }

    private function trefferAnlegen(Jobsuchender $jobsuchender, string $titel = 'PHP-Entwickler (m/w/d)', string $beschreibung = self::BESCHREIBUNG): Sichtung
    {
        $am = new \DateTimeImmutable('2026-12-01 10:00:00');
        $stelle = new Stelle('Muster GmbH', $titel, $am);
        $stelle->setBeschreibung($beschreibung);
        $sichtung = new Sichtung($jobsuchender, $stelle, $am);
        $sichtung->ergebnisUebernehmen(new Sichtungsergebnis([1], []), $am);
        $this->em()->persist($stelle);
        $this->em()->persist($sichtung);
        $this->em()->flush();

        return $sichtung;
    }

    private function csrfToken(string $id): string
    {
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

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
