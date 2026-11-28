<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Jobsuchender;
use App\Entity\Stelle;
use App\Entity\Suchprofil;
use App\Message\NeuesSichten;
use App\Repository\SuchprofilRepository;
use App\Service\Sichtung\Testlauf;
use App\Service\Suchprofil\SuchprofilAngaben;
use App\Tests\AsyncNachrichten;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\FormField;

/**
 * Testlauf im Formular eines Suchprofils (Konzept § 4.2): prüft die Angaben im Formular, ohne zu speichern.
 */
final class SuchprofilTestlaufControllerTest extends WebTestCase
{
    use TestzustandZuruecksetzen;
    use JobsuchendeAnlegen;
    use AsyncNachrichten;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    public function testZeigtOhneZuSpeichernWasDurchkaemeUndWoranDieAnderenScheitern(): void
    {
        $this->anmeldenMitWohnort();
        $this->stelleAnlegen('PHP-Entwickler', 'Nah GmbH', 47.79, 11.40);
        $this->stelleAnlegen('Java-Entwickler', 'Nah GmbH', 47.79, 11.40);
        $this->stelleAnlegen('Senior PHP-Entwickler in Hamburg', 'Fern AG', 53.55, 9.99);
        $this->stelleAnlegen('PHP-Entwickler alt', 'Nah GmbH', 47.79, 11.40, ausgeschrieben: false);

        $crawler = $this->testlauf('/suchprofile/neu', [
            'name' => 'PHP im Oberland',
            'keywords' => 'PHP',
            'ausschlussKeywords' => 'Senior',
            'umkreisKm' => '30',
        ]);

        self::assertResponseIsSuccessful();
        self::assertSame(0, $this->anzahlSuchprofile(), 'Der Testlauf speichert nichts.');
        self::assertSame([], $this->asyncNachrichten(NeuesSichten::class), 'Der Testlauf stößt kein neues Sichten an.');
        self::assertSelectorTextContains('#testlauf', '1 von 3 noch ausgeschriebenen Stellen');

        $zeilen = $crawler->filter('#testlauf-durchkommende tbody tr');
        self::assertCount(1, $zeilen);
        self::assertSame(['PHP-Entwickler', 'Nah GmbH', '4 km'], $zeilen->filter('td')->each(static fn (Crawler $zelle): string => trim($zelle->text())));

        self::assertSelectorTextContains('#testlauf-gescheitert', '2 Stellen kommen nicht durch');
        self::assertSelectorTextContains('#testlauf-kriterium-ort h3', 'Ort: 1 Stelle');
        self::assertSelectorTextContains('#testlauf-kriterium-ort li', 'Senior PHP-Entwickler in Hamburg');
        self::assertSelectorTextContains('#testlauf-kriterium-ort li', 'Fern AG');
        self::assertSelectorTextContains('#testlauf-kriterium-ort li', '652 km entfernt (Umkreis 30 km), Arbeitsmodell unbekannt');
        self::assertSelectorTextContains('#testlauf-kriterium-keywords h3', 'Keywords: 1 Stelle');
        self::assertSelectorTextContains('#testlauf-kriterium-keywords li', 'Java-Entwickler');
        self::assertSelectorTextContains('#testlauf-kriterium-keywords li', 'Kein Keyword in Titel oder Beschreibung');
        self::assertSelectorTextContains('#testlauf-kriterium-ausschluss_keywords li', 'Ausschluss-Keyword „Senior“ im Titel');
        self::assertSelectorNotExists('#testlauf-kriterium-gehalt');

        // Das Formular behält die Eingaben, damit man weiter ändern und speichern kann.
        self::assertSame('PHP', trim($crawler->filter('textarea[name="suchprofil[keywords]"]')->text()));
        self::assertSame('PHP im Oberland', $crawler->filter('input[name="suchprofil[name]"]')->attr('value'));
    }

    public function testBeimBearbeitenZaehlenDieUngespeichertenAngaben(): void
    {
        $jobsuchender = $this->anmeldenMitWohnort();
        $suchprofil = $this->suchprofilAnlegen($jobsuchender, ['Java']);
        $geaendertAm = $suchprofil->getGeaendertAm();
        $this->stelleAnlegen('PHP-Entwickler', 'Nah GmbH', 47.79, 11.40);

        $this->testlauf('/suchprofile/'.$suchprofil->getId().'/bearbeiten', ['keywords' => 'PHP']);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#testlauf', '1 von 1 noch ausgeschriebenen Stelle');
        self::assertSelectorTextContains('#testlauf-durchkommende', 'PHP-Entwickler');

        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $gespeichert = self::getContainer()->get(SuchprofilRepository::class)->find($suchprofil->getId());
        self::assertInstanceOf(Suchprofil::class, $gespeichert);
        self::assertSame(['Java'], $gespeichert->getKeywords());
        self::assertEquals($geaendertAm, $gespeichert->getGeaendertAm());
        self::assertSame([], $this->asyncNachrichten(NeuesSichten::class), 'Der Testlauf stößt kein neues Sichten an.');
    }

    public function testUngueltigeAngabenZeigenDieFormularfehlerStattEinesErgebnisses(): void
    {
        $this->anmeldenMitWohnort();
        $this->stelleAnlegen('PHP-Entwickler', 'Nah GmbH', 47.79, 11.40);

        $this->testlauf('/suchprofile/neu', ['name' => 'Ohne Keywords', 'keywords' => '', 'umkreisKm' => '0']);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form.formular', 'Gib mindestens ein Keyword an.');
        self::assertSelectorTextContains('form.formular', 'Gib einen Umkreis größer als 0 km an');
        self::assertSelectorNotExists('#testlauf');
        self::assertSame(0, $this->anzahlSuchprofile());
    }

    public function testDieListeDerDurchkommendenHatEineHoechstzahl(): void
    {
        $this->anmeldenMitWohnort();
        for ($i = 1; $i <= Testlauf::MAX_DURCHKOMMENDE + 2; ++$i) {
            $this->stelleAnlegen('PHP '.$i, 'Nah GmbH', 47.79, 11.40, flush: false);
        }
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $crawler = $this->testlauf('/suchprofile/neu', ['name' => 'PHP', 'keywords' => 'PHP', 'umkreisKm' => '30']);

        self::assertResponseIsSuccessful();
        self::assertCount(Testlauf::MAX_DURCHKOMMENDE, $crawler->filter('#testlauf-durchkommende tbody tr'));
        self::assertSelectorTextContains('#testlauf', 'und 2 weitere');
    }

    public function testOhneGefundenenWohnortWeistDerTestlaufDaraufHin(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->client->disableReboot();
        $this->client->loginUser($jobsuchender);
        $this->stelleAnlegen('PHP-Entwickler', 'Nah GmbH', 47.79, 11.40);

        $crawler = $this->testlauf('/suchprofile/neu', ['name' => 'PHP', 'keywords' => 'PHP', 'umkreisKm' => '30']);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#testlauf', 'Ohne gefundenen Wohnort entfällt das Ortskriterium');
        self::assertSame('–', trim($crawler->filter('#testlauf-durchkommende tbody td')->last()->text()));
    }

    public function testDerTestlaufKnopfStehtImFormular(): void
    {
        $this->anmeldenMitWohnort();

        $crawler = $this->client->request('GET', '/suchprofile/neu');

        $knopf = $crawler->selectButton('Testlauf');
        self::assertCount(1, $knopf);
        self::assertSame('false', $knopf->attr('data-turbo'));
        self::assertSelectorNotExists('#testlauf');
    }

    /**
     * Füllt das Formular und klickt „Testlauf“.
     *
     * @param array<string, string> $felder
     */
    private function testlauf(string $url, array $felder): Crawler
    {
        $crawler = $this->client->request('GET', $url);
        $formular = $crawler->selectButton('Testlauf')->form();
        foreach ($felder as $feld => $wert) {
            $eingabe = $formular['suchprofil['.$feld.']'];
            \assert($eingabe instanceof FormField);
            $eingabe->setValue($wert);
        }

        return $this->client->submit($formular);
    }

    private function anmeldenMitWohnort(): Jobsuchender
    {
        $jobsuchender = $this->jobsuchendenAnlegen('nutzer@example.org');
        $this->wohnortSetzen($jobsuchender, 'Penzberg', 47.7529, 11.3766);
        $this->client->disableReboot();
        $this->client->loginUser($jobsuchender);

        return $jobsuchender;
    }

    /**
     * @param list<string> $keywords
     */
    private function suchprofilAnlegen(Jobsuchender $jobsuchender, array $keywords): Suchprofil
    {
        $angaben = new SuchprofilAngaben();
        $angaben->name = 'Gespeichert';
        $angaben->keywords = $keywords;
        $angaben->umkreisKm = 30;
        $suchprofil = new Suchprofil($jobsuchender, new \DateTimeImmutable('2026-11-01 08:00:00'));
        $suchprofil->aendern($angaben, new \DateTimeImmutable('2026-11-01 08:00:00'));
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($suchprofil);
        $entityManager->flush();

        return $suchprofil;
    }

    private function stelleAnlegen(string $titel, string $firma, ?float $lat, ?float $lon, bool $ausgeschrieben = true, bool $flush = true): void
    {
        $stelle = new Stelle($firma, $titel, new \DateTimeImmutable('2026-11-28 10:00:00'));
        $stelle->ortHinzufuegen('Ort', null, $lat, $lon);
        if (!$ausgeschrieben) {
            $stelle->alsNichtMehrAusgeschriebenMarkieren(new \DateTimeImmutable('2026-11-28 10:00:00'));
        }
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($stelle);
        if ($flush) {
            $entityManager->flush();
        }
    }

    private function anzahlSuchprofile(): int
    {
        return self::getContainer()->get(SuchprofilRepository::class)->count([]);
    }
}
