<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Bewerbungsstand;
use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Entity\Termin;
use App\Entity\TerminArt;
use App\Repository\TerminRepository;
use App\Service\Sichtung\Sichtungsergebnis;
use App\Service\Termin\TerminAngaben;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Bewerbungsübersicht mit Funkstille (#214, Konzept § 4.11): laufende Bewerbungen mit Stand, „seit“ und nächstem
 * Termin, Filter „auch abgeschlossene“, nächste Termine (14 Tage), Funkstille an der Zeile und in der Detailansicht,
 * Knopf „Nachfassen“ und die Tage bis zur Funkstille in den Einstellungen.
 */
final class BewerbungenControllerTest extends WebTestCase
{
    use TestzustandZuruecksetzen;
    use JobsuchendeAnlegen;
    use ClockSensitiveTrait;

    /** Heute ist Dienstag, der 15.12.2026 (auch in Europe/Berlin) */
    private const string JETZT = '2026-12-15 12:30:00';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        self::mockTime(new \DateTimeImmutable(self::JETZT));
    }

    public function testLaufendeBewerbungenMitStandSeitUndNaechstemTerminSortiert(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $beworben = $this->bewerbung($anna, 'Beworben mit Termin', [Bewerbungsstand::Beworben], '2026-12-10 09:00');
        $this->terminAnlegen($beworben, TerminArt::Frist, '2026-12-11');
        $this->terminAnlegen($beworben, TerminArt::Nachfassen, '2026-12-20');
        $gespraech = $this->bewerbung($anna, 'Gespräch bald', [Bewerbungsstand::Beworben, Bewerbungsstand::Gespraech], '2026-12-05 09:00');
        $this->terminAnlegen($gespraech, TerminArt::Gespraech, '2026-12-18', '10:30');
        $angebot = $this->bewerbung($anna, 'Angebot ohne Termin', [Bewerbungsstand::Beworben, Bewerbungsstand::Angebot], '2026-12-01 09:00');
        $ohneTermin = $this->bewerbung($anna, 'Beworben ohne Termin', [Bewerbungsstand::Beworben], '2026-12-12 09:00');
        // Gleicher Tag wie „Gespräch bald“, aber ganztägig: steht davor
        $ganztaegig = $this->bewerbung($anna, 'Ganztägig am selben Tag', [Bewerbungsstand::Beworben], '2026-12-14 09:00');
        $this->terminAnlegen($ganztaegig, TerminArt::Frist, '2026-12-18');
        // Keine laufenden Bewerbungen
        $this->bewerbung($anna, 'Neu', [], '2026-12-01 09:00');
        $this->bewerbung($anna, 'Interessant', [Bewerbungsstand::Interessant], '2026-12-01 09:00');
        $this->bewerbung($anna, 'Verworfen nach Beworben', [Bewerbungsstand::Beworben, Bewerbungsstand::Verworfen], '2026-12-01 09:00');
        $this->bewerbung($this->jobsuchendenAnlegen('bernd@example.org'), 'Bernds Bewerbung', [Bewerbungsstand::Beworben], '2026-12-01 09:00');

        $crawler = $this->client->request('GET', '/bewerbungen');

        self::assertResponseIsSuccessful();
        self::assertSame('5 Bewerbungen', trim($crawler->filter('#bewerbungszahl')->text()));
        self::assertSame(
            ['Ganztägig am selben Tag', 'Gespräch bald', 'Beworben mit Termin', 'Angebot ohne Termin', 'Beworben ohne Termin'],
            $this->titel($crawler),
        );
        $zeile = $crawler->filter('#bewerbung-'.$gespraech->getId());
        self::assertSame('Gespräch', trim($zeile->filter('.bewerbung-stand')->text()));
        self::assertSame('05.12.2026', trim($zeile->filter('.bewerbung-seit')->text()));
        self::assertSame('18.12.2026, 10:30 Uhr (Gespräch)', trim($zeile->filter('.bewerbung-naechster-termin')->text()));
        self::assertSame('/treffer/'.$gespraech->getId(), $zeile->filter('.treffer-titel a')->attr('href'));
        // Der vergangene Termin am 11.12. ist nicht der nächste
        self::assertSame('20.12.2026 (Nachfassen)', trim($crawler->filter('#bewerbung-'.$beworben->getId().' .bewerbung-naechster-termin')->text()));
        self::assertSame('–', trim($crawler->filter('#bewerbung-'.$angebot->getId().' .bewerbung-naechster-termin')->text()));
        self::assertSame('Angebot', trim($crawler->filter('#bewerbung-'.$angebot->getId().' .bewerbung-stand')->text()));
        self::assertSame('12.12.2026', trim($crawler->filter('#bewerbung-'.$ohneTermin->getId().' .bewerbung-seit')->text()));
        self::assertNull($crawler->filter('#filter-abgeschlossene')->attr('checked'));
    }

    public function testFilterAuchAbgeschlossene(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->bewerbung($anna, 'Beworben', [Bewerbungsstand::Beworben], '2026-12-14 09:00');
        $this->bewerbung($anna, 'Verworfen nach Beworben', [Bewerbungsstand::Beworben, Bewerbungsstand::Verworfen], '2026-12-02 09:00');
        $this->bewerbung($anna, 'Absage nach Gespräch', [Bewerbungsstand::Beworben, Bewerbungsstand::Gespraech, Bewerbungsstand::Absage], '2026-12-03 09:00');
        $this->bewerbung($anna, 'Absage nach Angebot, dann wieder Interessant', [Bewerbungsstand::Angebot, Bewerbungsstand::Absage, Bewerbungsstand::Interessant], '2026-12-01 09:00');
        $this->bewerbung($anna, 'Verworfen aus Interessant', [Bewerbungsstand::Interessant, Bewerbungsstand::Verworfen], '2026-12-01 09:00');
        $this->bewerbung($anna, 'Absage ohne Beworben', [Bewerbungsstand::Absage], '2026-12-01 09:00');

        $crawler = $this->client->request('GET', '/bewerbungen');
        self::assertSame(['Beworben'], $this->titel($crawler));

        $crawler = $this->client->submit($crawler->filter('#bewerbungsfilter')->form(['abgeschlossene' => '1']));

        self::assertResponseIsSuccessful();
        self::assertSame('/bewerbungen?abgeschlossene=1', $this->client->getRequest()->getRequestUri());
        self::assertSame(['Verworfen nach Beworben', 'Absage nach Gespräch', 'Beworben'], $this->titel($crawler));
        self::assertSame('Verworfen', trim($crawler->filter('.bewerbung')->eq(0)->filter('.bewerbung-stand')->text()));
        self::assertNotNull($crawler->filter('#filter-abgeschlossene')->attr('checked'));
    }

    public function testOhneLaufendeBewerbungenEinHinweis(): void
    {
        $this->anmelden('anna@example.org');

        $crawler = $this->client->request('GET', '/bewerbungen');

        self::assertResponseIsSuccessful();
        self::assertStringStartsWith('Keine laufenden Bewerbungen.', trim($crawler->filter('#bewerbungen-leer')->text()));
        self::assertSame('Keine Termine in den nächsten 14 Tagen.', trim($crawler->filter('#naechste-termine-leer')->text()));
    }

    public function testNaechsteTermineDerNaechsten14TageUeberAlleTreffer(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $neu = $this->bewerbung($anna, 'Neuer Treffer', [], '2026-12-01 09:00');
        $beworben = $this->bewerbung($anna, 'Beworben', [Bewerbungsstand::Beworben], '2026-12-01 09:00');
        $gestern = $this->terminAnlegen($beworben, TerminArt::Frist, '2026-12-14');
        $heute = $this->terminAnlegen($neu, TerminArt::Frist, '2026-12-15');
        $tag14 = $this->terminAnlegen($beworben, TerminArt::Gespraech, '2026-12-29', '09:00');
        $tag15 = $this->terminAnlegen($beworben, TerminArt::Sonstiges, '2026-12-30');
        $bald = $this->terminAnlegen($beworben, TerminArt::Nachfassen, '2026-12-16', '08:00');
        $bernds = $this->terminAnlegen($this->bewerbung($this->jobsuchendenAnlegen('bernd@example.org'), 'Bernd', [Bewerbungsstand::Beworben], '2026-12-01 09:00'), TerminArt::Frist, '2026-12-16');

        $crawler = $this->client->request('GET', '/bewerbungen');

        $ids = $crawler->filter('#naechste-termine li.termin')->each(static fn (Crawler $li): string => (string) $li->attr('id'));
        self::assertSame(['naechster-termin-'.$heute->getId(), 'naechster-termin-'.$bald->getId(), 'naechster-termin-'.$tag14->getId()], $ids);
        $eintrag = $crawler->filter('#naechster-termin-'.$tag14->getId());
        self::assertSame('29.12.2026, 09:00 Uhr', trim($eintrag->filter('.termin-zeit')->text()));
        self::assertSame('Gespräch', trim($eintrag->filter('.termin-art')->text()));
        self::assertSame('/treffer/'.$beworben->getId().'#termine', $eintrag->filter('.termin-stelle a')->attr('href'));
        self::assertSame('15.12.2026, ganztägig', trim($crawler->filter('#naechster-termin-'.$heute->getId().' .termin-zeit')->text()));
        foreach ([$gestern, $tag15, $bernds] as $nicht) {
            self::assertCount(0, $crawler->filter('#naechster-termin-'.$nicht->getId()));
        }
    }

    public function testFunkstilleAnDerGrenze(): void
    {
        $anna = $this->anmelden('anna@example.org');
        // Heute 15.12.: Wechsel am 1.12. ist 14 Tage her, am 2.12. erst 13 (die Grenze um Mitternacht prüft FunkstilleTest)
        $genauX = $this->bewerbung($anna, 'Vor 14 Tagen beworben', [Bewerbungsstand::Beworben], '2026-12-01 09:00');
        $xMinusEins = $this->bewerbung($anna, 'Vor 13 Tagen beworben', [Bewerbungsstand::Beworben], '2026-12-02 09:00');
        $kuenftigerTermin = $this->bewerbung($anna, 'Gespräch kommt noch', [Bewerbungsstand::Beworben], '2026-11-01 09:00');
        $this->terminAnlegen($kuenftigerTermin, TerminArt::Gespraech, '2027-01-10');
        $heutigerTermin = $this->bewerbung($anna, 'Termin heute', [Bewerbungsstand::Beworben], '2026-11-01 09:00');
        $this->terminAnlegen($heutigerTermin, TerminArt::Nachfassen, '2026-12-15');
        $vergangenerTermin = $this->bewerbung($anna, 'Nachgefasst vor 13 Tagen', [Bewerbungsstand::Beworben], '2026-11-01 09:00');
        $this->terminAnlegen($vergangenerTermin, TerminArt::Nachfassen, '2026-12-02');
        $alterTermin = $this->bewerbung($anna, 'Nachgefasst vor 14 Tagen', [Bewerbungsstand::Beworben], '2026-11-01 09:00');
        $this->terminAnlegen($alterTermin, TerminArt::Nachfassen, '2026-12-01');
        $gespraech = $this->bewerbung($anna, 'Gespräch seit Langem', [Bewerbungsstand::Beworben, Bewerbungsstand::Gespraech], '2026-10-01 09:00');

        $crawler = $this->client->request('GET', '/bewerbungen');

        $mitFunkstille = array_values(array_filter($crawler->filter('.bewerbung')->each(
            static fn (Crawler $zeile): ?string => $zeile->filter('.bewerbung-funkstille')->count() > 0 ? $zeile->attr('id') : null,
        )));
        self::assertEqualsCanonicalizing(['bewerbung-'.$genauX->getId(), 'bewerbung-'.$alterTermin->getId()], $mitFunkstille);
        foreach ([$xMinusEins, $kuenftigerTermin, $heutigerTermin, $vergangenerTermin, $gespraech] as $ohne) {
            self::assertCount(0, $crawler->filter('#bewerbung-'.$ohne->getId().' .funkstille'), (string) $ohne->getStelle()->getTitel());
        }
        $hinweis = $crawler->filter('#bewerbung-'.$genauX->getId().' .hinweis.funkstille');
        self::assertStringContainsString('Seit mindestens 14 Tagen kein Standwechsel und kein Termin.', $hinweis->text());
        self::assertSame('Nachfassen', trim($hinweis->filter('form.nachfassen button')->text()));
    }

    public function testTageBisZurFunkstilleAusDenEinstellungen(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $bewerbung = $this->bewerbung($anna, 'Vor 3 Tagen beworben', [Bewerbungsstand::Beworben], '2026-12-12 09:00');

        $crawler = $this->client->request('GET', '/einstellungen');
        self::assertSame('14', $crawler->filter('#funkstille_tage_feld')->attr('value'));
        $this->client->submit($crawler->filter('#funkstille form')->form(['funkstille_tage' => '3']));

        self::assertResponseRedirects('/einstellungen#funkstille', 303);
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.erfolg', 'Gespeichert: Funkstille nach 3 Tagen.');
        self::assertSame('3', $crawler->filter('#funkstille_tage_feld')->attr('value'));
        self::assertSame(3, $this->neuGeladen($anna)->getFunkstilleTage());

        $crawler = $this->client->request('GET', '/bewerbungen');
        self::assertCount(1, $crawler->filter('#bewerbung-'.$bewerbung->getId().' .bewerbung-funkstille'));
        self::assertStringContainsString('Seit mindestens 3 Tagen', $crawler->filter('#bewerbung-'.$bewerbung->getId().' .hinweis.funkstille')->text());
    }

    public function testFunkstilleTageLeerIstDerStandardUngueltigesAendertNichts(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $anna->setFunkstilleTage(5);
        $this->em()->flush();

        foreach (['0', '-1', 'zwei', '1.5', '99999999999'] as $eingabe) {
            $crawler = $this->client->request('GET', '/einstellungen');
            $this->client->submit($crawler->filter('#funkstille form')->form(), ['funkstille_tage' => $eingabe]);
            self::assertResponseRedirects('/einstellungen#funkstille', 303);
            $this->client->followRedirect();
            self::assertSelectorTextContains('.hinweis.fehler', 'Die Tage bis zur Funkstille sind eine ganze Zahl ab 1', $eingabe);
            self::assertSame(5, $this->neuGeladen($anna)->getFunkstilleTage(), $eingabe);
        }

        $crawler = $this->client->request('GET', '/einstellungen');
        $this->client->submit($crawler->filter('#funkstille form')->form(['funkstille_tage' => '']));
        self::assertSame(14, $this->neuGeladen($anna)->getFunkstilleTage());

        $crawler = $this->client->request('GET', '/einstellungen');
        $this->client->submit($crawler->filter('#funkstille form')->form(['funkstille_tage' => '1']));
        self::assertSame(1, $this->neuGeladen($anna)->getFunkstilleTage());
    }

    public function testNachfassenInDerUebersichtLegtTerminFuerHeuteAnUndBeendetDieFunkstille(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $bewerbung = $this->bewerbung($anna, 'PHP-Entwickler', [Bewerbungsstand::Beworben], '2026-11-20 09:00');

        $crawler = $this->client->request('GET', '/bewerbungen?abgeschlossene=1');
        $this->client->submit($crawler->filter('#bewerbung-'.$bewerbung->getId().' form.nachfassen')->form());

        self::assertResponseRedirects('/bewerbungen?abgeschlossene=1', 303);
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.hinweis.erfolg', 'Termin „Nachfassen“ am 15.12.2026 ist bei „PHP-Entwickler“ angelegt.');
        self::assertCount(0, $crawler->filter('#bewerbung-'.$bewerbung->getId().' .funkstille'));
        self::assertCount(0, $crawler->filter('#bewerbung-'.$bewerbung->getId().' .bewerbung-funkstille'));
        self::assertSame('15.12.2026 (Nachfassen)', trim($crawler->filter('#bewerbung-'.$bewerbung->getId().' .bewerbung-naechster-termin')->text()));

        $this->em()->clear();
        $termine = self::getContainer()->get(TerminRepository::class)->findAll();
        self::assertCount(1, $termine);
        self::assertSame($bewerbung->getId(), $termine[0]->getSichtung()->getId());
        self::assertSame(TerminArt::Nachfassen, $termine[0]->getArt());
        self::assertSame('2026-12-15', $termine[0]->getDatum()->format('Y-m-d'));
        self::assertTrue($termine[0]->istGanztaegig());
        self::assertNull($termine[0]->getOrt());
        self::assertNull($termine[0]->getNotiz());

        // Am nächsten Tag ist der Termin vergangen; die Frist läuft ab dem 15.12. neu
        self::mockTime(new \DateTimeImmutable('2026-12-28 23:00:00', new \DateTimeZone('Europe/Berlin')));
        $crawler = $this->client->request('GET', '/bewerbungen');
        self::assertCount(0, $crawler->filter('#bewerbung-'.$bewerbung->getId().' .bewerbung-funkstille'));
        self::mockTime(new \DateTimeImmutable('2026-12-29 00:00:00', new \DateTimeZone('Europe/Berlin')));
        $crawler = $this->client->request('GET', '/bewerbungen');
        self::assertCount(1, $crawler->filter('#bewerbung-'.$bewerbung->getId().' .bewerbung-funkstille'));
    }

    public function testFunkstilleUndNachfassenInDerDetailansicht(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $bewerbung = $this->bewerbung($anna, 'PHP-Entwickler', [Bewerbungsstand::Beworben], '2026-11-20 09:00');
        $ohne = $this->bewerbung($anna, 'Gerade beworben', [Bewerbungsstand::Beworben], '2026-12-14 09:00');

        self::assertCount(0, $this->client->request('GET', '/treffer/'.$ohne->getId())->filter('.hinweis.funkstille'));

        $crawler = $this->client->request('GET', '/treffer/'.$bewerbung->getId());
        $hinweis = $crawler->filter('.hinweis.funkstille');
        self::assertCount(1, $hinweis);
        self::assertStringContainsString('Seit mindestens 14 Tagen kein Standwechsel und kein Termin.', $hinweis->text());
        $this->client->submit($hinweis->filter('form.nachfassen')->form());

        self::assertResponseRedirects('/treffer/'.$bewerbung->getId().'#termine', 303);
        $crawler = $this->client->followRedirect();
        self::assertCount(0, $crawler->filter('.hinweis.funkstille'));
        self::assertSame('Nachfassen', trim($crawler->filter('#termine .termin-art')->text()));
        self::assertStringContainsString('15.12.2026, ganztägig', $crawler->filter('#termine .termin-zeit')->text());
    }

    /**
     * #264: Die Tagesmail verlinkt bei Funkstille nur die Detailansicht. Ein Abruf dieses Links ändert nichts: kein
     * Termin, keine Meldung, die Funkstille besteht weiter; „Nachfassen“ ist dort ein Formular (POST).
     */
    public function testDerLinkAusDerTagesmailAendertNichts(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $bewerbung = $this->bewerbung($anna, 'PHP-Entwickler', [Bewerbungsstand::Beworben], '2026-11-20 09:00');

        $this->client->request('GET', '/treffer/'.$bewerbung->getId());
        $crawler = $this->client->request('GET', '/treffer/'.$bewerbung->getId());

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('.hinweis.funkstille'));
        self::assertSame('post', strtolower((string) $crawler->filter('.hinweis.funkstille form.nachfassen')->attr('method')));
        self::assertSame([], self::getContainer()->get(TerminRepository::class)->vonSichtung($bewerbung));
        self::assertNull($this->em()->getConnection()->fetchOne('SELECT funkstille_gemeldet_am FROM sichtung WHERE id = ?', [$bewerbung->getId()]));
        self::assertSame(Bewerbungsstand::Beworben->value, $this->em()->getConnection()->fetchOne('SELECT bewerbungsstand FROM sichtung WHERE id = ?', [$bewerbung->getId()]));
    }

    public function testStandwechselBeendetDieFunkstille(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $bewerbung = $this->bewerbung($anna, 'PHP-Entwickler', [Bewerbungsstand::Beworben], '2026-11-20 09:00');

        $crawler = $this->client->request('GET', '/treffer/'.$bewerbung->getId());
        $this->client->submit($crawler->filter('form.detail-stand')->form(['stand' => 'gespraech']));
        $crawler = $this->client->followRedirect();
        self::assertCount(0, $crawler->filter('.hinweis.funkstille'));

        // Zurück auf „Beworben“: der Wechsel ist heute, die Frist läuft neu
        $this->client->submit($crawler->filter('form.detail-stand')->form(['stand' => 'beworben']));
        $crawler = $this->client->followRedirect();
        self::assertCount(0, $crawler->filter('.hinweis.funkstille'));
    }

    public function testNachfassenNurAnEigenenTrefferUndMitGueltigemToken(): void
    {
        $bernd = $this->jobsuchendenAnlegen('bernd@example.org');
        $berndsBewerbung = $this->bewerbung($bernd, 'Bernd', [Bewerbungsstand::Beworben], '2026-11-20 09:00');
        $anna = $this->anmelden('anna@example.org');
        $annasBewerbung = $this->bewerbung($anna, 'Anna', [Bewerbungsstand::Beworben], '2026-11-20 09:00');
        $token = (string) $this->client->request('GET', '/bewerbungen')
            ->filter('#bewerbung-'.$annasBewerbung->getId().' form.nachfassen input[name="_token"]')->attr('value');
        $gescheitert = $this->sichtungAnlegen($anna, new Sichtungsergebnis([], []), 'Gescheitert');

        foreach ([$berndsBewerbung->getId(), $gescheitert->getId(), 999999] as $id) {
            $this->client->request('POST', '/treffer/'.$id.'/nachfassen', ['_token' => $token]);
            self::assertResponseStatusCodeSame(404);
        }
        $this->client->request('POST', '/treffer/'.$annasBewerbung->getId().'/nachfassen', ['_token' => 'falsch']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/treffer/'.$annasBewerbung->getId().'/nachfassen');
        self::assertResponseStatusCodeSame(405);

        self::assertSame(0, self::getContainer()->get(TerminRepository::class)->count([]));
    }

    public function testOhneAnmeldungGehtEsZurAnmeldung(): void
    {
        $this->client->request('GET', '/bewerbungen');

        self::assertResponseRedirects('/anmelden');
    }

    /**
     * @return list<string>
     */
    private function titel(Crawler $crawler): array
    {
        return $crawler->filter('.bewerbung .treffer-titel')->each(static fn (Crawler $titel): string => trim($titel->text()));
    }

    private function anmelden(string $email): Jobsuchender
    {
        $jobsuchender = $this->jobsuchendenAnlegen($email);
        $this->client->disableReboot();
        $this->client->loginUser($jobsuchender);

        return $jobsuchender;
    }

    /**
     * Ein Treffer, der am 1.11.2026 zum Treffer wurde und dann die Stände nacheinander durchläuft; der letzte
     * Wechsel ist $am (Zeitzone von PHP, wie Doctrine die Spalte liest), die früheren je einen Tag davor.
     *
     * @param list<Bewerbungsstand> $staende
     */
    private function bewerbung(Jobsuchender $jobsuchender, string $titel, array $staende, string $am): Sichtung
    {
        $sichtung = $this->sichtungAnlegen($jobsuchender, new Sichtungsergebnis([1], []), $titel);
        $zeitpunkt = new \DateTimeImmutable($am);
        foreach ($staende as $i => $stand) {
            $sichtung->standWechseln($stand, $zeitpunkt->modify(\sprintf('-%d days', \count($staende) - 1 - $i)));
        }
        $this->em()->flush();

        return $sichtung;
    }

    private function sichtungAnlegen(Jobsuchender $jobsuchender, Sichtungsergebnis $ergebnis, string $titel): Sichtung
    {
        $am = new \DateTimeImmutable('2026-11-01 08:00:00');
        $stelle = new Stelle('Beispiel GmbH', $titel, $am);
        $sichtung = new Sichtung($jobsuchender, $stelle, $am);
        $sichtung->ergebnisUebernehmen($ergebnis, $am);
        $this->em()->persist($stelle);
        $this->em()->persist($sichtung);
        $this->em()->flush();

        return $sichtung;
    }

    private function terminAnlegen(Sichtung $sichtung, TerminArt $art, string $datum, ?string $uhrzeit = null): Termin
    {
        $angaben = TerminAngaben::neu($art);
        $angaben->datum = new \DateTimeImmutable($datum);
        $angaben->uhrzeit = null === $uhrzeit ? null : new \DateTimeImmutable($uhrzeit);
        $termin = new Termin($sichtung, $angaben, new \DateTimeImmutable(self::JETZT));
        $this->em()->persist($termin);
        $this->em()->flush();

        return $termin;
    }

    private function neuGeladen(Jobsuchender $jobsuchender): Jobsuchender
    {
        $this->em()->clear();
        $geladen = $this->em()->find(Jobsuchender::class, $jobsuchender->getId());
        self::assertNotNull($geladen);

        return $geladen;
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
