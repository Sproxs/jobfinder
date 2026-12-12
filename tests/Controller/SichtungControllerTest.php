<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Anzeige;
use App\Entity\Bewerbungsstand;
use App\Entity\Bewertung;
use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Entity\StandVerlauf;
use App\Entity\Stelle;
use App\Entity\Suchprofil;
use App\Message\TrefferBewerten;
use App\Service\Bewertung\Bewertungsantwort;
use App\Service\Sichtung\Sichten;
use App\Service\Sichtung\Sichtungsergebnis;
use App\Service\Suchprofil\SuchprofilAngaben;
use App\Tests\AsyncNachrichten;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Sichtungen (Konzept § 4.7 Punkt 3): gescheiterte Sichtungen noch ausgeschriebener Stellen mit ihren
 * Filtergründen und der Aktion „trotzdem aufnehmen“ (Konzept § 4.5).
 */
final class SichtungControllerTest extends WebTestCase
{
    use AsyncNachrichten;
    use TestzustandZuruecksetzen;
    use JobsuchendeAnlegen;

    private const string TAG1 = '2026-11-27 09:00:00';
    private const string TAG2 = '2026-11-28 09:00:00';
    private const string TAG3 = '2026-11-29 09:00:00';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    public function testOhneAnmeldungGehtEsZurAnmeldung(): void
    {
        $this->client->request('GET', '/sichtungen');

        self::assertResponseRedirects('/anmelden');
    }

    public function testLinkInDerNavigation(): void
    {
        $this->anmelden('anna@example.org');

        $crawler = $this->client->request('GET', '/');

        $link = $crawler->filter('nav.navigation a:contains("Sichtungen")');
        self::assertCount(1, $link);
        self::assertSame('/sichtungen', $link->attr('href'));
    }

    public function testOhneGescheiterteSichtungenEinHinweis(): void
    {
        $this->anmelden('anna@example.org');

        $this->client->request('GET', '/sichtungen');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Sichtungen');
        self::assertSelectorExists('#keine-sichtungen');
    }

    public function testZeigtTitelFirmaLinkUndFiltergruendeProSuchprofil(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $stelle = $this->stelleAnlegen('Java-Entwickler (m/w/d)', 'Beispiel GmbH');
        $this->anzeigeAnlegen($stelle, 'ba', '10001-1', 'https://www.arbeitsagentur.de/jobsuche/jobdetail/10001-1');
        $sichtung = $this->gescheitertAnlegen($anna, $stelle, [
            ['suchprofil_id' => 11, 'suchprofil' => 'PHP', 'gruende' => ['Kein Keyword in Titel oder Beschreibung']],
            ['suchprofil_id' => 12, 'suchprofil' => 'Java vor Ort', 'gruende' => ['Außerhalb des Umkreises (59 km > 30 km)', 'Gehalt unter dem Minimum']],
        ]);

        $crawler = $this->client->request('GET', '/sichtungen');

        self::assertResponseIsSuccessful();
        $eintrag = $crawler->filter('#sichtung-'.$sichtung->getId());
        self::assertCount(1, $eintrag);
        self::assertSame('Java-Entwickler (m/w/d)', trim($eintrag->filter('.sichtung-titel')->text()));
        self::assertSame('Beispiel GmbH', trim($eintrag->filter('.sichtung-firma')->text()));
        $link = $eintrag->filter('.sichtung-quellen a');
        self::assertSame('BA', trim($link->text()));
        self::assertSame('https://www.arbeitsagentur.de/jobsuche/jobdetail/10001-1', $link->attr('href'));
        self::assertSame(
            [
                ['PHP', 'Kein Keyword in Titel oder Beschreibung'],
                ['Java vor Ort', 'Außerhalb des Umkreises (59 km > 30 km) · Gehalt unter dem Minimum'],
            ],
            $eintrag->filter('.sichtung-filtergruende li')->each(static fn (Crawler $li): array => [
                trim($li->filter('.sichtung-suchprofil')->text()),
                trim($li->filter('.sichtung-gruende')->text()),
            ]),
        );
    }

    public function testNeuesteStellenZuerst(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->gescheitertAnlegen($anna, $this->stelleAnlegen('Mittlere', erstmalsGesehen: self::TAG2));
        $this->gescheitertAnlegen($anna, $this->stelleAnlegen('Neueste', erstmalsGesehen: self::TAG3));
        $this->gescheitertAnlegen($anna, $this->stelleAnlegen('Älteste', erstmalsGesehen: self::TAG1));

        self::assertSame(['Neueste', 'Mittlere', 'Älteste'], $this->titel('/sichtungen'));
    }

    public function testNurGescheiterteSichtungenNochAusgeschriebenerStellenUndNieFremde(): void
    {
        $bernd = $this->jobsuchendenAnlegen('bernd@example.org');
        $gemeinsam = $this->stelleAnlegen('Gemeinsame Stelle');
        $this->gescheitertAnlegen($bernd, $gemeinsam);
        $this->gescheitertAnlegen($bernd, $this->stelleAnlegen('Bernds Sichtung'));

        $anna = $this->anmelden('anna@example.org');
        $this->gescheitertAnlegen($anna, $gemeinsam);
        $this->gescheitertAnlegen($anna, $this->stelleAnlegen('Nicht mehr ausgeschrieben', nichtMehrAusgeschrieben: true));
        $this->trefferAnlegen($anna, $this->stelleAnlegen('Treffer'));
        $manuell = $this->gescheitertAnlegen($anna, $this->stelleAnlegen('Manuell aufgenommen'));
        $manuell->manuellAufnehmen(new \DateTimeImmutable(self::TAG3));
        $this->em()->flush();

        self::assertSame(['Gemeinsame Stelle'], $this->titel('/sichtungen'));
        self::assertStringContainsString('1 Sichtung', $this->client->getCrawler()->filter('#sichtungszahl')->text());
    }

    public function testFilterNachGescheitertemSuchprofil(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $php = $this->suchprofilAnlegen($anna, 'PHP');
        $java = $this->suchprofilAnlegen($anna, 'Java');
        $bernd = $this->jobsuchendenAnlegen('bernd@example.org');
        $berndsSuchprofil = $this->suchprofilAnlegen($bernd, 'Bernds Suche');
        $this->gescheitertAnlegen($anna, $this->stelleAnlegen('An PHP gescheitert', erstmalsGesehen: self::TAG1), [self::grund($php)]);
        $this->gescheitertAnlegen($anna, $this->stelleAnlegen('An Java gescheitert', erstmalsGesehen: self::TAG2), [self::grund($java)]);
        $this->gescheitertAnlegen($anna, $this->stelleAnlegen('An beiden gescheitert', erstmalsGesehen: self::TAG3), [self::grund($php), self::grund($java)]);

        self::assertSame(['An beiden gescheitert', 'An Java gescheitert', 'An PHP gescheitert'], $this->titel('/sichtungen'));
        self::assertSame(
            ['' => 'Alle Suchprofile', (string) $java->getId() => 'Java', (string) $php->getId() => 'PHP'],
            $this->optionen('suchprofil'),
        );
        self::assertSame(['An beiden gescheitert', 'An PHP gescheitert'], $this->titel('/sichtungen?suchprofil='.$php->getId()));
        self::assertSame((string) $php->getId(), $this->client->getCrawler()->filter('select[name="suchprofil"] option[selected]')->attr('value'));
        self::assertSame(['An beiden gescheitert', 'An Java gescheitert'], $this->titel('/sichtungen?suchprofil='.$java->getId()));
        self::assertSame(['An beiden gescheitert', 'An Java gescheitert', 'An PHP gescheitert'], $this->titel('/sichtungen?suchprofil='.$berndsSuchprofil->getId()));
        self::assertSame(['An beiden gescheitert', 'An Java gescheitert', 'An PHP gescheitert'], $this->titel('/sichtungen?suchprofil=unsinn'));
    }

    public function testBlaettertNachFuenfzigSichtungen(): void
    {
        $anna = $this->anmelden('anna@example.org');
        for ($i = 1; $i <= 51; ++$i) {
            $this->gescheitertAnlegen($anna, $this->stelleAnlegen(\sprintf('Stelle %02d', $i), erstmalsGesehen: \sprintf('2026-11-29 %02d:%02d:00', intdiv($i, 60), $i % 60)));
        }

        $erste = $this->titel('/sichtungen');
        self::assertCount(50, $erste);
        self::assertSame('Stelle 51', $erste[0]);
        self::assertStringContainsString('51 Sichtungen', $this->client->getCrawler()->filter('#sichtungszahl')->text());
        self::assertSame(['Stelle 01'], $this->titel('/sichtungen?seite=2'));
        self::assertSame(['Stelle 01'], $this->titel('/sichtungen?seite=99'));
    }

    public function testSeitennavigationZeigtSeitenzahlenUndBehaeltDenFilter(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $php = $this->suchprofilAnlegen($anna, 'PHP');
        for ($i = 1; $i <= 101; ++$i) {
            $this->gescheitertAnlegen($anna, $this->stelleAnlegen(\sprintf('Stelle %03d', $i), erstmalsGesehen: \sprintf('2026-11-29 %02d:%02d:00', intdiv($i, 60), $i % 60)), [self::grund($php)]);
        }
        $filter = '/sichtungen?suchprofil='.$php->getId();

        $crawler = $this->client->request('GET', $filter.'&seite=3');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('nav.seiten'));
        self::assertSame([
            ['← zurück', $filter.'&seite=2'],
            ['1', $filter],
            ['2', $filter.'&seite=2'],
        ], $crawler->filter('nav.seiten a')->each(static fn (Crawler $link): array => [trim($link->text()), (string) $link->attr('href')]));
        self::assertSame('Seite 3', $crawler->filter('nav.seiten .seiten-aktuell[aria-current="page"]')->text());
    }

    public function testTrotzdemAufnehmenMachtDieSichtungDauerhaftZumTrefferBeiNeu(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->suchprofilAnlegen($anna, 'Java');
        $stelle = $this->stelleAnlegen('PHP-Entwickler', 'Beispiel GmbH');
        $this->sichten()->alleSichten($anna);
        $sichtung = $this->sichtungVon($anna, $stelle);
        self::assertFalse($sichtung->istTreffer());
        $this->client->request('GET', '/sichtungen');

        $this->client->submit($this->client->getCrawler()->filter('#sichtung-'.$sichtung->getId().' form.aktion-aufnehmen')->form());

        self::assertResponseRedirects('/sichtungen', 303);
        $gespeichert = $this->neuGeladen($sichtung);
        self::assertTrue($gespeichert->istTreffer());
        self::assertTrue($gespeichert->istManuellAufgenommen());
        self::assertSame(Bewerbungsstand::Neu, $gespeichert->getBewerbungsstand());
        self::assertNotNull($gespeichert->getTrefferSeit());
        self::assertSame([[null, Bewerbungsstand::Neu]], self::verlauf($gespeichert));
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.erfolg', '„PHP-Entwickler“ bei Beispiel GmbH ist jetzt ein Treffer.');
        self::assertSame([], $this->titel('/sichtungen'));
        $treffer = $this->client->request('GET', '/')->filter('#treffer-'.$sichtung->getId());
        self::assertStringContainsString('manuell aufgenommen', $treffer->text());

        $this->sichten()->alleSichten($this->neuGeladenerJobsuchender($anna));

        $nachNeuemSichten = $this->neuGeladen($sichtung);
        self::assertTrue($nachNeuemSichten->istTreffer());
        self::assertTrue($nachNeuemSichten->istManuellAufgenommen());
        self::assertFalse($nachNeuemSichten->erfuelltSuchprofile());
        self::assertSame(Bewerbungsstand::Neu, $nachNeuemSichten->getBewerbungsstand());
        self::assertSame([[null, Bewerbungsstand::Neu]], self::verlauf($nachNeuemSichten));
    }

    public function testZurueckgefallenerTrefferLaesstSichWiederAufnehmen(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $sichtung = $this->trefferAnlegen($anna, $this->stelleAnlegen('Zurückgefallen'));
        $sichtung->ergebnisUebernehmen(new Sichtungsergebnis([], [self::grund(null)]), new \DateTimeImmutable(self::TAG2));
        $this->em()->flush();
        $this->client->request('GET', '/sichtungen');

        $this->client->submit($this->client->getCrawler()->filter('#sichtung-'.$sichtung->getId().' form.aktion-aufnehmen')->form());

        self::assertResponseRedirects('/sichtungen', 303);
        $gespeichert = $this->neuGeladen($sichtung);
        self::assertTrue($gespeichert->istTreffer());
        self::assertTrue($gespeichert->istManuellAufgenommen());
        self::assertSame(Bewerbungsstand::Neu, $gespeichert->getBewerbungsstand());
        // Der Stand war schon „Neu“ und steht schon im Verlauf; ohne Wechsel kommt kein weiterer Eintrag dazu.
        self::assertSame([[null, Bewerbungsstand::Neu]], self::verlauf($gespeichert));
    }

    public function testTrotzdemAufnehmenSchicktDenTrefferZumBewerten(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $sichtung = $this->gescheitertAnlegen($anna, $this->stelleAnlegen('PHP-Entwickler'));
        $this->client->request('GET', '/sichtungen');

        $this->client->submit($this->client->getCrawler()->filter('#sichtung-'.$sichtung->getId().' form.aktion-aufnehmen')->form());

        self::assertResponseRedirects('/sichtungen', 303);
        self::assertSame([$sichtung->getId()], $this->zuBewerten());
    }

    public function testWiederAufgenommenerTrefferMitBewertungWirdNichtErneutBewertet(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $sichtung = $this->trefferAnlegen($anna, $this->stelleAnlegen('Zurückgefallen'));
        $antwort = Bewertungsantwort::pruefen(['score' => 70, 'begruendung' => 'Passt.', 'pro' => [], 'contra' => [], 'datengrundlage' => 'gut', 'aus_text' => []]);
        $this->em()->persist(new Bewertung($sichtung, $antwort, 'claude-haiku-5-5', 1, new \DateTimeImmutable(self::TAG1)));
        $sichtung->ergebnisUebernehmen(new Sichtungsergebnis([], [self::grund(null)]), new \DateTimeImmutable(self::TAG2));
        $this->em()->flush();
        $this->client->request('GET', '/sichtungen');

        $this->client->submit($this->client->getCrawler()->filter('#sichtung-'.$sichtung->getId().' form.aktion-aufnehmen')->form());

        self::assertResponseRedirects('/sichtungen', 303);
        self::assertTrue($this->neuGeladen($sichtung)->istTreffer());
        self::assertSame([], $this->zuBewerten());
    }

    public function testEinSchonVorhandenerTrefferGehtBeimAufnehmenNichtZumBewerten(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $sichtung = $this->gescheitertAnlegen($anna, $this->stelleAnlegen('PHP-Entwickler'));
        $token = (string) $this->client->request('GET', '/sichtungen')->filter('#sichtung-'.$sichtung->getId().' form.aktion-aufnehmen input[name="_token"]')->attr('value');
        $this->client->request('POST', '/sichtungen/'.$sichtung->getId().'/aufnehmen', ['_token' => $token]);

        $this->client->request('POST', '/sichtungen/'.$sichtung->getId().'/aufnehmen', ['_token' => $token]);

        self::assertSame([$sichtung->getId()], $this->zuBewerten(), 'nur beim ersten Aufnehmen');
    }

    public function testNachDemAufnehmenBleibenFilterUndSeite(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $php = $this->suchprofilAnlegen($anna, 'PHP');
        $sichtung = $this->gescheitertAnlegen($anna, $this->stelleAnlegen('PHP-Entwickler'), [self::grund($php)]);
        $this->client->request('GET', '/sichtungen?suchprofil='.$php->getId().'&seite=1');

        $this->client->submit($this->client->getCrawler()->filter('#sichtung-'.$sichtung->getId().' form.aktion-aufnehmen')->form());

        self::assertResponseRedirects('/sichtungen?suchprofil='.$php->getId(), 303);
    }

    public function testAufnehmenBrauchtEinGueltigesCsrfToken(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $sichtung = $this->gescheitertAnlegen($anna, $this->stelleAnlegen('PHP-Entwickler'));

        $this->client->request('POST', '/sichtungen/'.$sichtung->getId().'/aufnehmen', ['_token' => 'falsch']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/sichtungen/'.$sichtung->getId().'/aufnehmen');
        self::assertResponseStatusCodeSame(403);

        self::assertFalse($this->neuGeladen($sichtung)->istTreffer());
    }

    public function testFremdeSichtungErgibt404(): void
    {
        $bernd = $this->jobsuchendenAnlegen('bernd@example.org');
        $berndsSichtung = $this->gescheitertAnlegen($bernd, $this->stelleAnlegen('Bernds Sichtung'));
        $anna = $this->anmelden('anna@example.org');
        $annasSichtung = $this->gescheitertAnlegen($anna, $this->stelleAnlegen('Annas Sichtung'));
        $token = (string) $this->client->request('GET', '/sichtungen')->filter('#sichtung-'.$annasSichtung->getId().' form.aktion-aufnehmen input[name="_token"]')->attr('value');

        $this->client->request('POST', '/sichtungen/'.$berndsSichtung->getId().'/aufnehmen', ['_token' => $token]);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('POST', '/sichtungen/999999/aufnehmen', ['_token' => $token]);
        self::assertResponseStatusCodeSame(404);

        self::assertFalse($this->neuGeladen($berndsSichtung)->istTreffer());
    }

    public function testEinTrefferBleibtBeimAufnehmenUnveraendert(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $sichtung = $this->gescheitertAnlegen($anna, $this->stelleAnlegen('PHP-Entwickler', 'Beispiel GmbH'));
        $token = (string) $this->client->request('GET', '/sichtungen')->filter('#sichtung-'.$sichtung->getId().' form.aktion-aufnehmen input[name="_token"]')->attr('value');
        $this->client->request('POST', '/sichtungen/'.$sichtung->getId().'/aufnehmen', ['_token' => $token]);
        $treffer = $this->neuGeladen($sichtung);
        $treffer->standWechseln(Bewerbungsstand::Interessant, new \DateTimeImmutable(self::TAG3));
        $this->em()->flush();

        $this->client->request('POST', '/sichtungen/'.$sichtung->getId().'/aufnehmen', ['_token' => $token]);

        self::assertResponseRedirects('/sichtungen', 303);
        self::assertSame(Bewerbungsstand::Interessant, $this->neuGeladen($sichtung)->getBewerbungsstand());
        $this->client->followRedirect();
        self::assertAnySelectorTextContains('.hinweis', '„PHP-Entwickler“ bei Beispiel GmbH ist schon ein Treffer.');
    }

    private function anmelden(string $email): Jobsuchender
    {
        $jobsuchender = $this->jobsuchendenAnlegen($email);
        $this->client->disableReboot();
        $this->client->loginUser($jobsuchender);

        return $jobsuchender;
    }

    private function stelleAnlegen(
        string $titel,
        string $firma = 'Beispiel GmbH',
        string $erstmalsGesehen = self::TAG1,
        bool $nichtMehrAusgeschrieben = false,
    ): Stelle {
        $stelle = new Stelle($firma, $titel, new \DateTimeImmutable($erstmalsGesehen));
        if ($nichtMehrAusgeschrieben) {
            $stelle->alsNichtMehrAusgeschriebenMarkieren(new \DateTimeImmutable(self::TAG3));
        }

        $this->em()->persist($stelle);
        $this->em()->flush();

        return $stelle;
    }

    private function anzeigeAnlegen(Stelle $stelle, string $quelle, string $externeId, string $url): Anzeige
    {
        $anzeige = new Anzeige($stelle, $quelle, $externeId, new \DateTimeImmutable(self::TAG1));
        $anzeige->setUrl($url);
        $this->em()->persist($anzeige);
        $this->em()->flush();

        return $anzeige;
    }

    /**
     * @param list<array{suchprofil_id: int, suchprofil: string, gruende: list<string>}>|null $filtergruende ohne Angabe ein Filtergrund eines Suchprofils mit ID 1 (gibt es nicht wirklich)
     */
    private function gescheitertAnlegen(Jobsuchender $jobsuchender, Stelle $stelle, ?array $filtergruende = null): Sichtung
    {
        return $this->sichtungAnlegen($jobsuchender, $stelle, new Sichtungsergebnis([], $filtergruende ?? [self::grund(null)]));
    }

    private function trefferAnlegen(Jobsuchender $jobsuchender, Stelle $stelle): Sichtung
    {
        return $this->sichtungAnlegen($jobsuchender, $stelle, new Sichtungsergebnis([1], []));
    }

    private function sichtungAnlegen(Jobsuchender $jobsuchender, Stelle $stelle, Sichtungsergebnis $ergebnis): Sichtung
    {
        $sichtung = new Sichtung($jobsuchender, $stelle, new \DateTimeImmutable(self::TAG1));
        $sichtung->ergebnisUebernehmen($ergebnis, new \DateTimeImmutable(self::TAG1));
        $this->em()->persist($sichtung);
        $this->em()->flush();

        return $sichtung;
    }

    /**
     * @return array{suchprofil_id: int, suchprofil: string, gruende: list<string>}
     */
    private static function grund(?Suchprofil $suchprofil): array
    {
        return [
            'suchprofil_id' => null === $suchprofil ? 1 : (int) $suchprofil->getId(),
            'suchprofil' => null === $suchprofil ? 'Irgendein Suchprofil' : $suchprofil->getName(),
            'gruende' => ['Kein Keyword in Titel oder Beschreibung'],
        ];
    }

    private function suchprofilAnlegen(Jobsuchender $jobsuchender, string $name): Suchprofil
    {
        $angaben = new SuchprofilAngaben();
        $angaben->name = $name;
        $angaben->keywords = [$name];
        $angaben->umkreisKm = 30;
        $suchprofil = new Suchprofil($jobsuchender, new \DateTimeImmutable(self::TAG1));
        $suchprofil->aendern($angaben, new \DateTimeImmutable(self::TAG1));
        $this->em()->persist($suchprofil);
        $this->em()->flush();

        return $suchprofil;
    }

    /**
     * Titel der Sichtungen auf der Seite, in Reihenfolge.
     *
     * @return list<string>
     */
    private function titel(string $url): array
    {
        $crawler = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();

        return $crawler->filter('article.sichtung .sichtung-titel')->each(static fn (Crawler $titel): string => trim($titel->text()));
    }

    /**
     * @return array<string, string> Wert => Beschriftung der Auswahl im Filter
     */
    private function optionen(string $name): array
    {
        $optionen = [];
        $this->client->getCrawler()->filter('select[name="'.$name.'"] option')->each(static function (Crawler $option) use (&$optionen): void {
            $optionen[(string) $option->attr('value')] = trim($option->text());
        });

        return $optionen;
    }

    /**
     * @return list<array{Bewerbungsstand|null, Bewerbungsstand}>
     */
    private static function verlauf(Sichtung $sichtung): array
    {
        return array_map(static fn (StandVerlauf $eintrag): array => [$eintrag->getVon(), $eintrag->getNach()], $sichtung->getVerlauf());
    }

    private function sichtungVon(Jobsuchender $jobsuchender, Stelle $stelle): Sichtung
    {
        $sichtung = $this->em()->getRepository(Sichtung::class)->findOneBy(['jobsuchender' => $jobsuchender, 'stelle' => $stelle]);
        self::assertInstanceOf(Sichtung::class, $sichtung);

        return $sichtung;
    }

    private function neuGeladen(Sichtung $sichtung): Sichtung
    {
        $this->em()->clear();
        $geladen = $this->em()->find(Sichtung::class, $sichtung->getId());
        self::assertInstanceOf(Sichtung::class, $geladen);

        return $geladen;
    }

    private function neuGeladenerJobsuchender(Jobsuchender $jobsuchender): Jobsuchender
    {
        $geladen = $this->em()->find(Jobsuchender::class, $jobsuchender->getId());
        self::assertInstanceOf(Jobsuchender::class, $geladen);

        return $geladen;
    }

    private function sichten(): Sichten
    {
        return self::getContainer()->get(Sichten::class);
    }

    /**
     * @return list<int> IDs der Sichtungen aus den TrefferBewerten-Messages im Transport async
     */
    private function zuBewerten(): array
    {
        return array_map(static fn (TrefferBewerten $nachricht): int => $nachricht->sichtungId, $this->asyncNachrichten(TrefferBewerten::class));
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
