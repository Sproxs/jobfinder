<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\AboSchluessel;
use App\Entity\AnschreibenUeber;
use App\Entity\Ansprechpartner;
use App\Entity\Anzeige;
use App\Entity\Bewerbungsstand;
use App\Entity\Bewertung;
use App\Entity\Jobsuchender;
use App\Entity\LlmVerbrauch;
use App\Entity\LlmZweck;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Service\Ansprechpartner\AnsprechpartnerAngaben;
use App\Service\Ansprechpartner\Ansprechpartnerlauf;
use App\Service\Ansprechpartner\Ansprechpartnerverwaltung;
use App\Service\Bewerbungsadresse\Adressauswahl;
use App\Service\Bewerbungsadresse\Bewerbungsadressen;
use App\Service\Bewerbungsadresse\OffeneAdressauswahlen;
use App\Service\Bewerbungsadresse\Textlesestand;
use App\Service\Bewerbungsadresse\Textlesung;
use App\Service\Bewerbungsadresse\Textlesungen;
use App\Service\Bewerbungsadresse\Textlesungsablage;
use App\Service\Bewertung\Bewertungsantwort;
use App\Service\Llm\Llm;
use App\Service\Sichtung\Sichtungsergebnis;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\LlmAnbieterAttrappe;
use App\Tests\LlmBauen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Die KI liest den Ansprechpartner aus der Anzeige (#331, Konzept § 4.11, F9 bis F13): Dieselbe Antwort wie beim Lesen
 * des Anzeigentexts (#326) nennt bis zu 3 Personen; sie werden Ansprechpartner der betroffenen Treffer freigegebener
 * Konten, gekennzeichnet mit „aus der Anzeige“, nur wenn der Treffer noch keinen hat, und nie wieder, wenn sie einmal
 * berücksichtigt sind. Die Adresse der festen Regeln bleibt. LLM ist eine Attrappe, ohne Netz.
 */
final class AnsprechpartnerAusAnzeigeTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use JobsuchendeAnlegen;
    use LlmBauen;
    use TestzustandZuruecksetzen;

    private const string JETZT = '2026-12-31 10:00:00';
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
        [$treffer] = $this->treffer($anna);

        self::assertSame(Textlesestand::KeineAdresse, $this->lesen($treffer));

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

    public function testFuerBewerbungenAuchAbgeschlosseneNichtMehrAusgeschriebeneUndUnterDemMindestScore(): void
    {
        $anna = $this->anmelden('anna@example.org');
        [$abgeschlossen, $anzeige] = $this->treffer($anna, 'Absage GmbH', stand: Bewerbungsstand::Beworben, score: 40);
        $this->standWechseln($abgeschlossen, Bewerbungsstand::Absage);
        $this->ausschreibungBeenden($anzeige);
        [$laufend] = $this->treffer($anna, 'Laufend GmbH', stand: Bewerbungsstand::Gespraech, score: 10);
        [$nichtPassend] = $this->treffer($anna, 'Neu GmbH', stand: Bewerbungsstand::Neu, score: 40);
        [$passendNichtAusgeschrieben, $alt] = $this->treffer($anna, 'Alt GmbH', score: 90);
        $this->ausschreibungBeenden($alt);
        [$ohneText] = $this->treffer($anna, 'Leer GmbH', text: '', stand: Bewerbungsstand::Beworben);

        $this->laufen();

        self::assertCount(2, $this->anbieter->anfragen, 'nur die beiden Bewerbungen');
        self::assertCount(2, $this->ansprechpartner($abgeschlossen));
        self::assertCount(2, $this->ansprechpartner($laufend));
        self::assertSame([], $this->ansprechpartner($nichtPassend), 'unter dem Mindest-Score und keine Bewerbung');
        self::assertSame([], $this->ansprechpartner($passendNichtAusgeschrieben), 'ein passender Treffer nur, solange ausgeschrieben (E3)');
        self::assertSame([], $this->ansprechpartner($ohneText), 'ohne Beschreibung übersprungen');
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

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
