<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Anzeige;
use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Service\Bewerbungsadresse\Abrufergebnis;
use App\Service\Bewerbungsadresse\Adressauswahl;
use App\Service\Bewerbungsadresse\Bewerbungsadressenablage;
use App\Service\Bewerbungsadresse\Bewerbungsadresssuche;
use App\Service\Bewerbungsadresse\Originalanzeige;
use App\Service\Bewerbungsadresse\Originalanzeigenablage;
use App\Service\Bewerbungsadresse\Textlesung;
use App\Service\Bewerbungsadresse\Textlesungsablage;
use App\Service\Llm\ApiKeyVerschluesselung;
use App\Service\Sichtung\Sichtungsergebnis;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Bewerbungsadresse in der Detailansicht (#299, Konzept § 4.12): Adresse und Fundstelle aus dem Anzeigentext, den der
 * Jobsuchende sehen darf, sonst aus der abgerufenen Originalanzeige der Firma (#300); er kann sie ändern oder entfernen,
 * seine Angabe geht vor.
 */
final class BewerbungsadresseControllerTest extends WebTestCase
{
    use TestzustandZuruecksetzen;
    use JobsuchendeAnlegen;
    use ClockSensitiveTrait;

    private const string JETZT = '2026-12-28 12:30:00';

    private const string TEXT = "## Deine Aufgaben\n\nPHP entwickeln.\n\n## Kontakt\n\nBitte senden Sie Ihre Bewerbung an bewerbung (at) example.com.\n\nBei Fragen: team@example.com";

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        self::mockTime(new \DateTimeImmutable(self::JETZT));
    }

    public function testZeigtErkannteAdresseMitFundstelle(): void
    {
        $treffer = $this->trefferAnlegen($this->anmelden('anna@example.org'), self::TEXT);

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());

        self::assertResponseIsSuccessful();
        $abschnitt = $crawler->filter('#bewerbungsadresse');
        self::assertSame('bewerbung@example.com', trim($abschnitt->filter('#bewerbungsadresse-wirksam a.bewerbungsadresse-adresse')->text()));
        self::assertStringContainsString('erkannt im Anzeigentext', $abschnitt->filter('#bewerbungsadresse-wirksam')->text());
        self::assertSame('Bitte senden Sie Ihre Bewerbung an bewerbung (at) example.com.', trim($abschnitt->filter('blockquote.bewerbungsadresse-fundstelle')->first()->text()));
        self::assertCount(0, $abschnitt->filter('.bewerbungsadresse-freemail'));
        // Die übrigen Adressen mit Einordnung
        $fund = $abschnitt->filter('.bewerbungsadresse-fund');
        self::assertCount(1, $fund);
        self::assertSame('team@example.com', trim($fund->filter('.bewerbungsadresse-fund-adresse')->text()));
        self::assertStringContainsString('anderer Zweck', $fund->text());
        self::assertCount(1, $abschnitt->filter('form.bewerbungsadresse-entfernen'));
        self::assertCount(0, $abschnitt->filter('form.bewerbungsadresse-zuruecksetzen'));
    }

    public function testZeigtAdresseAusDerOriginalanzeigeMitFundstelle(): void
    {
        // #300: Nennt der Anzeigentext keine Bewerbungsadresse, gilt die aus der Originalanzeige der Firma.
        $treffer = $this->trefferAnlegen($this->anmelden('anna@example.org'), 'Wir freuen uns auf dich. Fragen an team@example.com');
        $this->originalanzeigeSpeichern($treffer, 'Bitte senden Sie Ihre Bewerbung an jobs@example.com.', Abrufergebnis::Gelesen);

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());

        $abschnitt = $crawler->filter('#bewerbungsadresse');
        self::assertSame('jobs@example.com', trim($abschnitt->filter('#bewerbungsadresse-wirksam a.bewerbungsadresse-adresse')->text()));
        self::assertStringContainsString('erkannt in der Originalanzeige der Firma', $abschnitt->filter('#bewerbungsadresse-wirksam')->text());
        self::assertSame('Bitte senden Sie Ihre Bewerbung an jobs@example.com.', trim($abschnitt->filter('blockquote.bewerbungsadresse-fundstelle')->first()->text()));
        self::assertStringContainsString('team@example.com', $abschnitt->filter('.bewerbungsadresse-fund')->text());
        self::assertStringContainsString('Adresse im Anzeigentext', $abschnitt->filter('.bewerbungsadresse-funde summary')->text());
        self::assertStringNotContainsString('Originalanzeige', $abschnitt->filter('.bewerbungsadresse-funde summary')->text());
        $hinweis = $abschnitt->filter('#originalanzeige');
        self::assertStringContainsString('karriere.example.com', $hinweis->text());
        self::assertStringContainsString('abgerufen und durchsucht, am 28.12.2026', $hinweis->text());
        self::assertSame('https://karriere.example.com/jobs/4711', $hinweis->filter('a')->attr('href'));
        self::assertCount(0, $abschnitt->filter('#bewerbungslink'));
    }

    public function testZeigtBewerbungslinkUndGescheitertenAbruf(): void
    {
        $treffer = $this->trefferAnlegen($this->anmelden('anna@example.org'), 'Wir freuen uns auf dich.');
        $this->originalanzeigeSpeichern($treffer, 'Kein Kontakt.', Abrufergebnis::Gelesen, 'https://karriere.example.com/jobs/4711');

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());

        self::assertSame('https://karriere.example.com/jobs/4711', $crawler->filter('#bewerbungslink a')->attr('href'));
        self::assertStringContainsString('Keine erkannt. Keine Mailadresse im Anzeigentext und in der Originalanzeige der Firma.', $crawler->filter('#bewerbungsadresse-wirksam')->text());

        $treffer = $this->trefferAnlegen($this->em()->find(Jobsuchender::class, $treffer->getJobsuchender()->getId()) ?? self::fail(), 'Noch eine Stelle.');
        $this->originalanzeigeSpeichern($treffer, null, Abrufergebnis::RobotsVerboten);
        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertStringContainsString('die robots.txt der Seite verbietet es', $crawler->filter('#originalanzeige')->text());
    }

    /**
     * #365, Regel 4 (K7): Führt der Link der Anzeige zu einem Jobportal, nennt die Zeile das Portal statt der
     * Originalanzeige der Firma; die Adresse der Firma dort gilt, die des Portals nie.
     */
    public function testAnzeigeAufEinemJobportal(): void
    {
        $treffer = $this->trefferAnlegen($this->anmelden('anna@example.org'), 'Wir freuen uns auf dich.');
        $this->originalanzeigeSpeichern($treffer, "Bitte senden Sie Ihre Bewerbung an jobs@muster-gmbh.example.\nBitte senden Sie Ihre Bewerbung an beispiel-service@get-in-it.de.", Abrufergebnis::Gelesen, link: 'https://www.get-in-it.de/jobsuche/p123456');

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());

        $abschnitt = $crawler->filter('#bewerbungsadresse');
        self::assertSame('jobs@muster-gmbh.example', trim($abschnitt->filter('#bewerbungsadresse-wirksam a.bewerbungsadresse-adresse')->text()));
        self::assertStringContainsString('erkannt in der Anzeige auf get-in-it.de', $abschnitt->filter('#bewerbungsadresse-wirksam')->text());
        self::assertStringStartsWith('Anzeige auf get-in-it.de (', trim($abschnitt->filter('#originalanzeige')->text()));
        self::assertStringNotContainsString('Originalanzeige der Firma', $abschnitt->text());
    }

    /**
     * #365, Regel 4 (K7, Mängelliste 2 zu PR #374): Auch die Liste der übrigen Funde nennt das Portal; eine zweite,
     * unklare Adresse der Firma auf der Seite des Portals steht dort „in der Anzeige auf get-in-it.de“.
     */
    public function testUebrigeFundeAufEinemJobportal(): void
    {
        $treffer = $this->trefferAnlegen($this->anmelden('anna@example.org'), 'Wir freuen uns auf dich.');
        $this->originalanzeigeSpeichern($treffer, "Bitte senden Sie Ihre Bewerbung an jobs@muster-gmbh.example.\n\nm.beispiel@muster-gmbh.example\n\nBitte senden Sie Ihre Bewerbung an beispiel-service@get-in-it.de.", Abrufergebnis::Gelesen, link: 'https://www.get-in-it.de/jobsuche/p123456');

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());

        $abschnitt = $crawler->filter('#bewerbungsadresse');
        self::assertSame('jobs@muster-gmbh.example', trim($abschnitt->filter('#bewerbungsadresse-wirksam a.bewerbungsadresse-adresse')->text()));
        $funde = $abschnitt->filter('.bewerbungsadresse-funde');
        self::assertStringContainsString('Adresse in der Anzeige auf get-in-it.de', $funde->filter('summary')->text());
        $fund = $funde->filter('.bewerbungsadresse-fund');
        self::assertCount(1, $fund);
        self::assertStringContainsString('m.beispiel@muster-gmbh.example', $fund->text());
        self::assertStringContainsString('in der Anzeige auf get-in-it.de', $fund->text());
        self::assertStringNotContainsString('Originalanzeige', $abschnitt->text());
        self::assertStringNotContainsString('@get-in-it.de', $abschnitt->text());
    }

    /** #365, Regel 2: In der Detailansicht steht die allgemeine Adresse mit Seite und „Übernehmen“. */
    public function testAllgemeineAdresseMitUebernehmen(): void
    {
        $treffer = $this->trefferAnlegen($this->anmelden('anna@example.org'), 'Wir freuen uns auf dich.');
        $this->originalanzeigeSpeichern($treffer, "## Impressum\n\nBeispiel GmbH, Handelsregister HRB 1\n\ninfo@example.com", Abrufergebnis::Gelesen);

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());

        $angebot = $crawler->filter('#bewerbungsadresse-allgemein .bewerbungsadresse-allgemein-adresse');
        self::assertCount(1, $angebot);
        self::assertStringContainsString('info@example.com', $angebot->text());
        self::assertSame('https://karriere.example.com/jobs/4711', $angebot->filter('a')->attr('href'));
        $form = $angebot->filter('form.aktion-uebernehmen');
        self::assertSame('info@example.com', $form->filter('input[name="adresse"]')->attr('value'));

        $this->client->submit($form->form());
        self::assertResponseRedirects('/treffer/'.$treffer->getId().'#bewerbungsadresse');
        $crawler = $this->client->followRedirect();
        self::assertSame('info@example.com', trim($crawler->filter('#bewerbungsadresse-wirksam a.bewerbungsadresse-adresse')->text()));
        self::assertStringContainsString('von dir eingetragen', $crawler->filter('#bewerbungsadresse-wirksam')->text());
        self::assertCount(0, $crawler->filter('#bewerbungsadresse-allgemein'));
    }

    public function testFreemailIstGekennzeichnet(): void
    {
        $treffer = $this->trefferAnlegen($this->anmelden('anna@example.org'), 'Bewerbungen bitte an muster.jobs@gmx.de');

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());

        self::assertSame('Freemail', trim($crawler->filter('#bewerbungsadresse-wirksam .bewerbungsadresse-freemail')->text()));
    }

    public function testOhneAdresseSagtDieAnsichtWarum(): void
    {
        $treffer = $this->trefferAnlegen($this->anmelden('anna@example.org'), "Kontakt:\nMuster GmbH\nkontakt@example.com");

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());

        self::assertStringContainsString('Keine erkannt', $crawler->filter('#bewerbungsadresse-wirksam')->text());
        self::assertStringContainsString('unklar', $crawler->filter('.bewerbungsadresse-fund')->text());
        self::assertCount(0, $crawler->filter('form.bewerbungsadresse-entfernen'));
    }

    public function testAendernGehtVorUndStehtNurVerschluesseltInDerDatenbank(): void
    {
        $treffer = $this->trefferAnlegen($this->anmelden('anna@example.org'), self::TEXT);

        $this->aendern($treffer, '  Personal@Example.NET ');

        self::assertResponseRedirects('/treffer/'.$treffer->getId().'#bewerbungsadresse', 303);
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.erfolg', 'Die Bewerbungsadresse ist jetzt personal@example.net.');
        self::assertSame('personal@example.net', trim($crawler->filter('#bewerbungsadresse-wirksam a')->text()));
        self::assertStringContainsString('von dir eingetragen', $crawler->filter('#bewerbungsadresse-wirksam')->text());
        // Die erkannte steht weiter unter den Adressen im Text
        self::assertCount(2, $crawler->filter('.bewerbungsadresse-fund'));
        self::assertCount(1, $crawler->filter('form.bewerbungsadresse-zuruecksetzen'));

        $zeile = $this->db()->fetchAssociative('SELECT bewerbungsadresse, bewerbungsadresse_geaendert_am FROM sichtung WHERE id = ?', [$treffer->getId()]);
        self::assertIsArray($zeile);
        self::assertIsString($zeile['bewerbungsadresse']);
        self::assertStringNotContainsString('example.net', $zeile['bewerbungsadresse']);
        self::assertSame('personal@example.net', self::getContainer()->get(ApiKeyVerschluesselung::class)->entschluesseln($zeile['bewerbungsadresse']));
        self::assertSame(self::JETZT, $zeile['bewerbungsadresse_geaendert_am']);
    }

    public function testEntfernenGehtVor(): void
    {
        $treffer = $this->trefferAnlegen($this->anmelden('anna@example.org'), self::TEXT);
        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());

        $this->client->submit($crawler->filter('form.bewerbungsadresse-entfernen')->form());

        self::assertResponseRedirects('/treffer/'.$treffer->getId().'#bewerbungsadresse', 303);
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.erfolg', 'Die Bewerbungsadresse ist entfernt.');
        self::assertStringContainsString('Du hast die Bewerbungsadresse entfernt', $crawler->filter('#bewerbungsadresse-wirksam')->text());
        self::assertCount(0, $crawler->filter('#bewerbungsadresse-wirksam a'));
        self::assertSame(['bewerbungsadresse' => null, 'bewerbungsadresse_geaendert_am' => self::JETZT], $this->db()->fetchAssociative('SELECT bewerbungsadresse, bewerbungsadresse_geaendert_am FROM sichtung WHERE id = ?', [$treffer->getId()]));
    }

    public function testZuruecksetzenNimmtWiederDieErkannte(): void
    {
        $treffer = $this->trefferAnlegen($this->anmelden('anna@example.org'), self::TEXT);
        $this->aendern($treffer, 'personal@example.net');
        $crawler = $this->client->followRedirect();

        $this->client->submit($crawler->filter('form.bewerbungsadresse-zuruecksetzen')->form());

        $crawler = $this->client->followRedirect();
        self::assertSame('bewerbung@example.com', trim($crawler->filter('#bewerbungsadresse-wirksam a')->text()));
        self::assertSame(['bewerbungsadresse' => null, 'bewerbungsadresse_geaendert_am' => null], $this->db()->fetchAssociative('SELECT bewerbungsadresse, bewerbungsadresse_geaendert_am FROM sichtung WHERE id = ?', [$treffer->getId()]));
    }

    public function testDieErkannteEinzutragenIstKeineEigeneAngabe(): void
    {
        $treffer = $this->trefferAnlegen($this->anmelden('anna@example.org'), self::TEXT);

        $this->aendern($treffer, 'bewerbung@example.com');

        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.erfolg', 'es gilt wieder die aus der Anzeige');
        self::assertStringContainsString('erkannt im Anzeigentext', $crawler->filter('#bewerbungsadresse-wirksam')->text());
        self::assertNull($this->db()->fetchOne('SELECT bewerbungsadresse_geaendert_am FROM sichtung WHERE id = ?', [$treffer->getId()]));
    }

    public function testUngueltigeAdresseAendertNichts(): void
    {
        $treffer = $this->trefferAnlegen($this->anmelden('anna@example.org'), self::TEXT);

        $this->aendern($treffer, 'keine adresse');

        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.fehler', 'keine gültige Mailadresse');
        self::assertNull($this->db()->fetchOne('SELECT bewerbungsadresse_geaendert_am FROM sichtung WHERE id = ?', [$treffer->getId()]));
    }

    /**
     * Nur aus Anzeigen, die der Jobsuchende sehen darf: Die Adresse aus der manuellen Anzeige eines anderen sieht er
     * nicht, ihr Ersteller schon.
     */
    public function testNurAusAnzeigenDieDerJobsuchendeSehenDarf(): void
    {
        $anna = $this->freigegebenAnlegen('anna@example.org');
        $ben = $this->freigegebenAnlegen('ben@example.org');
        $stelle = new Stelle('Beispiel GmbH', 'PHP-Entwickler', new \DateTimeImmutable(self::JETZT));
        $privat = new Anzeige($stelle, Anzeige::QUELLE_MANUELL, 'manuell-ben', new \DateTimeImmutable(self::JETZT), $ben);
        $privat->eigeneAngabenSetzen('Beispiel GmbH', 'PHP-Entwickler', 'Bewerbung bitte an geheim@example.com');
        // Gespeichert an Bens Anzeige (Entscheidung des PO vom 29.12.2026): Anna sieht sie trotzdem nicht.
        self::getContainer()->get(Bewerbungsadressenablage::class)->anAnzeige($privat, 'Bewerbung bitte an geheim@example.com');
        self::assertNotNull($privat->getBewerbungsadressen());
        $this->em()->persist($stelle);
        $this->em()->persist($privat);
        $trefferAnna = $this->sichtungAnlegen($anna, $stelle);
        $trefferBen = $this->sichtungAnlegen($ben, $stelle);
        $this->client->disableReboot();

        $this->client->loginUser($anna);
        $crawler = $this->client->request('GET', '/treffer/'.$trefferAnna->getId());
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('geheim@example.com', $crawler->filter('#bewerbungsadresse')->text());
        self::assertStringContainsString('Keine erkannt', $crawler->filter('#bewerbungsadresse-wirksam')->text());

        $this->client->loginUser($ben);
        $crawler = $this->client->request('GET', '/treffer/'.$trefferBen->getId());
        self::assertSame('geheim@example.com', trim($crawler->filter('#bewerbungsadresse-wirksam a')->text()));
    }

    /**
     * Entscheidung des PO vom 29.12.2026 (Option A): Den Abschnitt und die drei Aktionen gibt es nur für Konten, die
     * für das automatische Bewerben freigegeben sind; andere sehen ihn nicht und bekommen bei den Aktionen 404.
     */
    public function testNurFuerFreigegebeneKonten(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->client->disableReboot();
        $this->client->loginUser($anna);
        $treffer = $this->trefferAnlegen($anna, self::TEXT);

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('#bewerbungsadresse'));
        self::assertStringNotContainsString('bewerbung@example.com', (string) $this->client->getResponse()->getContent());

        // 404 noch vor der Prüfung des Tokens (sonst wäre es 403)
        foreach (['', '/entfernen', '/zuruecksetzen'] as $aktion) {
            $this->client->request('POST', '/treffer/'.$treffer->getId().'/bewerbungsadresse'.$aktion, ['adresse' => 'x@example.net', '_token' => 'egal']);
            self::assertResponseStatusCodeSame(404, $aktion);
        }
        self::assertNull($this->db()->fetchOne('SELECT bewerbungsadresse_geaendert_am FROM sichtung WHERE id = ?', [$treffer->getId()]));

        // Nach der Freigabe in der Kontenliste erscheint der Abschnitt.
        $this->db()->executeStatement('UPDATE jobsuchender SET automatisch_bewerben_freigegeben_am = ? WHERE id = ?', [self::JETZT, $anna->getId()]);
        $this->em()->clear();
        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertSame('bewerbung@example.com', trim($crawler->filter('#bewerbungsadresse-wirksam a.bewerbungsadresse-adresse')->text()));
    }

    public function testFremderTrefferErgibt404UndOhneCsrfToken403(): void
    {
        $fremd = $this->trefferAnlegen($this->freigegebenAnlegen('ben@example.org'), self::TEXT);
        $eigener = $this->trefferAnlegen($this->anmelden('anna@example.org'), self::TEXT);

        foreach (['', '/entfernen', '/zuruecksetzen'] as $aktion) {
            $this->client->request('POST', '/treffer/'.$fremd->getId().'/bewerbungsadresse'.$aktion, ['adresse' => 'x@example.net', '_token' => 'egal']);
            self::assertResponseStatusCodeSame(404, $aktion);
            $this->client->request('POST', '/treffer/'.$eigener->getId().'/bewerbungsadresse'.$aktion, ['adresse' => 'x@example.net', '_token' => 'falsch']);
            self::assertResponseStatusCodeSame(403, $aktion);
        }
        self::assertSame(0, $this->db()->executeQuery('SELECT COUNT(*) FROM sichtung WHERE bewerbungsadresse_geaendert_am IS NOT NULL')->fetchOne());
    }

    public function testOhneServerSchluesselKeinSpeichern(): void
    {
        $treffer = $this->trefferAnlegen($this->anmelden('anna@example.org'), self::TEXT);
        self::getContainer()->set(ApiKeyVerschluesselung::class, new ApiKeyVerschluesselung(''));

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertSelectorTextContains('#bewerbungsadresse-sperre', 'LLM_KEY_SCHLUESSEL fehlt');
        self::assertCount(0, $crawler->filter('form.bewerbungsadresse-formular'));
        // Gleiches Token wie am Formular „Entfernen“
        $token = $crawler->filter('form.bewerbungsadresse-entfernen input[name="_token"]')->attr('value');

        $this->client->request('POST', '/treffer/'.$treffer->getId().'/bewerbungsadresse', ['adresse' => 'personal@example.net', '_token' => $token]);

        $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.fehler', 'lässt sich nicht speichern');
        self::assertNull($this->db()->fetchOne('SELECT bewerbungsadresse_geaendert_am FROM sichtung WHERE id = ?', [$treffer->getId()]));
    }

    public function testNichtEntschluesselbarHinweisStattFehler(): void
    {
        $treffer = $this->trefferAnlegen($this->anmelden('anna@example.org'), self::TEXT);
        $this->aendern($treffer, 'personal@example.net');
        $this->db()->executeStatement("UPDATE sichtung SET bewerbungsadresse = 'kaputt'");
        $this->em()->clear();

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#bewerbungsadresse-kaputt', 'lässt sich nicht entschlüsseln');
        self::assertCount(1, $crawler->filter('form.bewerbungsadresse-zuruecksetzen'));
    }

    private function aendern(Sichtung $treffer, string $adresse): void
    {
        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        $this->client->submit($crawler->filter('form.bewerbungsadresse-formular')->form(), ['adresse' => $adresse]);
    }

    private function anmelden(string $email): Jobsuchender
    {
        $jobsuchender = $this->freigegebenAnlegen($email);
        $this->client->disableReboot();
        $this->client->loginUser($jobsuchender);

        return $jobsuchender;
    }

    /**
     * Konto, das für das automatische Bewerben freigegeben ist (Konzept § 4.12, #301).
     */
    private function freigegebenAnlegen(string $email): Jobsuchender
    {
        $jobsuchender = $this->jobsuchendenAnlegen($email);
        $jobsuchender->automatischBewerbenFreigeben(new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();

        return $jobsuchender;
    }

    private function trefferAnlegen(Jobsuchender $jobsuchender, string $beschreibung): Sichtung
    {
        $stelle = new Stelle('Beispiel GmbH', 'PHP-Entwickler', new \DateTimeImmutable(self::JETZT));
        $stelle->setBeschreibung($beschreibung);
        $this->em()->persist($stelle);

        return $this->sichtungAnlegen($jobsuchender, $stelle);
    }

    private function sichtungAnlegen(Jobsuchender $jobsuchender, Stelle $stelle): Sichtung
    {
        $sichtung = new Sichtung($jobsuchender, $stelle, new \DateTimeImmutable(self::JETZT));
        $sichtung->ergebnisUebernehmen(new Sichtungsergebnis([1], []), new \DateTimeImmutable(self::JETZT));
        $this->em()->persist($sichtung);
        $this->em()->flush();

        return $sichtung;
    }

    private function originalanzeigeSpeichern(Sichtung $treffer, ?string $seitentext, Abrufergebnis $ergebnis, ?string $bewerbungslink = null, string $link = 'https://karriere.example.com/jobs/4711'): void
    {
        $anzeige = new Anzeige($treffer->getStelle(), 'ba', uniqid('ba-'), new \DateTimeImmutable(self::JETZT));
        $anzeige->setUrl($link);
        $adressen = (new Bewerbungsadresssuche())->imText($seitentext)->ausOriginalanzeige($bewerbungslink);
        self::getContainer()->get(Originalanzeigenablage::class)->speichern($anzeige, new Originalanzeige($link, new \DateTimeImmutable(self::JETZT), $ergebnis, $adressen));
        // Abgerufen wird erst, nachdem die KI den Anzeigentext gelesen und nichts gefunden hat (#326, F1)
        self::getContainer()->get(Textlesungsablage::class)->speichern($anzeige, new Textlesung(Textlesungsablage::pruefsumme((string) $treffer->getStelle()->getBeschreibung()), Adressauswahl::gewaehlt(null, 'Keine eindeutige.')));
        $this->em()->persist($anzeige);
        $this->em()->flush();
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
