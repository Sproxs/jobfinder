<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Ansprechpartner;
use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Repository\AnsprechpartnerRepository;
use App\Service\Ansprechpartner\AnsprechpartnerAngaben;
use App\Service\Ansprechpartner\Ansprechpartnerverwaltung;
use App\Service\Llm\ApiKeyVerschluesselung;
use App\Service\Sichtung\Sichtungsergebnis;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Ansprechpartner je Treffer (#213, Konzept § 4.11): anlegen, bearbeiten und löschen in der Detailansicht, nur
 * verschlüsselt in der Datenbank, Mail und Telefon als Link, nur an eigenen Treffern.
 */
final class AnsprechpartnerControllerTest extends WebTestCase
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

    public function testOhneAnsprechpartnerStehtEinHinweisUndDasFormularZumAnlegen(): void
    {
        $treffer = $this->trefferAnlegen($this->anmelden('anna@example.org'));

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());

        self::assertResponseIsSuccessful();
        self::assertSame('Noch keine Ansprechpartner.', trim($crawler->filter('#ansprechpartner-leer')->text()));
        $formular = $crawler->filter('#ansprechpartner form.ansprechpartner-formular');
        self::assertSame('/treffer/'.$treffer->getId().'/ansprechpartner', $formular->attr('action'));
        self::assertCount(1, $formular->filter('input[name="ansprechpartner[name]"]'));
        self::assertCount(1, $formular->filter('input[name="ansprechpartner[rolle]"]'));
        self::assertSame('email', $formular->filter('input[name="ansprechpartner[email]"]')->attr('type'));
        self::assertSame('tel', $formular->filter('input[name="ansprechpartner[telefon]"]')->attr('type'));
    }

    public function testAnsprechpartnerMitAllenAngabenAnlegenMitMailUndTelefonAlsLink(): void
    {
        $treffer = $this->trefferAnlegen($this->anmelden('anna@example.org'));

        $this->anlegen($treffer, [
            'name' => 'Erika Muster',
            'rolle' => 'Teamleitung Entwicklung',
            'email' => 'erika.muster@example.org',
            'telefon' => '+49 (821) 123-45 67',
        ]);

        self::assertResponseRedirects('/treffer/'.$treffer->getId().'#ansprechpartner', 303);
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.erfolg', 'Ansprechpartner „Erika Muster“ ist angelegt.');
        $eintrag = $crawler->filter('#ansprechpartner .ansprechpartner');
        self::assertCount(1, $eintrag);
        self::assertSame('Erika Muster', trim($eintrag->filter('.ansprechpartner-name')->text()));
        self::assertSame('Teamleitung Entwicklung', trim($eintrag->filter('.ansprechpartner-rolle')->text()));
        $mail = $eintrag->filter('a.ansprechpartner-email');
        self::assertSame('mailto:erika.muster@example.org', $mail->attr('href'));
        self::assertSame('erika.muster@example.org', trim($mail->text()));
        $telefon = $eintrag->filter('a.ansprechpartner-telefon');
        self::assertSame('tel:+498211234567', $telefon->attr('href'));
        self::assertSame('+49 (821) 123-45 67', trim($telefon->text()));

        $angaben = $this->verwaltung()->angaben($this->einzigerAnsprechpartner());
        self::assertSame('Erika Muster', $angaben->name);
        self::assertSame('Teamleitung Entwicklung', $angaben->rolle);
        self::assertSame('erika.muster@example.org', $angaben->email);
        self::assertSame('+49 (821) 123-45 67', $angaben->telefon);
        self::assertSame($treffer->getId(), $this->einzigerAnsprechpartner()->getSichtung()->getId());
        self::assertEquals(new \DateTimeImmutable(self::JETZT), $this->einzigerAnsprechpartner()->getErstelltAm());
    }

    public function testNameUndMailUndTelefonStehenNurVerschluesseltInDerDatenbank(): void
    {
        $treffer = $this->trefferAnlegen($this->anmelden('anna@example.org'));

        $this->anlegen($treffer, [
            'name' => 'Erika Muster',
            'rolle' => 'Personalreferentin',
            'email' => 'erika.muster@example.org',
            'telefon' => '0821 1234567',
        ]);

        $zeilen = $this->db()->fetchAllAssociative('SELECT * FROM ansprechpartner');
        self::assertCount(1, $zeilen);
        $roh = implode("\n", array_map(static fn (mixed $wert): string => \is_scalar($wert) ? (string) $wert : '', $zeilen[0]));
        foreach (['Erika', 'Muster', 'Personalreferentin', 'erika.muster', 'example.org', '1234567'] as $klartext) {
            self::assertStringNotContainsString($klartext, $roh);
        }
        $verschluesselung = self::getContainer()->get(ApiKeyVerschluesselung::class);
        foreach (['name' => 'Erika Muster', 'rolle' => 'Personalreferentin', 'email' => 'erika.muster@example.org', 'telefon' => '0821 1234567'] as $spalte => $klartext) {
            self::assertIsString($zeilen[0][$spalte]);
            self::assertSame($klartext, $verschluesselung->entschluesseln($zeilen[0][$spalte]), $spalte);
        }
    }

    public function testNurDerNameIstPflicht(): void
    {
        $treffer = $this->trefferAnlegen($this->anmelden('anna@example.org'));

        $this->anlegen($treffer, ['name' => '  Max Beispiel  ']);

        $crawler = $this->client->followRedirect();
        $eintrag = $crawler->filter('#ansprechpartner .ansprechpartner');
        self::assertSame('Max Beispiel', trim($eintrag->filter('.ansprechpartner-name')->text()));
        self::assertCount(0, $eintrag->filter('.ansprechpartner-rolle, .ansprechpartner-email, .ansprechpartner-telefon'));
        self::assertSame(['rolle' => null, 'email' => null, 'telefon' => null], $this->db()->fetchAssociative('SELECT rolle, email, telefon FROM ansprechpartner'));
        $angaben = $this->verwaltung()->angaben($this->einzigerAnsprechpartner());
        self::assertSame('Max Beispiel', $angaben->name);
        self::assertNull($angaben->rolle);
        self::assertNull($angaben->email);
        self::assertNull($angaben->telefon);
    }

    public function testOhneNameUndMitUngueltigerMailOderTelefonnummerAbgelehnt(): void
    {
        $treffer = $this->trefferAnlegen($this->anmelden('anna@example.org'));

        $this->anlegen($treffer, ['name' => '   ', 'rolle' => 'Recruiting']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.ansprechpartner-formular', 'Gib einen Namen an.');

        $this->anlegen($treffer, ['name' => 'Erika Muster', 'email' => 'keine-mail']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.ansprechpartner-formular', 'Gib eine gültige E-Mail-Adresse an.');

        $this->anlegen($treffer, ['name' => 'Erika Muster', 'telefon' => 'ruf mich an']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.ansprechpartner-formular', 'Gib eine Telefonnummer aus Ziffern an');

        self::assertSame(0, $this->repository()->count([]));
    }

    public function testMehrereAnsprechpartnerJeTrefferInDerReihenfolgeDesAnlegens(): void
    {
        $treffer = $this->trefferAnlegen($this->anmelden('anna@example.org'));
        $this->ansprechpartnerAnlegen($treffer, 'Zora Zett');
        $this->ansprechpartnerAnlegen($treffer, 'Anton Ah');

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());

        self::assertSame(
            ['Zora Zett', 'Anton Ah'],
            $crawler->filter('#ansprechpartner .ansprechpartner-name')->each(static fn (Crawler $name): string => trim($name->text())),
        );
    }

    public function testAnsprechpartnerBearbeiten(): void
    {
        $treffer = $this->trefferAnlegen($this->anmelden('anna@example.org'));
        $ansprechpartner = $this->ansprechpartnerAnlegen($treffer, 'Erika Muster', 'Recruiting', 'erika@example.org', '0821 1');

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        $crawler = $this->client->click($crawler->filter('#ansprechpartner-'.$ansprechpartner->getId().' a.ansprechpartner-bearbeiten')->link());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Ansprechpartner bearbeiten');
        $formular = $crawler->selectButton('Speichern')->form();
        self::assertSame(
            ['ansprechpartner[name]' => 'Erika Muster', 'ansprechpartner[rolle]' => 'Recruiting', 'ansprechpartner[email]' => 'erika@example.org', 'ansprechpartner[telefon]' => '0821 1'],
            array_intersect_key($formular->getValues(), array_flip(['ansprechpartner[name]', 'ansprechpartner[rolle]', 'ansprechpartner[email]', 'ansprechpartner[telefon]'])),
        );

        $this->client->submit($formular, [
            'ansprechpartner[name]' => 'Erika Beispiel',
            'ansprechpartner[rolle]' => 'Teamleitung',
            'ansprechpartner[email]' => '',
            'ansprechpartner[telefon]' => '',
        ]);

        self::assertResponseRedirects('/treffer/'.$treffer->getId().'#ansprechpartner', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.erfolg', 'Ansprechpartner „Erika Beispiel“ ist gespeichert.');
        $angaben = $this->verwaltung()->angaben($this->einzigerAnsprechpartner());
        self::assertSame('Erika Beispiel', $angaben->name);
        self::assertSame('Teamleitung', $angaben->rolle);
        self::assertNull($angaben->email);
        self::assertNull($angaben->telefon);
    }

    public function testUngueltigeAenderungBleibtUngespeichert(): void
    {
        $treffer = $this->trefferAnlegen($this->anmelden('anna@example.org'));
        $ansprechpartner = $this->ansprechpartnerAnlegen($treffer, 'Erika Muster');

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId().'/ansprechpartner/'.$ansprechpartner->getId().'/bearbeiten');
        $this->client->submit($crawler->selectButton('Speichern')->form(), ['ansprechpartner[name]' => '']);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('Erika Muster', $this->verwaltung()->angaben($this->einzigerAnsprechpartner())->name);
    }

    public function testAnsprechpartnerLoeschen(): void
    {
        $treffer = $this->trefferAnlegen($this->anmelden('anna@example.org'));
        $weg = $this->ansprechpartnerAnlegen($treffer, 'Erika Muster');
        $bleibt = $this->ansprechpartnerAnlegen($treffer, 'Max Beispiel');

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        $loeschen = $crawler->filter('#ansprechpartner-'.$weg->getId().' form.ansprechpartner-loeschen');
        self::assertSame('Ansprechpartner „Erika Muster“ löschen?', $loeschen->attr('data-turbo-confirm'));
        $this->client->submit($loeschen->form());

        self::assertResponseRedirects('/treffer/'.$treffer->getId().'#ansprechpartner', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.erfolg', 'Ansprechpartner „Erika Muster“ ist gelöscht.');
        self::assertSame([$bleibt->getId()], array_map(static fn (Ansprechpartner $a): ?int => $a->getId(), $this->repository()->findAll()));
    }

    public function testFremdeUndUnbekannteIdsErgeben404(): void
    {
        $bernd = $this->jobsuchendenAnlegen('bernd@example.org');
        $berndsTreffer = $this->trefferAnlegen($bernd);
        $berndsAnsprechpartner = $this->ansprechpartnerAnlegen($berndsTreffer, 'Berta Bernd');
        $anna = $this->anmelden('anna@example.org');
        $annasTreffer = $this->trefferAnlegen($anna);
        $annasAnsprechpartner = $this->ansprechpartnerAnlegen($annasTreffer, 'Anna Ah');
        $annasZweiterTreffer = $this->trefferAnlegen($anna, 'Anderer Treffer');
        $crawler = $this->client->request('GET', '/treffer/'.$annasTreffer->getId());
        $token = (string) $crawler->filter('#ansprechpartner-'.$annasAnsprechpartner->getId().' form.ansprechpartner-loeschen input[name="_token"]')->attr('value');
        self::assertStringNotContainsString('Berta Bernd', $crawler->filter('#ansprechpartner')->text());
        $gescheitert = $this->sichtungAnlegen($anna, new Sichtungsergebnis([], []));

        $faelle = [
            [$berndsTreffer->getId(), $berndsAnsprechpartner->getId()],
            [$annasTreffer->getId(), $berndsAnsprechpartner->getId()],
            [$annasZweiterTreffer->getId(), $annasAnsprechpartner->getId()],
            [$annasTreffer->getId(), 999999],
            [$gescheitert->getId(), $annasAnsprechpartner->getId()],
        ];
        foreach ($faelle as [$treffer, $ansprechpartner]) {
            $basis = '/treffer/'.$treffer.'/ansprechpartner/'.$ansprechpartner;
            $this->client->request('GET', $basis.'/bearbeiten');
            self::assertResponseStatusCodeSame(404, $basis);
            $this->client->request('POST', $basis.'/bearbeiten', ['ansprechpartner' => ['name' => 'Fremd']]);
            self::assertResponseStatusCodeSame(404, $basis);
            $this->client->request('POST', $basis.'/loeschen', ['_token' => $token]);
            self::assertResponseStatusCodeSame(404, $basis);
        }
        foreach ([$berndsTreffer->getId(), $gescheitert->getId(), 999999] as $treffer) {
            $this->client->request('POST', '/treffer/'.$treffer.'/ansprechpartner', ['ansprechpartner' => ['name' => 'Fremd']]);
            self::assertResponseStatusCodeSame(404);
        }

        $this->em()->clear();
        self::assertSame(2, $this->repository()->count([]));
        $berndsGespeichert = $this->repository()->find($berndsAnsprechpartner->getId());
        self::assertNotNull($berndsGespeichert);
        self::assertSame('Berta Bernd', $this->verwaltung()->angaben($berndsGespeichert)->name);
    }

    public function testOhneGueltigesCsrfTokenAendertSichNichts(): void
    {
        $treffer = $this->trefferAnlegen($this->anmelden('anna@example.org'));
        $ansprechpartner = $this->ansprechpartnerAnlegen($treffer, 'Erika Muster');
        $basis = '/treffer/'.$treffer->getId().'/ansprechpartner';

        $this->client->request('POST', $basis, ['ansprechpartner' => ['name' => 'Neu', '_token' => 'falsch']]);
        self::assertResponseStatusCodeSame(422);
        $this->client->request('POST', $basis.'/'.$ansprechpartner->getId().'/bearbeiten', ['ansprechpartner' => ['name' => 'Neu', '_token' => 'falsch']]);
        self::assertResponseStatusCodeSame(422);
        $this->client->request('POST', $basis.'/'.$ansprechpartner->getId().'/loeschen', ['_token' => 'falsch']);
        self::assertResponseStatusCodeSame(403);

        self::assertSame('Erika Muster', $this->verwaltung()->angaben($this->einzigerAnsprechpartner())->name);
    }

    public function testOhneServerSchluesselHinweisStattFormularUndKeinAnlegen(): void
    {
        $treffer = $this->trefferAnlegen($this->anmelden('anna@example.org'));
        self::getContainer()->set(ApiKeyVerschluesselung::class, new ApiKeyVerschluesselung(''));

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#ansprechpartner-sperre', 'LLM_KEY_SCHLUESSEL fehlt');
        self::assertCount(0, $crawler->filter('#ansprechpartner form.ansprechpartner-formular'));

        $this->client->request('POST', '/treffer/'.$treffer->getId().'/ansprechpartner', ['ansprechpartner' => ['name' => 'Erika Muster']]);

        self::assertResponseRedirects('/treffer/'.$treffer->getId().'#ansprechpartner', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.fehler', 'Ansprechpartner lassen sich nicht speichern');
        self::assertSame(0, $this->repository()->count([]));
    }

    public function testNichtEntschluesselbarHinweisStattFehlerUndNurLoeschen(): void
    {
        $treffer = $this->trefferAnlegen($this->anmelden('anna@example.org'));
        $ansprechpartner = $this->ansprechpartnerAnlegen($treffer, 'Erika Muster', email: 'erika@example.org');
        $this->db()->executeStatement("UPDATE ansprechpartner SET name = 'kaputt'");
        $this->em()->clear();

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());

        self::assertResponseIsSuccessful();
        $zeile = $crawler->filter('#ansprechpartner-'.$ansprechpartner->getId());
        self::assertStringContainsString('lässt sich nicht entschlüsseln', $zeile->text());
        self::assertCount(0, $zeile->filter('a.ansprechpartner-bearbeiten, a.ansprechpartner-email'));
        self::assertCount(1, $zeile->filter('form.ansprechpartner-loeschen'));

        $this->client->request('GET', '/treffer/'.$treffer->getId().'/ansprechpartner/'.$ansprechpartner->getId().'/bearbeiten');
        self::assertResponseRedirects('/treffer/'.$treffer->getId().'#ansprechpartner', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.fehler', 'lässt sich nicht entschlüsseln');

        $this->client->submit($this->client->getCrawler()->filter('#ansprechpartner-'.$ansprechpartner->getId().' form.ansprechpartner-loeschen')->form());
        self::assertResponseRedirects('/treffer/'.$treffer->getId().'#ansprechpartner', 303);
        self::assertSame(0, $this->repository()->count([]));
    }

    public function testOhneAnmeldungGehtEsZurAnmeldung(): void
    {
        $this->client->request('GET', '/treffer/1/ansprechpartner/1/bearbeiten');

        self::assertResponseRedirects('/anmelden');
    }

    /**
     * Füllt das Formular „Ansprechpartner anlegen“ in der Detailansicht aus und schickt es ab (mit gültigem
     * CSRF-Token).
     *
     * @param array<string, string> $felder
     */
    private function anlegen(Sichtung $treffer, array $felder): void
    {
        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        $formular = $crawler->filter('#ansprechpartner form.ansprechpartner-formular')->form();
        $werte = [];
        foreach ($felder as $feld => $wert) {
            $werte['ansprechpartner['.$feld.']'] = $wert;
        }
        $this->client->submit($formular, $werte);
    }

    private function anmelden(string $email): Jobsuchender
    {
        $jobsuchender = $this->jobsuchendenAnlegen($email);
        $this->client->disableReboot();
        $this->client->loginUser($jobsuchender);

        return $jobsuchender;
    }

    private function trefferAnlegen(Jobsuchender $jobsuchender, string $titel = 'PHP-Entwickler'): Sichtung
    {
        return $this->sichtungAnlegen($jobsuchender, new Sichtungsergebnis([1], []), $titel);
    }

    private function sichtungAnlegen(Jobsuchender $jobsuchender, Sichtungsergebnis $ergebnis, string $titel = 'PHP-Entwickler'): Sichtung
    {
        $stelle = new Stelle('Beispiel GmbH', $titel, new \DateTimeImmutable(self::JETZT));
        $sichtung = new Sichtung($jobsuchender, $stelle, new \DateTimeImmutable(self::JETZT));
        $sichtung->ergebnisUebernehmen($ergebnis, new \DateTimeImmutable(self::JETZT));
        $this->em()->persist($stelle);
        $this->em()->persist($sichtung);
        $this->em()->flush();

        return $sichtung;
    }

    private function ansprechpartnerAnlegen(Sichtung $sichtung, string $name, ?string $rolle = null, ?string $email = null, ?string $telefon = null): Ansprechpartner
    {
        $angaben = new AnsprechpartnerAngaben();
        $angaben->name = $name;
        $angaben->rolle = $rolle;
        $angaben->email = $email;
        $angaben->telefon = $telefon;

        return $this->verwaltung()->anlegen($sichtung, $angaben);
    }

    private function einzigerAnsprechpartner(): Ansprechpartner
    {
        $this->em()->clear();
        $alle = $this->repository()->findAll();
        self::assertCount(1, $alle);

        return $alle[0];
    }

    private function verwaltung(): Ansprechpartnerverwaltung
    {
        return self::getContainer()->get(Ansprechpartnerverwaltung::class);
    }

    private function repository(): AnsprechpartnerRepository
    {
        return self::getContainer()->get(AnsprechpartnerRepository::class);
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
