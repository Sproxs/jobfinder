<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Anzeige;
use App\Entity\Jobsuchender;
use App\Entity\Kandidatenprofil;
use App\Entity\Sichtung;
use App\Message\TrefferNeuBewerten;
use App\Repository\AnzeigeRepository;
use App\Service\AlertMail\AngabenAusMail;
use App\Service\AlertMail\AnzeigenAusMail;
use App\Service\Geocoding\Geocoder;
use App\Service\Geocoding\Geocodierung;
use App\Service\Llm\Llm;
use App\Service\StelleHinzufuegen\Seitenabruf;
use App\Service\StelleHinzufuegen\SeitenabrufFehlgeschlagen;
use App\Service\Suchprofil\SuchprofilAngaben;
use App\Service\Zuordnung\NormalisierteAnzeige;
use App\Service\Zuordnung\NormalisierterOrt;
use App\Service\Zuordnung\Zuordnung;
use App\Tests\AsyncNachrichten;
use App\Tests\GeocoderAttrappe;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\LlmAnbieterAttrappe;
use App\Tests\LlmBauen;
use App\Tests\SeitenabrufAttrappe;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * „Ganze Anzeige einfügen“ in der Detailansicht (Konzept § 4.3, § 4.7, #376): Hinweis auf die kurzen Angaben aus
 * einer Mail, Link oder Text wie bei „Stelle hinzufügen“, Titel und Text bestätigen. Nur der Empfänger der Mail kommt
 * an die Seiten, jeder POST braucht ein CSRF-Token, und bei voller Beschreibung fehlt das Angebot.
 */
final class GanzeAnzeigeControllerTest extends WebTestCase
{
    use AsyncNachrichten;
    use ClockSensitiveTrait;
    use JobsuchendeAnlegen;
    use LlmBauen;
    use TestzustandZuruecksetzen;

    private const string TITEL_GEKUERZT = 'Senior PHP-Entwickler (m/w/d) für unsere Pla...';
    private const string TITEL_VOLL = 'Senior PHP-Entwickler (m/w/d) für unsere Plattform';
    private const string TEXT = "Muster Software sucht einen Senior PHP-Entwickler (m/w/d) für unsere Plattform.\n\nAufgaben: Symfony und PostgreSQL.";
    private const string LINK = 'https://karriere.firma.example/jobs/4711';

    private KernelBrowser $client;
    private LlmAnbieterAttrappe $anbieter;
    private Jobsuchender $anna;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        self::mockTime(new \DateTimeImmutable('2027-01-02 10:00:00', new \DateTimeZone('Europe/Berlin')));
        self::getContainer()->set(Geocoder::class, new GeocoderAttrappe(Geocodierung::gefunden(48.137154, 11.576124)));
        $this->anbieter = new LlmAnbieterAttrappe(daten: [
            'firma' => 'Muster Software Holding AG',
            'titel' => self::TITEL_VOLL,
            'orte' => ['München'],
            'beschreibung' => "## Aufgaben\n\nSymfony und PostgreSQL.",
        ]);
        self::getContainer()->set(Llm::class, $this->llmBauen($this->anbieter));

        $this->anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->em()->persist(new Kandidatenprofil($this->anna, 'PHP und Symfony seit 2019', 'Hybrid', new \DateTimeImmutable('2027-01-01 09:00:00')));
        $this->em()->flush();
        $this->apiKeyHinterlegen($this->anna);
        $this->suchprofil($this->anna, static fn (SuchprofilAngaben $angaben) => null);
    }

    public function testDieDetailansichtSagtDassNurKurzeAngabenAusDerMailBekanntSind(): void
    {
        $sichtung = $this->stepstoneAusMail();
        $this->client->loginUser($this->frisch($this->anna));

        $crawler = $this->client->request('GET', '/treffer/'.$sichtung->getId());

        self::assertResponseIsSuccessful();
        $hinweis = $crawler->filter('#nur-kurze-angaben');
        self::assertStringContainsString('nur aus einer Mail von StepStone: Titel, Firma und Ort und ein kurzer Ausschnitt', $hinweis->text());
        self::assertSame('/treffer/'.$sichtung->getId().'/ganze-anzeige', $hinweis->filter('a')->attr('href'));
    }

    public function testTextEinfuegenVorausfuellenUndBestaetigen(): void
    {
        $sichtung = $this->stepstoneAusMail();
        $this->client->loginUser($this->frisch($this->anna));
        $crawler = $this->client->request('GET', '/treffer/'.$sichtung->getId().'/ganze-anzeige');
        self::assertResponseIsSuccessful();
        self::assertSame(self::TITEL_GEKUERZT, $crawler->filter('input[name="ganze_anzeige[titel]"]')->attr('value'), 'der bisherige Titel zum Ändern');

        $crawler = $this->client->submit($crawler->filter('form.vorausfuellen')->form(['text' => self::TEXT]));

        self::assertResponseIsSuccessful();
        self::assertCount(1, $this->anbieter->anfragen, 'ein LLM-Call zum Vorausfüllen');
        self::assertStringContainsString(self::TEXT, $this->anbieter->anfragen[0]->eingabe);
        self::assertSelectorTextContains('#angaben .hinweis.erfolg', 'Vorausgefüllt');
        $formular = $crawler->filter('form.ganze-anzeige');
        self::assertSame(self::TITEL_VOLL, $formular->filter('input[name="ganze_anzeige[titel]"]')->attr('value'));
        self::assertSame("## Aufgaben\n\nSymfony und PostgreSQL.", $formular->filter('textarea[name="ganze_anzeige[beschreibung]"]')->text(normalizeWhitespace: false));
        self::assertCount(0, $formular->filter('input[name="ganze_anzeige[firma]"]'), 'die Firma bleibt, wie die Mail sie nennt');

        $this->client->submit($formular->form());

        self::assertResponseRedirects('/treffer/'.$sichtung->getId(), 303);
        $anzeige = $this->anzeige();
        self::assertSame(self::TITEL_VOLL, $anzeige->getTitel());
        self::assertSame('Muster Software', $anzeige->getFirma());
        self::assertSame("## Aufgaben\n\nSymfony und PostgreSQL.", $anzeige->getBeschreibung());
        self::assertNull($anzeige->getGanzeAnzeigeLink());
        self::assertCount(1, $this->asyncNachrichten(TrefferNeuBewerten::class), 'genau eine neue Bewertung');

        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('Die ganze Anzeige ist übernommen. Der Treffer wird neu bewertet', $crawler->filter('.hinweis.erfolg')->text());
        self::assertSame(self::TITEL_VOLL, $crawler->filter('h1')->text());
        self::assertSelectorNotExists('#nur-kurze-angaben');
        self::assertStringContainsString('Symfony und PostgreSQL.', $crawler->filter('.detail-beschreibung')->text());
        self::assertStringContainsString('ganze Anzeige von dir eingefügt am 02.01.2027', $crawler->filter('.anzeige-ganze')->text());

        $this->client->request('GET', '/treffer/'.$sichtung->getId().'/ganze-anzeige');
        self::assertResponseStatusCodeSame(404, 'Danach fehlt das Angebot.');
    }

    public function testLinkAbrufenVorausfuellenUndBestaetigen(): void
    {
        self::getContainer()->set(Seitenabruf::class, $seitenabruf = SeitenabrufAttrappe::mitFixture('karriereseite.html'));
        $sichtung = $this->stepstoneAusMail();
        $this->client->loginUser($this->frisch($this->anna));
        $crawler = $this->client->request('GET', '/treffer/'.$sichtung->getId().'/ganze-anzeige');

        $crawler = $this->client->submit($crawler->filter('form.per-link')->form(['link' => self::LINK]));

        self::assertResponseIsSuccessful();
        self::assertSame([self::LINK], $seitenabruf->urls);
        self::assertSelectorTextContains('#angaben .hinweis.erfolg', 'Vorausgefüllt aus der Seite der Anzeige');
        $formular = $crawler->filter('form.ganze-anzeige');
        self::assertSame(self::LINK, $formular->filter('input[name="ganze_anzeige[link]"]')->attr('value'));
        $this->client->submit($formular->form());

        self::assertResponseRedirects('/treffer/'.$sichtung->getId(), 303);
        self::assertSame(self::LINK, $this->anzeige()->getGanzeAnzeigeLink());
        $crawler = $this->client->followRedirect();
        self::assertSame(self::LINK, $crawler->filter('.anzeige-ganze a')->attr('href'));
    }

    public function testLaesstSichDerLinkNichtAbrufenBleibtDasEinfuegenAlsText(): void
    {
        self::getContainer()->set(Seitenabruf::class, SeitenabrufAttrappe::mitFehler(SeitenabrufFehlgeschlagen::httpStatus(403)));
        $sichtung = $this->stepstoneAusMail();
        $this->client->loginUser($this->frisch($this->anna));
        $crawler = $this->client->request('GET', '/treffer/'.$sichtung->getId().'/ganze-anzeige');

        $crawler = $this->client->submit($crawler->filter('form.per-link')->form(['link' => 'https://www.stepstone.de/stellenangebote--anonym.html']));

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#link-fehler', 'Text der Anzeige einfügen');
        self::assertSame('https://www.stepstone.de/stellenangebote--anonym.html', $crawler->filter('form.vorausfuellen input[name="link"]')->attr('value'), 'der Link geht mit dem Text mit');
        self::assertSame([], $this->anbieter->anfragen);
        self::assertFalse($this->anzeige()->hatGanzeAnzeige());
    }

    public function testNurDerEmpfaengerDerMailSiehtUndAendertDenText(): void
    {
        $sichtung = $this->stepstoneAusMail();
        $ben = $this->jobsuchendenAnlegen('ben@example.org');
        $this->client->loginUser($ben);
        $id = $sichtung->getId();

        // 404 schon vor der Prüfung des Tokens: Fremde erfahren nichts über den Treffer
        $this->client->request('GET', '/treffer/'.$id.'/ganze-anzeige');
        self::assertResponseStatusCodeSame(404);
        $this->client->request('POST', '/treffer/'.$id.'/ganze-anzeige/text', ['_token' => 'beliebig', 'text' => self::TEXT]);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('POST', '/treffer/'.$id.'/ganze-anzeige/link', ['_token' => 'beliebig', 'link' => self::LINK]);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('POST', '/treffer/'.$id.'/ganze-anzeige', ['ganze_anzeige' => ['titel' => 'Fremd', 'beschreibung' => 'Fremd', '_token' => 'beliebig']]);
        self::assertResponseStatusCodeSame(404);

        self::assertSame([], $this->anbieter->anfragen);
        self::assertSame(self::TITEL_GEKUERZT, $this->anzeige()->getTitel());
        self::assertFalse($this->anzeige()->hatGanzeAnzeige());
    }

    public function testOhneGueltigesCsrfTokenAendertSichNichts(): void
    {
        $sichtung = $this->stepstoneAusMail();
        $this->client->loginUser($this->frisch($this->anna));
        $id = $sichtung->getId();

        $this->client->request('POST', '/treffer/'.$id.'/ganze-anzeige/text', ['_token' => 'falsch', 'text' => self::TEXT]);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/treffer/'.$id.'/ganze-anzeige/link', ['_token' => 'falsch', 'link' => self::LINK]);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/treffer/'.$id.'/ganze-anzeige', ['ganze_anzeige' => ['titel' => self::TITEL_VOLL, 'beschreibung' => self::TEXT, '_token' => 'falsch']]);
        self::assertResponseStatusCodeSame(422);

        self::assertSame([], $this->anbieter->anfragen);
        self::assertFalse($this->anzeige()->hatGanzeAnzeige());
        self::assertSame([], $this->asyncNachrichten(TrefferNeuBewerten::class));
    }

    public function testMitVollerBeschreibungFehltDasAngebot(): void
    {
        self::getContainer()->get(Zuordnung::class)->zuordnen(new NormalisierteAnzeige(
            quelle: 'ba',
            externeId: '10001-1000000001-S',
            firma: 'Muster Software',
            titel: self::TITEL_VOLL,
            orte: [new NormalisierterOrt('München', '80331', 48.137154, 11.576124)],
            url: 'https://www.arbeitsagentur.de/jobsuche/jobdetail/10001-1000000001-S',
            beschreibung: 'Die Beschreibung der Bundesagentur.',
        ));
        self::getContainer()->get(AnzeigenAusMail::class)->uebernehmen($this->frisch($this->anna), Anzeige::QUELLE_LINKEDIN, [
            new AngabenAusMail(self::TITEL_VOLL, 'Muster Software', 'München', 'https://www.linkedin.com/jobs/view/4000000001/', '4000000001'),
        ]);
        $sichtung = $this->sichtung();
        self::assertTrue($sichtung->istTreffer());
        $this->client->loginUser($this->frisch($this->anna));

        $this->client->request('GET', '/treffer/'.$sichtung->getId());
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('#nur-kurze-angaben');
        self::assertStringNotContainsString('Ganze Anzeige einfügen', (string) $this->client->getResponse()->getContent());
        $this->client->request('GET', '/treffer/'.$sichtung->getId().'/ganze-anzeige');
        self::assertResponseStatusCodeSame(404);
    }

    public function testFaelltDerTrefferHerausNenntDieSeiteDenGrund(): void
    {
        $this->suchprofil($this->anna, static fn (SuchprofilAngaben $angaben) => $angaben->ausschlussKeywords = ['Zeitarbeit']);
        $sichtung = $this->stepstoneAusMail();
        $this->client->loginUser($this->frisch($this->anna));
        $crawler = $this->client->request('GET', '/treffer/'.$sichtung->getId().'/ganze-anzeige');

        $this->client->submit($crawler->filter('form.ganze-anzeige')->form([
            'ganze_anzeige[titel]' => self::TITEL_VOLL.' in Zeitarbeit',
            'ganze_anzeige[beschreibung]' => self::TEXT,
        ]));

        self::assertResponseRedirects('/sichtungen', 303);
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString(
            '„'.self::TITEL_VOLL.' in Zeitarbeit“ bei Muster Software ist danach kein Treffer mehr. Gescheitert an: Python: Ausschluss-Keyword „Zeitarbeit“ im Titel.',
            $crawler->filter('.hinweis.fehler')->text(),
        );
        self::assertSame([], $this->asyncNachrichten(TrefferNeuBewerten::class));
        $this->client->request('GET', '/treffer/'.$sichtung->getId());
        self::assertResponseStatusCodeSame(404);
    }

    public function testTitelUndTextSindPflicht(): void
    {
        $sichtung = $this->stepstoneAusMail();
        $this->client->loginUser($this->frisch($this->anna));
        $crawler = $this->client->request('GET', '/treffer/'.$sichtung->getId().'/ganze-anzeige');

        $this->client->submit($crawler->filter('form.ganze-anzeige')->form([
            'ganze_anzeige[titel]' => ' ',
            'ganze_anzeige[beschreibung]' => '',
        ]));

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form.ganze-anzeige', 'Bitte gib den Titel an.');
        self::assertSelectorTextContains('form.ganze-anzeige', 'Bitte füge den Text der Anzeige ein.');
        self::assertFalse($this->anzeige()->hatGanzeAnzeige());
    }

    private function stepstoneAusMail(): Sichtung
    {
        self::getContainer()->get(AnzeigenAusMail::class)->uebernehmen($this->frisch($this->anna), Anzeige::QUELLE_STEPSTONE, [
            new AngabenAusMail(
                self::TITEL_GEKUERZT,
                'Muster Software',
                'München',
                null,
                AngabenAusMail::kennung('Muster Software', self::TITEL_GEKUERZT, 'München'),
                ausschnitt: ['Feste Anstellung'],
                originalLink: 'https://click.stepstone.de/f/a/anonym-001~~/AAAmIhA~/anonym~~',
            ),
        ]);
        $sichtung = $this->sichtung();
        self::assertTrue($sichtung->istTreffer());

        return $sichtung;
    }

    private function sichtung(): Sichtung
    {
        return $this->em()->getRepository(Sichtung::class)->findOneBy(['jobsuchender' => $this->anna->getId()]) ?? self::fail('Sichtung fehlt.');
    }

    private function anzeige(): Anzeige
    {
        $this->em()->clear();

        return self::getContainer()->get(AnzeigeRepository::class)->findOneBy(['hinzugefuegtVon' => $this->anna->getId()]) ?? self::fail('Anzeige fehlt.');
    }

    /**
     * @param callable(SuchprofilAngaben): mixed $aenderung
     */
    private function suchprofil(Jobsuchender $jobsuchender, callable $aenderung): void
    {
        $suchprofil = $this->em()->getRepository(\App\Entity\Suchprofil::class)->findOneBy(['jobsuchender' => $jobsuchender->getId()])
            ?? $this->suchprofilDirektAnlegen($jobsuchender, 'Python');
        $angaben = SuchprofilAngaben::aus($suchprofil);
        $angaben->keywords = ['Python'];
        $angaben->umkreisKm = null;
        $aenderung($angaben);
        $suchprofil->aendern($angaben, new \DateTimeImmutable('2027-01-01 09:00:00'));
        $this->em()->flush();
    }

    private function frisch(Jobsuchender $jobsuchender): Jobsuchender
    {
        return $this->em()->find(Jobsuchender::class, $jobsuchender->getId()) ?? self::fail();
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
