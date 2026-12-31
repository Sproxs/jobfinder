<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Bewerbungsansicht;
use App\Entity\Bewerbungsstand;
use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Service\Ansprechpartner\AnsprechpartnerAngaben;
use App\Service\Ansprechpartner\Ansprechpartnerverwaltung;
use App\Service\Sichtung\Sichtungsergebnis;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\Bundle\DoctrineBundle\DataCollector\DoctrineDataCollector;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpKernel\Profiler\Profile;

/**
 * Bewerbungen als Tabelle (#329, Konzept § 4.11): Schalter „Karten“ / „Tabelle“ am Konto, alle laufenden und
 * abgeschlossenen Bewerbungen neueste zuerst mit „Beworben am“ (F2), Firma, Ansprechpartner (F6), Tätigkeit und Stand,
 * Häkchen „Abgeschlossene ausblenden“ und eine Abfrage für die Ansprechpartner aller Zeilen.
 */
final class BewerbungstabelleTest extends WebTestCase
{
    use TestzustandZuruecksetzen;
    use JobsuchendeAnlegen;
    use ClockSensitiveTrait;

    private const string JETZT = '2026-12-15 12:30:00';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        self::mockTime(new \DateTimeImmutable(self::JETZT));
    }

    public function testOhneWahlErscheinenDieKartenDieWahlGiltAuchNachNeuerAnmeldung(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->bewerbung($anna, 'PHP-Entwickler', [[Bewerbungsstand::Beworben, '2026-12-10 09:00']]);

        $crawler = $this->client->request('GET', '/bewerbungen');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('article.bewerbung'));
        self::assertCount(1, $crawler->filter('#bewerbungsfilter'));
        self::assertCount(0, $crawler->filter('#bewerbungstabelle'));
        self::assertSame('true', $crawler->filter('#ansicht-karten')->attr('aria-pressed'));
        self::assertSame('false', $crawler->filter('#ansicht-tabelle')->attr('aria-pressed'));

        $this->client->submit($crawler->filter('#ansicht-tabelle')->form());
        self::assertResponseRedirects('/bewerbungen', 303);
        $crawler = $this->client->followRedirect();
        self::assertCount(1, $crawler->filter('#bewerbungstabelle tr.bewerbungszeile'));
        self::assertCount(0, $crawler->filter('article.bewerbung'));
        self::assertCount(0, $crawler->filter('#bewerbungsfilter'));
        self::assertSame('true', $crawler->filter('#ansicht-tabelle')->attr('aria-pressed'));
        self::assertSame(Bewerbungsansicht::Tabelle, $this->neuGeladen($anna)->getBewerbungsansicht());

        // Neue Anmeldung (neue Sitzung, kein Cookie von vorher): weiter die Tabelle
        $this->client->restart();
        $this->client->request('GET', '/anmelden');
        $this->client->submitForm('Anmelden', ['email' => 'anna@example.org', 'passwort' => self::TEST_PASSWORT]);
        $crawler = $this->client->request('GET', '/bewerbungen');
        self::assertCount(1, $crawler->filter('#bewerbungstabelle tr.bewerbungszeile'));

        // Zurück auf die Karten
        $this->client->submit($crawler->filter('#ansicht-karten')->form());
        $crawler = $this->client->followRedirect();
        self::assertCount(1, $crawler->filter('article.bewerbung'));
        self::assertSame(Bewerbungsansicht::Karten, $this->neuGeladen($anna)->getBewerbungsansicht());
    }

    public function testSchalterNurMitGueltigemTokenUndBekannterAnsicht(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $token = (string) $this->client->request('GET', '/bewerbungen')->filter('#ansichtswahl input[name="_token"]')->attr('value');

        $this->client->request('POST', '/bewerbungen/ansicht', ['_token' => 'falsch', 'ansicht' => 'tabelle']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/bewerbungen/ansicht', ['_token' => $token, 'ansicht' => 'liste']);
        self::assertResponseStatusCodeSame(400);
        $this->client->request('GET', '/bewerbungen/ansicht');
        self::assertResponseStatusCodeSame(405);

        self::assertSame(Bewerbungsansicht::Karten, $this->neuGeladen($anna)->getBewerbungsansicht());
    }

    public function testAlleBewerbungenNeuesteZuerstOhneFremdeUndOhneTrefferDieNieBewerbungWaren(): void
    {
        $anna = $this->tabelleWaehlen($this->anmelden('anna@example.org'));
        $beworben = $this->bewerbung($anna, 'Beworben', [[Bewerbungsstand::Beworben, '2026-12-10 09:00']], 'Alpha AG');
        $gespraech = $this->bewerbung($anna, 'Gespräch', [[Bewerbungsstand::Beworben, '2026-12-01 09:00'], [Bewerbungsstand::Gespraech, '2026-12-12 09:00']], 'Beta GmbH');
        $angebot = $this->bewerbung($anna, 'Angebot', [[Bewerbungsstand::Angebot, '2026-12-14 09:00']], 'Gamma KG');
        $absage = $this->bewerbung($anna, 'Absage', [[Bewerbungsstand::Beworben, '2026-11-20 09:00'], [Bewerbungsstand::Absage, '2026-12-13 09:00']], 'Delta SE');
        $verworfen = $this->bewerbung($anna, 'Verworfen', [[Bewerbungsstand::Gespraech, '2026-11-25 09:00'], [Bewerbungsstand::Verworfen, '2026-12-02 09:00']], 'Epsilon AG');
        // Nie eine Bewerbung
        $this->bewerbung($anna, 'Neu', []);
        $this->bewerbung($anna, 'Interessant', [[Bewerbungsstand::Interessant, '2026-12-10 09:00']]);
        $this->bewerbung($anna, 'Verworfen aus Interessant', [[Bewerbungsstand::Interessant, '2026-12-09 09:00'], [Bewerbungsstand::Verworfen, '2026-12-10 09:00']]);
        // Fremd
        $this->bewerbung($this->jobsuchendenAnlegen('bernd@example.org'), 'Bernds Bewerbung', [[Bewerbungsstand::Beworben, '2026-12-14 10:00']]);

        $crawler = $this->client->request('GET', '/bewerbungen');

        self::assertResponseIsSuccessful();
        self::assertSame(['Beworben am', 'Firma', 'Ansprechpartner', 'Tätigkeit', 'Stand'], $crawler->filter('#bewerbungstabelle thead th .spaltenname')->each(static fn (Crawler $name): string => trim($name->text())));
        self::assertSame(['Angebot', 'Beworben', 'Gespräch', 'Verworfen', 'Absage'], $this->taetigkeiten($crawler));
        self::assertSame('5 Bewerbungen', trim($crawler->filter('#bewerbungszahl')->text()));
        self::assertSame('descending', $crawler->filter('#bewerbungstabelle thead th')->first()->attr('aria-sort'));

        $zeile = $crawler->filter('#bewerbungszeile-'.$gespraech->getId());
        self::assertSame('01.12.2026', trim($zeile->filter('.spalte-beworben')->text()));
        self::assertSame('2026-12-01 09:00:00', $zeile->filter('.spalte-beworben')->attr('data-wert'));
        self::assertSame('Beta GmbH', trim($zeile->filter('.spalte-firma')->text()));
        self::assertSame('/treffer/'.$gespraech->getId(), $zeile->filter('.spalte-taetigkeit a')->attr('href'));
        self::assertSame('Gespräch', trim($zeile->filter('.spalte-stand .bewerbung-stand')->text()));
        self::assertSame('Stand', $zeile->filter('.spalte-stand')->attr('data-spalte'));
        self::assertSame('Absage', trim($crawler->filter('#bewerbungszeile-'.$absage->getId().' .bewerbung-stand')->text()));
        self::assertSame('20.11.2026', trim($crawler->filter('#bewerbungszeile-'.$absage->getId().' .spalte-beworben')->text()));
        self::assertSame('1', $crawler->filter('#bewerbungszeile-'.$verworfen->getId())->attr('data-abgeschlossen'));
        self::assertSame('0', $crawler->filter('#bewerbungszeile-'.$angebot->getId())->attr('data-abgeschlossen'));
        self::assertSame('beta gmbh gespräch', $zeile->attr('data-suche'));
        // Ohne JavaScript ist jede Zeile sichtbar, Suchfeld und Sortierauswahl sind verborgen
        self::assertCount(0, $crawler->filter('#bewerbungstabelle tr.bewerbungszeile[hidden]'));
        self::assertNotNull($crawler->filter('#bewerbungssuche')->closest('[hidden]'));
        self::assertNotNull($crawler->filter('#bewerbungssortierung')->closest('[hidden]'));
        self::assertCount(5, $crawler->filter('#bewerbungstabelle thead th .sortierknopf[hidden]'));
        self::assertCount(0, $crawler->filter('#bewerbungstabelle thead th .spaltenname[hidden]'));
        self::assertNotNull($crawler->filter('#bewerbungen-kein-fund')->attr('hidden'));
        self::assertCount(1, $crawler->filter('#bewerbungszeile-'.$beworben->getId()));
    }

    public function testFunkstilleStehtAlsEtikettBeimStand(): void
    {
        $anna = $this->tabelleWaehlen($this->anmelden('anna@example.org'));
        $still = $this->bewerbung($anna, 'Lange still', [[Bewerbungsstand::Beworben, '2026-11-20 09:00']]);
        $frisch = $this->bewerbung($anna, 'Frisch', [[Bewerbungsstand::Beworben, '2026-12-14 09:00']]);

        $crawler = $this->client->request('GET', '/bewerbungen');

        self::assertSame('Funkstille', trim($crawler->filter('#bewerbungszeile-'.$still->getId().' .spalte-stand .bewerbung-funkstille')->text()));
        self::assertCount(0, $crawler->filter('#bewerbungszeile-'.$frisch->getId().' .bewerbung-funkstille'));
    }

    public function testBeworbenAmNachDemVerlauf(): void
    {
        $anna = $this->tabelleWaehlen($this->anmelden('anna@example.org'));
        $direkt = $this->bewerbung($anna, 'Direkt', [[Bewerbungsstand::Beworben, '2026-12-01 09:00']]);
        $versehentlich = $this->bewerbung($anna, 'Versehentlich', [
            [Bewerbungsstand::Beworben, '2026-11-02 09:00'],
            [Bewerbungsstand::Neu, '2026-11-02 09:01'],
            [Bewerbungsstand::Beworben, '2026-12-03 10:00'],
        ]);
        $hinUndHer = $this->bewerbung($anna, 'Hin und her', [
            [Bewerbungsstand::Beworben, '2026-12-02 09:00'],
            [Bewerbungsstand::Gespraech, '2026-12-05 09:00'],
            [Bewerbungsstand::Beworben, '2026-12-08 09:00'],
        ]);
        $direktGespraech = $this->bewerbung($anna, 'Direkt Gespräch', [[Bewerbungsstand::Gespraech, '2026-12-04 09:00']]);
        $absage = $this->bewerbung($anna, 'Absage', [[Bewerbungsstand::Beworben, '2026-11-28 09:00'], [Bewerbungsstand::Absage, '2026-12-10 09:00']]);

        $crawler = $this->client->request('GET', '/bewerbungen');

        $erwartet = [
            [$versehentlich, '03.12.2026'],
            [$direktGespraech, '04.12.2026'],
            [$hinUndHer, '02.12.2026'],
            [$direkt, '01.12.2026'],
            [$absage, '28.11.2026'],
        ];
        foreach ($erwartet as [$sichtung, $datum]) {
            self::assertSame($datum, trim($crawler->filter('#bewerbungszeile-'.$sichtung->getId().' .spalte-beworben')->text()), (string) $sichtung->getStelle()->getTitel());
        }
        self::assertSame(['Direkt Gespräch', 'Versehentlich', 'Hin und her', 'Direkt', 'Absage'], $this->taetigkeiten($crawler));
    }

    public function testBeiGleichemBeworbenAmStehtDerZuletztAngelegteTrefferZuerst(): void
    {
        $anna = $this->tabelleWaehlen($this->anmelden('anna@example.org'));
        $this->bewerbung($anna, 'Erster', [[Bewerbungsstand::Beworben, '2026-12-05 09:00']]);
        $this->bewerbung($anna, 'Zweiter', [[Bewerbungsstand::Beworben, '2026-12-05 09:00']]);
        $this->bewerbung($anna, 'Früher', [[Bewerbungsstand::Beworben, '2026-12-04 09:00']]);
        $this->bewerbung($anna, 'Dritter', [[Bewerbungsstand::Beworben, '2026-12-05 09:00']]);

        $crawler = $this->client->request('GET', '/bewerbungen');

        self::assertSame(['Dritter', 'Zweiter', 'Erster', 'Früher'], $this->taetigkeiten($crawler));
    }

    public function testHaekchenBlendetAbgeschlosseneAus(): void
    {
        $anna = $this->tabelleWaehlen($this->anmelden('anna@example.org'));
        $laufend = $this->bewerbung($anna, 'Laufend', [[Bewerbungsstand::Beworben, '2026-12-10 09:00']]);
        $absage = $this->bewerbung($anna, 'Absage', [[Bewerbungsstand::Beworben, '2026-12-01 09:00'], [Bewerbungsstand::Absage, '2026-12-05 09:00']]);
        $verworfen = $this->bewerbung($anna, 'Verworfen', [[Bewerbungsstand::Angebot, '2026-12-02 09:00'], [Bewerbungsstand::Verworfen, '2026-12-06 09:00']]);

        $crawler = $this->client->request('GET', '/bewerbungen');
        self::assertNull($crawler->filter('#filter-ohne-abgeschlossene')->attr('checked'));
        self::assertSame(['Laufend', 'Verworfen', 'Absage'], $this->taetigkeiten($crawler, nurSichtbare: true));

        $crawler = $this->client->submit($crawler->filter('#tabellenfilter')->form(['ohne_abgeschlossene' => '1']));

        self::assertResponseIsSuccessful();
        self::assertSame('/bewerbungen?ohne_abgeschlossene=1', $this->client->getRequest()->getRequestUri());
        self::assertNotNull($crawler->filter('#filter-ohne-abgeschlossene')->attr('checked'));
        self::assertSame(['Laufend'], $this->taetigkeiten($crawler, nurSichtbare: true));
        self::assertNotNull($crawler->filter('#bewerbungszeile-'.$absage->getId())->attr('hidden'));
        self::assertNotNull($crawler->filter('#bewerbungszeile-'.$verworfen->getId())->attr('hidden'));
        self::assertNull($crawler->filter('#bewerbungszeile-'.$laufend->getId())->attr('hidden'));
        self::assertSame('1 Bewerbung', trim($crawler->filter('#bewerbungszahl')->text()));
    }

    public function testNurAbgeschlosseneUndHaekchenGesetztZeigtDenHinweis(): void
    {
        $anna = $this->tabelleWaehlen($this->anmelden('anna@example.org'));
        $this->bewerbung($anna, 'Absage', [[Bewerbungsstand::Beworben, '2026-12-01 09:00'], [Bewerbungsstand::Absage, '2026-12-05 09:00']]);

        $crawler = $this->client->request('GET', '/bewerbungen?ohne_abgeschlossene=1');

        self::assertNull($crawler->filter('#bewerbungen-kein-fund')->attr('hidden'));
        self::assertSame('0 Bewerbungen', trim($crawler->filter('#bewerbungszahl')->text()));
    }

    public function testOhneBewerbungenEinHinweis(): void
    {
        $this->tabelleWaehlen($this->anmelden('anna@example.org'));

        $crawler = $this->client->request('GET', '/bewerbungen');

        self::assertStringStartsWith('Noch keine Bewerbungen.', trim($crawler->filter('#bewerbungen-leer')->text()));
        self::assertCount(0, $crawler->filter('#bewerbungstabelle table'));
    }

    public function testAnsprechpartnerDerErsteUndDieZahlDerWeiterenEintragenUndNichtLesbar(): void
    {
        $anna = $this->tabelleWaehlen($this->anmelden('anna@example.org'));
        $zwei = $this->bewerbung($anna, 'Zwei Ansprechpartner', [[Bewerbungsstand::Beworben, '2026-12-10 09:00']]);
        $this->ansprechpartnerAnlegen($zwei, 'Erika Muster');
        $this->ansprechpartnerAnlegen($zwei, 'Max Beispiel');
        $einer = $this->bewerbung($anna, 'Einer', [[Bewerbungsstand::Beworben, '2026-12-09 09:00']]);
        $this->ansprechpartnerAnlegen($einer, 'Lena Probe');
        $keiner = $this->bewerbung($anna, 'Keiner', [[Bewerbungsstand::Beworben, '2026-12-08 09:00']]);
        $kaputt = $this->bewerbung($anna, 'Kaputt', [[Bewerbungsstand::Beworben, '2026-12-07 09:00']]);
        $nichtLesbar = $this->ansprechpartnerAnlegen($kaputt, 'Wird unlesbar');
        $this->db()->executeStatement("UPDATE ansprechpartner SET name = 'kaputt' WHERE id = ?", [$nichtLesbar]);
        $this->em()->clear();

        $crawler = $this->client->request('GET', '/bewerbungen');

        self::assertResponseIsSuccessful();
        $zelle = $crawler->filter('#bewerbungszeile-'.$zwei->getId().' .spalte-ansprechpartner');
        self::assertSame('Erika Muster +1', trim($zelle->text()));
        self::assertSame('Erika Muster', $zelle->attr('data-wert'));
        self::assertSame('/treffer/'.$zwei->getId().'#ansprechpartner', $zelle->filter('a.ansprechpartner-weitere')->attr('href'));
        self::assertSame('beispiel gmbh zwei ansprechpartner erika muster max beispiel', $crawler->filter('#bewerbungszeile-'.$zwei->getId())->attr('data-suche'));
        self::assertSame('Lena Probe', trim($crawler->filter('#bewerbungszeile-'.$einer->getId().' .spalte-ansprechpartner')->text()));
        $eintragen = $crawler->filter('#bewerbungszeile-'.$keiner->getId().' .spalte-ansprechpartner a.ansprechpartner-eintragen');
        self::assertSame('eintragen', trim($eintragen->text()));
        self::assertSame('/treffer/'.$keiner->getId().'#ansprechpartner', $eintragen->attr('href'));
        self::assertSame('nicht lesbar', trim($crawler->filter('#bewerbungszeile-'.$kaputt->getId().' .spalte-ansprechpartner')->text()));
        self::assertSame('beispiel gmbh kaputt', $crawler->filter('#bewerbungszeile-'.$kaputt->getId())->attr('data-suche'));
    }

    public function testDieAnsprechpartnerAllerZeilenKommenMitEinerAbfrage(): void
    {
        $anna = $this->tabelleWaehlen($this->anmelden('anna@example.org'));
        foreach (['A', 'B', 'C', 'D'] as $i => $titel) {
            $sichtung = $this->bewerbung($anna, $titel, [[Bewerbungsstand::Beworben, \sprintf('2026-12-%02d 09:00', $i + 1)]]);
            $this->ansprechpartnerAnlegen($sichtung, 'Person '.$titel);
            $this->ansprechpartnerAnlegen($sichtung, 'Zweite Person '.$titel);
        }
        $this->em()->clear();

        $this->client->enableProfiler();
        $crawler = $this->client->request('GET', '/bewerbungen');

        self::assertCount(4, $crawler->filter('#bewerbungstabelle tr.bewerbungszeile'));
        $profil = $this->client->getProfile();
        self::assertInstanceOf(Profile::class, $profil);
        $db = $profil->getCollector('db');
        self::assertInstanceOf(DoctrineDataCollector::class, $db);
        $abfragen = [];
        /** @var array<string, list<array{sql: string}>> $nachVerbindung */
        $nachVerbindung = $db->getQueries();
        foreach ($nachVerbindung as $verbindung) {
            foreach ($verbindung as $abfrage) {
                $abfragen[] = $abfrage['sql'];
            }
        }
        // Abfragen, deren Haupttabelle die genannte ist (nicht Unterabfragen wie EXISTS auf stand_verlauf)
        $auf = static fn (string $tabelle): array => array_filter($abfragen, static fn (string $sql): bool => 1 === preg_match('/^SELECT [^()]* FROM '.$tabelle.' /', $sql));
        $ansprechpartner = $auf('ansprechpartner');
        $verlauf = $auf('stand_verlauf');
        $termine = $auf('termin');
        self::assertCount(1, $ansprechpartner, implode("\n", $abfragen));
        self::assertCount(1, $verlauf, implode("\n", $abfragen));
        // Termine: einmal für die Zeilen (Funkstille), einmal für „Nächste Termine“
        self::assertCount(2, $termine, implode("\n", $abfragen));
    }

    /**
     * @return list<string>
     */
    private function taetigkeiten(Crawler $crawler, bool $nurSichtbare = false): array
    {
        $titel = $crawler->filter('#bewerbungstabelle tr.bewerbungszeile')->each(
            static fn (Crawler $zeile): ?string => $nurSichtbare && null !== $zeile->attr('hidden') ? null : trim($zeile->filter('.spalte-taetigkeit')->text()),
        );

        return array_values(array_filter($titel, static fn (?string $t): bool => null !== $t));
    }

    private function anmelden(string $email): Jobsuchender
    {
        $jobsuchender = $this->jobsuchendenAnlegen($email);
        $this->client->disableReboot();
        $this->client->loginUser($jobsuchender);

        return $jobsuchender;
    }

    private function tabelleWaehlen(Jobsuchender $jobsuchender): Jobsuchender
    {
        $jobsuchender->bewerbungsansichtWaehlen(Bewerbungsansicht::Tabelle);
        $this->em()->flush();

        return $jobsuchender;
    }

    /**
     * Ein Treffer, der am 1.11.2026 zum Treffer wurde und dann die Stände zu den angegebenen Zeitpunkten durchläuft.
     *
     * @param list<array{Bewerbungsstand, string}> $wechsel
     */
    private function bewerbung(Jobsuchender $jobsuchender, string $titel, array $wechsel, string $firma = 'Beispiel GmbH'): Sichtung
    {
        $am = new \DateTimeImmutable('2026-11-01 08:00:00');
        $stelle = new Stelle($firma, $titel, $am);
        $sichtung = new Sichtung($jobsuchender, $stelle, $am);
        $sichtung->ergebnisUebernehmen(new Sichtungsergebnis([1], []), $am);
        foreach ($wechsel as [$stand, $zeitpunkt]) {
            $sichtung->standWechseln($stand, new \DateTimeImmutable($zeitpunkt));
        }
        $this->em()->persist($stelle);
        $this->em()->persist($sichtung);
        $this->em()->flush();

        return $sichtung;
    }

    private function ansprechpartnerAnlegen(Sichtung $sichtung, string $name): int
    {
        $angaben = new AnsprechpartnerAngaben();
        $angaben->name = $name;

        return (int) self::getContainer()->get(Ansprechpartnerverwaltung::class)->anlegen($sichtung, $angaben)->getId();
    }

    private function neuGeladen(Jobsuchender $jobsuchender): Jobsuchender
    {
        $this->em()->clear();
        $geladen = $this->em()->find(Jobsuchender::class, $jobsuchender->getId());
        self::assertNotNull($geladen);

        return $geladen;
    }

    private function db(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
