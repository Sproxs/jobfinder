<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Jobsuchender;
use App\Entity\KiFreigabeAnfrage;
use App\Entity\Stelle;
use App\Repository\JobsuchenderRepository;
use App\Repository\SuchprofilRepository;
use App\Service\Geocoding\Geocoder;
use App\Service\Geocoding\Geocodierung;
use App\Service\Konto\Mailversand;
use App\Service\Konto\Zulassung;
use App\Service\Llm\LlmAnbieter;
use App\Tests\GeocoderAttrappe;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\LlmAnbieterAttrappe;
use App\Tests\MailversandAttrappe;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Mime\Email;

/**
 * Zulassung neuer Konten im Browser (#198, ADR 0009): Admin-Schalter in den Einstellungen, das wartende Konto mit
 * Hinweis und gesperrtem „Stelle hinzufügen“, der Abschnitt „Warten auf Zulassung“ auf der Seite „Konten“ mit
 * „Zulassen“ und „Ablehnen“ und die Zahl am Navigationslink.
 */
final class ZulassungControllerTest extends WebTestCase
{
    use TestzustandZuruecksetzen;
    use JobsuchendeAnlegen;

    private const string HINWEIS = 'Dein Konto wartet auf die Zulassung durch den Admin. Bis dahin werden keine Stellen gesucht und bewertet.';
    private const string KEY = 'sk-ant-api03-eigener-key-9876543210zyxwvutsrqponmlkjihgfedcbaWXYZ';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        // Ohne Neustart des Kernels zwischen den Anfragen bleiben Attrappen eingesetzt
        $this->client->disableReboot();
    }

    // --- Admin-Schalter ---

    public function testAdminSchaltetDiePflichtZurZulassungAusUndWiederAn(): void
    {
        $this->client->loginUser($this->jobsuchendenAnlegen('admin@example.org', istAdmin: true));

        $this->client->request('GET', '/einstellungen');
        self::assertSelectorTextContains('#zulassung', 'Neue Konten müssen zugelassen werden: an');

        $this->client->submitForm('Zulassung ausschalten');
        self::assertResponseRedirects('/einstellungen#registrierung', 303);
        self::assertFalse($this->zulassung()->istPflicht());
        $this->client->followRedirect();
        self::assertSelectorTextContains('#zulassung', 'Neue Konten müssen zugelassen werden: aus');

        $this->client->submitForm('Zulassung einschalten');
        self::assertTrue($this->zulassung()->istPflicht());
    }

    public function testNichtAdminSiehtDenSchalterNichtUndDarfNichtSchalten(): void
    {
        $this->client->loginUser($this->jobsuchendenAnlegen('nutzer@example.org'));

        $this->client->request('GET', '/einstellungen');
        self::assertSelectorNotExists('#zulassung');

        $this->client->request('POST', '/einstellungen/zulassung', ['an' => '0']);
        self::assertResponseStatusCodeSame(403);
        self::assertTrue($this->zulassung()->istPflicht());
    }

    public function testSchaltenOhneGueltigesCsrfTokenWirdAbgelehnt(): void
    {
        $this->client->loginUser($this->jobsuchendenAnlegen('admin@example.org', istAdmin: true));

        $this->client->request('POST', '/einstellungen/zulassung', ['an' => '0', '_token' => 'falsch']);

        self::assertResponseStatusCodeSame(403);
        self::assertTrue($this->zulassung()->istPflicht());
    }

    // --- Wartendes Konto ---

    public function testEinWartendesKontoMeldetSichAnUndSiehtAufJederSeiteDenHinweis(): void
    {
        $this->jobsuchendenAnlegen('anna@example.org', zugelassen: false);

        $this->client->request('GET', '/anmelden');
        $this->client->submitForm('Anmelden', ['email' => 'anna@example.org', 'passwort' => self::TEST_PASSWORT]);
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();

        foreach (['/', '/kandidatenprofil', '/suchprofile', '/suchprofile/neu', '/einstellungen', '/stelle-hinzufuegen'] as $seite) {
            $this->client->request('GET', $seite);
            self::assertResponseIsSuccessful($seite);
            self::assertSelectorTextSame('#zulassung-wartet', self::HINWEIS);
        }
    }

    public function testEinZugelassenesKontoSiehtKeinenHinweis(): void
    {
        $this->client->loginUser($this->jobsuchendenAnlegen('anna@example.org'));

        $this->client->request('GET', '/');

        self::assertSelectorNotExists('#zulassung-wartet');
    }

    public function testEinWartendesKontoRichtetKandidatenprofilUndSuchprofilEinUndAendertSeinPasswort(): void
    {
        $anna = $this->wartendAnmelden('anna@example.org');
        self::getContainer()->set(Geocoder::class, new GeocoderAttrappe(Geocodierung::gefunden(47.7529, 11.3766)));

        $this->client->request('GET', '/kandidatenprofil');
        $this->client->submitForm('Speichern', [
            'kandidatenprofil[lebenslauf]' => 'Entwicklerin mit zehn Jahren PHP',
            'kandidatenprofil[prioritaeten]' => 'Remote',
            'kandidatenprofil[wohnort]' => 'Penzberg',
        ]);
        self::assertResponseRedirects('/kandidatenprofil', 303);
        self::assertSame('Penzberg', $this->geladen('anna@example.org')->getWohnortLabel());

        $this->client->request('GET', '/suchprofile/neu');
        $this->client->submitForm('Speichern', [
            'suchprofil[name]' => 'Symfony im Oberland',
            'suchprofil[keywords]' => 'Symfony',
            'suchprofil[umkreisKm]' => '30',
        ]);
        self::assertResponseRedirects();
        self::assertCount(1, self::getContainer()->get(SuchprofilRepository::class)->findBy(['jobsuchender' => $anna->getId()]));

        $this->client->request('GET', '/einstellungen');
        $this->client->submitForm('Passwort ändern', [
            'altes_passwort' => self::TEST_PASSWORT,
            'neues_passwort' => 'ein-ganz-neues-passwort',
            'neues_passwort_wiederholung' => 'ein-ganz-neues-passwort',
        ]);
        self::assertResponseRedirects();
        self::assertTrue($this->geladen('anna@example.org')->istWartend(), 'Einrichten ändert nichts an der Zulassung.');
    }

    public function testEinWartendesKontoLoeschtSeinKonto(): void
    {
        $this->wartendAnmelden('anna@example.org');

        $this->client->request('GET', '/einstellungen/konto-loeschen');
        $this->client->submitForm('Ja, Konto löschen', ['passwort' => self::TEST_PASSWORT]);

        self::assertResponseRedirects('/konto-loeschen/beantragt', 303);
        self::assertTrue($this->geladen('anna@example.org')->istInLoeschfrist());
    }

    public function testEinWartendesKontoHinterlegtSeinenApiKeyMitPruefungBeiAnthropic(): void
    {
        $anbieter = new LlmAnbieterAttrappe();
        self::getContainer()->set(LlmAnbieter::class, $anbieter);
        $this->wartendAnmelden('anna@example.org');

        $this->client->request('GET', '/einstellungen');
        $this->client->submitForm('API-Key prüfen und speichern', ['api_key' => self::KEY]);

        self::assertResponseRedirects('/einstellungen', 303);
        self::assertSame([self::KEY], $anbieter->gepruefteKeys, 'Die Prüfung läuft über den eingegebenen Key.');
        self::assertNotNull($this->geladen('anna@example.org')->getApiKeyHinterlegtAm());
    }

    public function testStelleHinzufuegenIstFuerEinWartendesKontoGesperrt(): void
    {
        $this->wartendAnmelden('anna@example.org');

        $this->client->request('GET', '/stelle-hinzufuegen');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#stelle-hinzufuegen-gesperrt', 'sobald der Admin dein Konto zugelassen hat');
        self::assertSelectorNotExists('form[action="/stelle-hinzufuegen"]');
        self::assertSelectorNotExists('form[action="/stelle-hinzufuegen/url"]');
    }

    /**
     * Mit gültigen CSRF-Tokens, damit die Sperre greift und nicht erst die Prüfung des Tokens: Das Konto holt sie
     * sich als zugelassenes und wartet danach (in der Datenbank zurückgesetzt).
     */
    public function testEinPostAnStelleHinzufuegenVorbeiWirdFuerEinWartendesKontoAbgelehnt(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->client->loginUser($anna);
        $crawler = $this->client->request('GET', '/stelle-hinzufuegen');
        $tokenUrl = (string) $crawler->filter('form.per-link input[name="_token"]')->attr('value');
        $tokenText = (string) $crawler->filter('form.vorausfuellen input[name="_token"]')->attr('value');
        $tokenFormular = (string) $crawler->filter('input[name="stelle_hinzufuegen[_token]"]')->attr('value');
        self::assertNotSame('', $tokenUrl);
        self::assertNotSame('', $tokenText);
        self::assertNotSame('', $tokenFormular);
        self::getContainer()->get(EntityManagerInterface::class)->getConnection()
            ->executeStatement('UPDATE jobsuchender SET zugelassen_am = NULL WHERE id = ?', [$anna->getId()]);

        $this->client->request('POST', '/stelle-hinzufuegen/url', ['_token' => $tokenUrl, 'link' => 'https://example.org/stelle']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/stelle-hinzufuegen/vorausfuellen', ['_token' => $tokenText, 'text' => 'Eine Stelle als Entwicklerin']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/stelle-hinzufuegen', ['stelle_hinzufuegen' => [
            'firma' => 'Beispiel GmbH',
            'titel' => 'Entwicklerin',
            'orte' => 'Penzberg',
            'beschreibung' => 'Eine Stelle als Entwicklerin',
            '_token' => $tokenFormular,
        ]]);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, self::getContainer()->get(EntityManagerInterface::class)->getRepository(Stelle::class)->count([]));
    }

    // --- Seite „Konten“ ---

    public function testDerNavigationslinkZeigtDieZahlWartenderKonten(): void
    {
        $this->client->loginUser($this->jobsuchendenAnlegen('admin@example.org', istAdmin: true));
        $this->client->request('GET', '/');
        self::assertSelectorNotExists('.navigation .konten-link .offene-anfragen');

        $this->jobsuchendenAnlegen('anna@example.org', zugelassen: false);
        $this->jobsuchendenAnlegen('bert@example.org', zugelassen: false);
        $carl = $this->jobsuchendenAnlegen('carl@example.org', zugelassen: false);
        $this->loeschungBeantragen($carl);

        $this->client->request('GET', '/');
        self::assertSelectorTextSame('.navigation .konten-link .offene-anfragen', '2');
    }

    /**
     * Gibt es zugleich wartende Konten und offene Anfragen der KI-Freigabe (#197), steht am Link die Summe.
     */
    public function testDerNavigationslinkZaehltWartendeKontenUndOffeneKiAnfragenZusammen(): void
    {
        $this->client->loginUser($this->jobsuchendenAnlegen('admin@example.org', istAdmin: true));
        $this->jobsuchendenAnlegen('anna@example.org', zugelassen: false);
        $this->jobsuchendenAnlegen('bert@example.org', zugelassen: false);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        foreach (['carl@example.org', 'dora@example.org', 'emil@example.org'] as $email) {
            $em->persist(new KiFreigabeAnfrage($this->jobsuchendenAnlegen($email), new \DateTimeImmutable('2026-12-10 10:00:00')));
        }
        $em->flush();

        $this->client->request('GET', '/');

        self::assertSelectorTextSame('.navigation .konten-link .offene-anfragen', '5');
    }

    /**
     * Jeder Admin gilt als zugelassen (#198), auch einer ohne „zugelassen am“, etwa nach einer Ernennung über die
     * Datenbank: Er wartet nicht, steht in der Liste, zählt nicht am Link und lässt sich nicht ablehnen.
     */
    public function testEinAdminOhneZulassungGiltAlsZugelassen(): void
    {
        $this->client->loginUser($this->jobsuchendenAnlegen('admin@example.org', istAdmin: true));
        $zweiter = $this->jobsuchendenAnlegen('zweiter-admin@example.org', istAdmin: true, zugelassen: false);

        $crawler = $this->client->request('GET', '/konten');

        self::assertSelectorNotExists('.navigation .konten-link .offene-anfragen');
        self::assertSelectorExists('#keine-wartenden');
        $liste = $crawler->filter('tr[data-email]')->each(static fn ($tr): string => (string) $tr->attr('data-email'));
        self::assertSame(['admin@example.org', 'zweiter-admin@example.org'], $liste);

        $this->client->request('GET', '/konten/'.$zweiter->getId().'/ablehnen');
        self::assertResponseStatusCodeSame(404);
        self::assertNotNull($this->repository()->findeMitEmail('zweiter-admin@example.org'));
    }

    public function testAbschnittWartenAufZulassungListetNurWartendeKontenAusserhalbDerLoeschfrist(): void
    {
        $this->client->loginUser($this->jobsuchendenAnlegen('admin@example.org', istAdmin: true));
        $crawler = $this->client->request('GET', '/konten');
        self::assertSelectorTextContains('#keine-wartenden', 'Zurzeit wartet kein Konto auf die Zulassung.');

        $anna = $this->jobsuchendenAnlegen('anna@example.org', zugelassen: false);
        $this->jobsuchendenAnlegen('bert@example.org');
        $carl = $this->jobsuchendenAnlegen('carl@example.org', zugelassen: false);
        $this->loeschungBeantragen($carl);

        $crawler = $this->client->request('GET', '/konten');

        self::assertSelectorNotExists('#keine-wartenden');
        $zeilen = $crawler->filter('#wartende-konten tbody tr');
        self::assertCount(1, $zeilen);
        $zeile = $crawler->filter('#wartend-'.$anna->getId());
        self::assertSame('anna@example.org', $zeile->filter('[data-spalte="E-Mail"]')->text());
        self::assertSame($anna->getRegistriertAm()->format('d.m.Y H:i'), $zeile->filter('[data-spalte="Registriert am"]')->text());
        self::assertSame($anna->getBestaetigtAm()?->format('d.m.Y H:i'), $zeile->filter('[data-spalte="E-Mail bestätigt am"]')->text());
        self::assertCount(1, $zeile->selectButton('Zulassen'));
        self::assertCount(1, $zeile->selectLink('Ablehnen'));

        // Die Liste aus #195 zeigt nur zugelassene Konten.
        $liste = $crawler->filter('tr[data-email]')->each(static fn ($tr): string => (string) $tr->attr('data-email'));
        self::assertSame(['admin@example.org', 'bert@example.org'], $liste);
    }

    public function testZulassenSetztZugelassenAmUndSchicktDemJobsuchendenEineMail(): void
    {
        $this->client->loginUser($this->jobsuchendenAnlegen('admin@example.org', istAdmin: true));
        $anna = $this->jobsuchendenAnlegen('anna@example.org', zugelassen: false);

        $crawler = $this->client->request('GET', '/konten');
        $this->client->submit($crawler->filter('#wartend-'.$anna->getId())->selectButton('Zulassen')->form());

        self::assertResponseRedirects('/konten#warten-auf-zulassung', 303);
        self::assertQueuedEmailCount(1);
        $mail = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $mail);
        self::assertSame('anna@example.org', $mail->getTo()[0]->getAddress());
        self::assertSame('Jobfinder: Dein Konto ist zugelassen', $mail->getSubject());
        self::assertStringContainsString('http://localhost:8080/', (string) $mail->getTextBody());
        self::assertTrue($this->geladen('anna@example.org')->istZugelassen());

        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.erfolg', 'anna@example.org ist zugelassen. Der Jobsuchende bekommt eine Mail.');
        self::assertSelectorTextContains('#keine-wartenden', 'Zurzeit wartet kein Konto');
    }

    public function testAblehnenFragtEinmalNachUndLoeschtDasKontoSofortEndgueltig(): void
    {
        $this->client->loginUser($this->jobsuchendenAnlegen('admin@example.org', istAdmin: true));
        $anna = $this->jobsuchendenAnlegen('anna@example.org', zugelassen: false);

        $crawler = $this->client->request('GET', '/konten');
        $this->client->click($crawler->filter('#wartend-'.$anna->getId())->selectLink('Ablehnen')->link());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Konto ablehnen');
        self::assertSelectorTextContains('.karte', 'anna@example.org');
        self::assertNotNull($this->repository()->findeMitEmail('anna@example.org'), 'Die Rückfrage allein löscht nichts.');

        $this->client->submitForm('Ja, endgültig ablehnen');

        self::assertResponseRedirects('/konten#warten-auf-zulassung', 303);
        self::assertNull($this->repository()->findeMitEmail('anna@example.org'), 'sofort endgültig gelöscht, ohne Löschfrist');
        self::assertQueuedEmailCount(1);
        $mail = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $mail);
        self::assertSame('anna@example.org', $mail->getTo()[0]->getAddress());
        self::assertSame('Jobfinder: Dein Konto wurde nicht zugelassen', $mail->getSubject());
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.erfolg', 'anna@example.org ist abgelehnt und endgültig gelöscht.');

        // Die Adresse ist wieder frei.
        $this->jobsuchendenAnlegen('anna@example.org');
        self::assertNotNull($this->repository()->findeMitEmail('anna@example.org'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function aktionen(): iterable
    {
        yield 'zulassen' => ['zulassen'];
        yield 'ablehnen' => ['ablehnen'];
    }

    #[DataProvider('aktionen')]
    public function testOhneGueltigesCsrfTokenGibtEs403(string $aktion): void
    {
        $this->client->loginUser($this->jobsuchendenAnlegen('admin@example.org', istAdmin: true));
        $anna = $this->jobsuchendenAnlegen('anna@example.org', zugelassen: false);

        $this->client->request('POST', '/konten/'.$anna->getId().'/'.$aktion, ['_token' => 'falsch']);

        self::assertResponseStatusCodeSame(403);
        self::assertTrue($this->geladen('anna@example.org')->istWartend());
    }

    #[DataProvider('aktionen')]
    public function testNurAdminsLassenZuOderLehnenAb(string $aktion): void
    {
        $this->client->loginUser($this->jobsuchendenAnlegen('nutzer@example.org'));
        $anna = $this->jobsuchendenAnlegen('anna@example.org', zugelassen: false);

        $this->client->request('POST', '/konten/'.$anna->getId().'/'.$aktion);

        self::assertResponseStatusCodeSame(403);
        self::assertTrue($this->geladen('anna@example.org')->istWartend());
    }

    public function testOhneMailversandLassenSichKontenZulassenUndAblehnenUndDieSeiteSagtEs(): void
    {
        self::getContainer()->set(Mailversand::class, new MailversandAttrappe(eingerichtet: false));
        $this->client->loginUser($this->jobsuchendenAnlegen('admin@example.org', istAdmin: true));
        $anna = $this->jobsuchendenAnlegen('anna@example.org', zugelassen: false);
        $bert = $this->jobsuchendenAnlegen('bert@example.org', zugelassen: false);

        $crawler = $this->client->request('GET', '/konten');
        $this->client->submit($crawler->filter('#wartend-'.$anna->getId())->selectButton('Zulassen')->form());
        self::assertQueuedEmailCount(0);
        self::assertEmailCount(0);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.erfolg', 'deshalb ging keine Mail an den Jobsuchenden raus');

        $this->client->request('GET', '/konten/'.$bert->getId().'/ablehnen');
        $this->client->submitForm('Ja, endgültig ablehnen');
        self::assertQueuedEmailCount(0);
        self::assertEmailCount(0);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.erfolg', 'deshalb ging keine Mail an den Jobsuchenden raus');

        self::assertTrue($this->geladen('anna@example.org')->istZugelassen());
        self::assertNull($this->repository()->findeMitEmail('bert@example.org'));
    }

    private function wartendAnmelden(string $email): Jobsuchender
    {
        $jobsuchender = $this->jobsuchendenAnlegen($email, zugelassen: false);
        $this->client->loginUser($jobsuchender);

        return $jobsuchender;
    }

    private function loeschungBeantragen(Jobsuchender $jobsuchender): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $verwaltet = $em->find(Jobsuchender::class, $jobsuchender->getId());
        self::assertNotNull($verwaltet);
        $verwaltet->loeschungBeantragen(new \DateTimeImmutable());
        $em->flush();
    }

    private function zulassung(): Zulassung
    {
        return self::getContainer()->get(Zulassung::class);
    }

    private function repository(): JobsuchenderRepository
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        return self::getContainer()->get(JobsuchenderRepository::class);
    }

    private function geladen(string $email): Jobsuchender
    {
        $jobsuchender = $this->repository()->findeMitEmail($email);
        self::assertNotNull($jobsuchender);

        return $jobsuchender;
    }
}
