<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Jobsuchender;
use App\Entity\RemoteModus;
use App\Entity\Suchprofil;
use App\Message\NeuesSichten;
use App\Repository\SuchprofilRepository;
use App\Tests\AsyncNachrichten;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class SuchprofilControllerTest extends WebTestCase
{
    use AsyncNachrichten;
    use TestzustandZuruecksetzen;
    use JobsuchendeAnlegen;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    public function testOhneAnmeldungGehtEsZurAnmeldung(): void
    {
        $this->client->request('GET', '/suchprofile');

        self::assertResponseRedirects('/anmelden');
    }

    public function testLeereListeVerweistAufsAnlegen(): void
    {
        $this->anmelden('nutzer@example.org');

        $this->client->request('GET', '/suchprofile');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Suchprofile');
        self::assertSelectorExists('#keine-suchprofile');
        self::assertSelectorExists('a[href="/suchprofile/neu"]');
        self::assertSelectorExists('nav a[href="/suchprofile"]');
    }

    public function testAnlegenMitAllenFeldernZeigtDasSuchprofilInDerListe(): void
    {
        $jobsuchender = $this->anmelden('nutzer@example.org');
        $this->wohnortSetzen($jobsuchender, 'Penzberg', 47.7529, 11.3766);

        $this->absenden('/suchprofile/neu', [
            'name' => 'Symfony im Oberland',
            'keywords' => "Symfony\n  PHP   Entwickler \n\nsymfony",
            'ausschlussKeywords' => "Senior\nLead",
            'remoteModus' => 'remote_oder_hybrid',
            'umkreisKm' => '30',
            'mindestgehalt' => '52000',
            'vermittlerAusschliessen' => true,
            'ausgeschlosseneFirmen' => "Muster GmbH\nBeispiel AG",
            'ausgeschlosseneBranchen' => 'Zeitarbeit',
        ]);

        self::assertResponseRedirects('/suchprofile', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.erfolg', '„Symfony im Oberland“ ist angelegt');
        $karte = '#suchprofil-1';
        self::assertSelectorTextContains($karte.' h2', 'Symfony im Oberland');
        self::assertSelectorTextContains($karte.' .etikett', 'aktiv');
        self::assertSelectorTextContains($karte, 'Symfony, PHP Entwickler');
        self::assertSelectorTextContains($karte, 'Senior, Lead');
        self::assertSelectorTextContains($karte, '30 km um Penzberg');
        self::assertSelectorTextContains($karte, 'remote oder hybrid');
        self::assertSelectorTextContains($karte, '52.000 €');
        self::assertSelectorTextContains($karte, 'ausgeschlossen');
        self::assertSelectorTextContains($karte, 'Muster GmbH, Beispiel AG');
        self::assertSelectorTextContains($karte, 'Zeitarbeit');
        self::assertSelectorNotExists('#wohnort-fehlt');

        $profil = $this->einziges();
        self::assertSame(['Symfony', 'PHP Entwickler'], $profil->getKeywords());
        self::assertSame(['Muster GmbH', 'Beispiel AG'], $profil->getAusgeschlosseneFirmen());
        self::assertSame(RemoteModus::RemoteOderHybrid, $profil->getRemoteModus());
        self::assertSame(30, $profil->getUmkreisKm());
    }

    public function testNeuesFormularIstAktivUndOhneVermittlerausschluss(): void
    {
        $this->anmelden('nutzer@example.org');

        $crawler = $this->client->request('GET', '/suchprofile/neu');

        self::assertResponseIsSuccessful();
        self::assertSame('checked', $crawler->filter('input[name="suchprofil[aktiv]"]')->attr('checked'));
        self::assertNull($crawler->filter('input[name="suchprofil[vermittlerAusschliessen]"]')->attr('checked'));
        self::assertSame('checked', $crawler->filter('input[name="suchprofil[inTagesmail]"]')->attr('checked'), 'Treffer in die Tagesmail, Standard an (#268)');
        self::assertSelectorTextContains('label[for="suchprofil_inTagesmail"]', 'Treffer in die Tagesmail');
        self::assertSame('egal', $crawler->filter('input[name="suchprofil[remoteModus]"][checked]')->attr('value'));
        self::assertSame(
            ['egal', 'nur_remote', 'remote_oder_hybrid'],
            $crawler->filter('input[name="suchprofil[remoteModus]"]')->each(static fn ($eingabe): string => (string) $eingabe->attr('value')),
        );
    }

    /**
     * #268: Das Häkchen „Treffer in die Tagesmail“ lässt sich abwählen und wieder setzen; die Liste zeigt es.
     */
    public function testHaekchenTrefferInDieTagesmail(): void
    {
        $this->anmelden('nutzer@example.org');
        $this->absenden('/suchprofile/neu', self::gueltig());
        self::assertTrue($this->einziges()->istInTagesmail(), 'neue Suchprofile sind an');
        $this->client->followRedirect();
        self::assertSelectorTextContains('#suchprofil-1 .tagesmail', 'Treffer kommen in die Tagesmail');

        $this->absenden('/suchprofile/1/bearbeiten', ['inTagesmail' => false]);

        self::assertResponseRedirects('/suchprofile', 303);
        self::assertFalse($this->einziges()->istInTagesmail());
        self::assertTrue($this->einziges()->istAktiv(), 'aktiv bleibt');
        $this->client->followRedirect();
        self::assertSelectorTextContains('#suchprofil-1 .tagesmail', 'von der Tagesmail ausgenommen');
        self::assertNull($this->client->request('GET', '/suchprofile/1/bearbeiten')->filter('input[name="suchprofil[inTagesmail]"]')->attr('checked'));

        $this->absenden('/suchprofile/1/bearbeiten', ['inTagesmail' => true]);
        self::assertTrue($this->einziges()->istInTagesmail());
    }

    public function testFormularHatKeinOrtsfeld(): void
    {
        $this->anmelden('nutzer@example.org');

        $crawler = $this->client->request('GET', '/suchprofile/neu');

        self::assertCount(0, $crawler->filter('[name="suchprofil[ort]"]'));
        self::assertCount(1, $crawler->filter('input[name="suchprofil[umkreisKm]"]'));
        self::assertSelectorTextContains('form.formular', 'Um deinen Wohnort');
    }

    public function testEinGesendetesOrtsfeldWirdAbgelehnt(): void
    {
        $this->anmelden('nutzer@example.org');
        $crawler = $this->client->request('GET', '/suchprofile/neu');
        $token = (string) $crawler->filter('input[name="suchprofil[_token]"]')->attr('value');

        $this->client->request('POST', '/suchprofile/neu', ['suchprofil' => self::gueltig(['ort' => 'Penzberg', '_token' => $token])]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form.formular', 'zusätzlichen Felder');
        self::assertSame(0, $this->anzahl());
    }

    public function testNurRemoteSpeichertKeinenUmkreis(): void
    {
        $jobsuchender = $this->anmelden('nutzer@example.org');
        $this->wohnortSetzen($jobsuchender, 'Penzberg', 47.7529, 11.3766);

        $this->absenden('/suchprofile/neu', [
            'name' => 'Remote', 'keywords' => 'Symfony', 'remoteModus' => 'nur_remote', 'umkreisKm' => '30',
        ]);
        self::assertResponseRedirects('/suchprofile', 303);
        $this->client->followRedirect();

        self::assertSelectorTextContains('#suchprofil-1', 'nur remote');
        self::assertSelectorTextNotContains('#suchprofil-1', 'km um');
        self::assertNull($this->einziges()->getUmkreisKm());
    }

    public function testNurRemoteGehtAuchOhneUmkreis(): void
    {
        $this->anmelden('nutzer@example.org');

        $this->absenden('/suchprofile/neu', self::gueltig(['remoteModus' => 'nur_remote', 'umkreisKm' => '']));

        self::assertResponseRedirects('/suchprofile', 303);
        self::assertNull($this->einziges()->getUmkreisKm());
    }

    /**
     * @return iterable<string, array{?string, ?float, string}>
     */
    public static function wohnortOhneKoordinaten(): iterable
    {
        yield 'kein Wohnort eingetragen' => [null, null, 'Du hast noch keinen Wohnort eingetragen.'];
        yield 'Wohnort nicht gefunden' => ['Xyzzy', null, 'Dein Wohnort „Xyzzy“ wurde nicht gefunden.'];
    }

    #[DataProvider('wohnortOhneKoordinaten')]
    public function testOhneGefundenenWohnortWeistDieSeiteAufDeutschlandweiteAbfragenHin(?string $wohnort, ?float $lat, string $grund): void
    {
        $jobsuchender = $this->anmelden('nutzer@example.org');
        $this->wohnortSetzen($jobsuchender, $wohnort, $lat, $lat);

        $this->client->request('GET', '/suchprofile');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#wohnort-fehlt', $grund);
        self::assertSelectorTextContains('#wohnort-fehlt', 'deutschlandweit');
        self::assertSelectorExists('#wohnort-fehlt a[href="/kandidatenprofil"]');
    }

    public function testMitGefundenemWohnortGibtEsKeinenHinweis(): void
    {
        $jobsuchender = $this->anmelden('nutzer@example.org');
        $this->wohnortSetzen($jobsuchender, 'Penzberg', 47.7529, 11.3766);

        $this->client->request('GET', '/suchprofile');

        self::assertSelectorNotExists('#wohnort-fehlt');
    }

    public function testUmkreisOhneGefundenenWohnort(): void
    {
        $this->anmelden('nutzer@example.org');
        $this->absenden('/suchprofile/neu', self::gueltig());
        $this->client->followRedirect();

        self::assertSelectorTextContains('#suchprofil-1', '30 km um den Wohnort');
    }

    /**
     * @return iterable<string, array{array<string, string>, string, string}>
     */
    public static function ungueltigeEingaben(): iterable
    {
        yield 'Name fehlt' => [['name' => ''], 'name', 'Gib dem Suchprofil einen Namen.'];
        yield 'kein Keyword' => [['keywords' => " \n "], 'keywords', 'Gib mindestens ein Keyword an.'];
        yield 'Umkreis fehlt' => [['umkreisKm' => ''], 'umkreisKm', 'Gib einen Umkreis größer als 0 km an oder wähle „nur remote“.'];
        yield 'Umkreis 0' => [['umkreisKm' => '0'], 'umkreisKm', 'Gib einen Umkreis größer als 0 km an oder wähle „nur remote“.'];
        yield 'Umkreis fehlt bei remote oder hybrid' => [['remoteModus' => 'remote_oder_hybrid', 'umkreisKm' => ''], 'umkreisKm', 'Gib einen Umkreis größer als 0 km an oder wähle „nur remote“.'];
        yield 'Umkreis keine Zahl' => [['umkreisKm' => 'weit'], 'umkreisKm', 'Gib den Umkreis als ganze Zahl an.'];
        yield 'Mindestgehalt negativ' => [['mindestgehalt' => '-100'], 'mindestgehalt', 'Das Mindestgehalt darf nicht negativ sein.'];
    }

    /**
     * @param array<string, string> $aenderung
     */
    #[DataProvider('ungueltigeEingaben')]
    public function testUngueltigeEingabeWirdNichtGespeichert(array $aenderung, string $feld, string $meldung): void
    {
        $this->anmelden('nutzer@example.org');

        $this->absenden('/suchprofile/neu', self::gueltig($aenderung));

        self::assertResponseStatusCodeSame(422);
        $zeile = $this->client->getCrawler()->filter('#suchprofil_'.$feld)->ancestors()->first();
        self::assertSame([$meldung], $zeile->filter('ul li')->each(static fn ($li): string => $li->text()));
        self::assertSame(0, $this->anzahl());
    }

    public function testBearbeitenZeigtGespeicherteWerteUndSpeichertAenderungen(): void
    {
        $jobsuchender = $this->anmelden('nutzer@example.org');
        $this->absenden('/suchprofile/neu', self::gueltig(['ausschlussKeywords' => "Senior\nLead"]));
        $id = $this->einziges()->getId();

        $crawler = $this->client->request('GET', '/suchprofile/'.$id.'/bearbeiten');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Suchprofil bearbeiten');
        self::assertSame("Senior\nLead", $crawler->filter('textarea[name="suchprofil[ausschlussKeywords]"]')->text(normalizeWhitespace: false));
        self::assertSame('30', $crawler->filter('input[name="suchprofil[umkreisKm]"]')->attr('value'));

        $this->client->submitForm('Speichern', [
            'suchprofil[name]' => 'Umbenannt',
            'suchprofil[keywords]' => "Shopware\nTYPO3",
            'suchprofil[umkreisKm]' => '50',
        ]);

        self::assertResponseRedirects('/suchprofile', 303);
        $profil = $this->einziges();
        self::assertSame('Umbenannt', $profil->getName());
        self::assertSame(['Shopware', 'TYPO3'], $profil->getKeywords());
        self::assertSame(['Senior', 'Lead'], $profil->getAusschlussKeywords());
        self::assertSame(50, $profil->getUmkreisKm());
        self::assertSame($jobsuchender->getId(), $profil->getJobsuchender()->getId());
    }

    public function testDeaktivierenUndAktivieren(): void
    {
        $this->anmelden('nutzer@example.org');
        $this->absenden('/suchprofile/neu', self::gueltig());
        $this->client->followRedirect();

        $this->client->submitForm('Deaktivieren');
        self::assertResponseRedirects('/suchprofile', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.erfolg', 'ist jetzt inaktiv');
        self::assertSelectorTextContains('#suchprofil-1 .etikett', 'inaktiv');
        self::assertFalse($this->einziges()->istAktiv());

        $this->client->submitForm('Aktivieren');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.erfolg', 'ist jetzt aktiv');
        self::assertTrue($this->einziges()->istAktiv());
    }

    public function testLoeschen(): void
    {
        $this->anmelden('nutzer@example.org');
        $this->absenden('/suchprofile/neu', self::gueltig());
        $crawler = $this->client->followRedirect();

        self::assertStringContainsString('endgültig löschen', (string) $crawler->filter('form[action$="/loeschen"]')->attr('data-turbo-confirm'));
        $this->client->submitForm('Löschen');

        self::assertResponseRedirects('/suchprofile', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.erfolg', 'ist gelöscht');
        self::assertSelectorExists('#keine-suchprofile');
        self::assertSame(0, $this->anzahl());
    }

    public function testJedeAenderungStoesstNeuesSichtenAnUndSagtEsInDerMeldung(): void
    {
        $jobsuchender = $this->anmelden('nutzer@example.org');
        $anderer = $this->jobsuchendenAnlegen('andere@example.org');
        $neuesSichten = fn (): array => array_map(static fn (NeuesSichten $n): int => $n->jobsuchenderId, $this->asyncNachrichten(NeuesSichten::class));

        $this->absenden('/suchprofile/neu', self::gueltig());
        self::assertSame([$jobsuchender->getId()], $neuesSichten());
        $this->meldungZeigtNeuesSichten('„Symfony im Oberland“ ist angelegt');

        $this->absenden('/suchprofile/'.$this->einziges()->getId().'/bearbeiten', ['keywords' => 'Java']);
        self::assertResponseRedirects('/suchprofile', 303);
        self::assertCount(2, $neuesSichten());
        $this->meldungZeigtNeuesSichten('„Symfony im Oberland“ ist gespeichert');

        $this->client->submitForm('Deaktivieren');
        self::assertCount(3, $neuesSichten());
        $this->meldungZeigtNeuesSichten('ist jetzt inaktiv');

        $this->client->submitForm('Aktivieren');
        self::assertCount(4, $neuesSichten());
        $this->meldungZeigtNeuesSichten('ist jetzt aktiv');

        $this->client->submitForm('Löschen');
        self::assertCount(5, $neuesSichten());
        $this->meldungZeigtNeuesSichten('ist gelöscht');

        self::assertNotContains($anderer->getId(), $neuesSichten());
        self::assertSame([$jobsuchender->getId()], array_values(array_unique($neuesSichten())));
    }

    public function testOhneGespeicherteAenderungKeinNeuesSichten(): void
    {
        $this->anmelden('nutzer@example.org');
        $this->absenden('/suchprofile/neu', self::gueltig(['keywords' => '']));
        self::assertResponseStatusCodeSame(422);
        $this->absenden('/suchprofile/neu', self::gueltig());
        $id = $this->einziges()->getId();
        $vorher = \count($this->asyncNachrichten(NeuesSichten::class));

        $this->client->request('GET', '/suchprofile/'.$id.'/bearbeiten');
        $this->absenden('/suchprofile/'.$id.'/bearbeiten', ['umkreisKm' => '0']);
        self::assertResponseStatusCodeSame(422);
        $this->client->request('POST', '/suchprofile/'.$id.'/umschalten', ['_token' => 'falsch']);
        $this->client->request('POST', '/suchprofile/'.$id.'/loeschen', ['_token' => 'falsch']);

        self::assertCount($vorher, $this->asyncNachrichten(NeuesSichten::class));
    }

    public function testUmschaltenUndLoeschenBrauchenGueltigesCsrfToken(): void
    {
        $this->anmelden('nutzer@example.org');
        $this->absenden('/suchprofile/neu', self::gueltig());
        $id = $this->einziges()->getId();

        $this->client->request('POST', '/suchprofile/'.$id.'/umschalten', ['_token' => 'falsch']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/suchprofile/'.$id.'/loeschen', ['_token' => 'falsch']);
        self::assertResponseStatusCodeSame(403);

        self::assertTrue($this->einziges()->istAktiv());
    }

    public function testJederSiehtUndBearbeitetNurSeineEigenenSuchprofile(): void
    {
        $this->anmelden('anna@example.org');
        $this->absenden('/suchprofile/neu', self::gueltig(['name' => 'Annas Suche']));
        $annasId = $this->einziges()->getId();
        $this->client->request('GET', '/suchprofile');
        $umschaltenToken = (string) $this->client->getCrawler()->filter('form[action$="/umschalten"] input[name="_token"]')->attr('value');
        $loeschenToken = (string) $this->client->getCrawler()->filter('form[action$="/loeschen"] input[name="_token"]')->attr('value');

        $this->anmelden('bernd@example.org');
        $this->absenden('/suchprofile/neu', self::gueltig(['name' => 'Bernds Suche']));
        $this->client->followRedirect();

        self::assertSelectorTextContains('main', 'Bernds Suche');
        self::assertSelectorTextNotContains('main', 'Annas Suche');

        $this->client->request('GET', '/suchprofile/'.$annasId.'/bearbeiten');
        self::assertResponseStatusCodeSame(404);
        $this->client->request('POST', '/suchprofile/'.$annasId.'/bearbeiten', ['suchprofil' => self::gueltig(['name' => 'Übernommen'])]);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('POST', '/suchprofile/'.$annasId.'/umschalten', ['_token' => $umschaltenToken]);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('POST', '/suchprofile/'.$annasId.'/loeschen', ['_token' => $loeschenToken]);
        self::assertResponseStatusCodeSame(404);

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        $anna = $em->find(Suchprofil::class, $annasId);
        self::assertInstanceOf(Suchprofil::class, $anna);
        self::assertSame('Annas Suche', $anna->getName());
        self::assertTrue($anna->istAktiv());
        self::assertSame(2, $this->anzahl());
    }

    /**
     * @param array<string, string> $aenderung
     *
     * @return array<string, string>
     */
    private static function gueltig(array $aenderung = []): array
    {
        return array_merge([
            'name' => 'Symfony im Oberland',
            'keywords' => 'Symfony',
            'remoteModus' => 'egal',
            'umkreisKm' => '30',
            'mindestgehalt' => '',
        ], $aenderung);
    }

    /**
     * Füllt das Formular auf der Seite aus und schickt es mit gültigem CSRF-Token ab.
     *
     * @param array<string, string|bool> $felder
     */
    private function absenden(string $url, array $felder): void
    {
        $crawler = $this->client->request('GET', $url);
        $formular = $crawler->selectButton('Speichern')->form();
        foreach ($felder as $feld => $wert) {
            $eingabe = $formular['suchprofil['.$feld.']'];
            if (\is_bool($wert)) {
                \assert($eingabe instanceof \Symfony\Component\DomCrawler\Field\ChoiceFormField);
                $wert ? $eingabe->tick() : $eingabe->untick();
            } else {
                \assert($eingabe instanceof \Symfony\Component\DomCrawler\Field\FormField);
                $eingabe->setValue($wert);
            }
        }
        $this->client->submit($formular);
    }

    /**
     * Meldet einen neuen Jobsuchenden an.
     */
    private function anmelden(string $email): Jobsuchender
    {
        $jobsuchender = $this->jobsuchendenAnlegen($email);
        $this->client->disableReboot();
        $this->client->loginUser($jobsuchender);

        return $jobsuchender;
    }

    /**
     * Folgt der Weiterleitung nach dem Speichern und prüft, dass die Meldung das neue Sichten ankündigt.
     */
    private function meldungZeigtNeuesSichten(string $meldung): void
    {
        self::assertResponseRedirects('/suchprofile', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.erfolg', $meldung);
        self::assertSelectorTextContains('.hinweis.erfolg', 'Deine Stellen werden neu gesichtet.');
    }

    private function einziges(): Suchprofil
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $profile = self::getContainer()->get(SuchprofilRepository::class)->findAll();
        self::assertCount(1, $profile);

        return $profile[0];
    }

    private function anzahl(): int
    {
        return self::getContainer()->get(SuchprofilRepository::class)->count([]);
    }
}
