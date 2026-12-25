<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Anzeige;
use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Entity\Vorschlagsergebnis;
use App\Entity\VorschlagZumTrennen;
use App\Message\NachTrennenSichten;
use App\Repository\AnzeigeRepository;
use App\Service\Ba\BaNormalisierung;
use App\Service\Sichtung\Sichtungsergebnis;
use App\Service\Zuordnung\NormalisierteAnzeige;
use App\Service\Zuordnung\VorschlaegeZumTrennen;
use App\Service\Zuordnung\Zuordnung;
use App\Tests\AsyncNachrichten;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Vorschlag zum Trennen (Konzept § 4.4 Punkt 3, § 4.7, #234): Ein Jobsuchender ohne Admin-Rolle schlägt an einer
 * Anzeige seines Treffers „Ist eigene Stelle?“ vor, ein Admin trennt oder lehnt auf der Statusseite ab.
 */
final class VorschlagZumTrennenControllerTest extends WebTestCase
{
    use AsyncNachrichten;
    use ClockSensitiveTrait;
    use JobsuchendeAnlegen;
    use TestzustandZuruecksetzen;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        self::mockTime(new \DateTimeImmutable('2026-12-01 08:00:00'));
    }

    public function testEinJobsuchenderSchlaegtVorUndSiehtDanachVorgeschlagenAm(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $a = $this->baZuordnen('A-1');
        $b = $this->baZuordnen('A-2');
        $treffer = $this->trefferAnlegen($anna, $a);

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertResponseIsSuccessful();
        $formulare = $crawler->filter('.detail-anzeigen form.anzeige-vorschlagen');
        self::assertCount(2, $formulare);
        self::assertSame('Ist eigene Stelle?', trim($formulare->first()->filter('button')->text()));
        self::assertCount(0, $crawler->filter('form.anzeige-trennen'), 'Trennen gibt es nur für Admins');

        self::mockTime(new \DateTimeImmutable('2026-12-02 10:15:00'));
        $this->client->submit($crawler->filter('form.anzeige-vorschlagen[action$="/anzeige/'.$b->getId().'/vorschlagen"]')->form());

        self::assertResponseRedirects('/treffer/'.$treffer->getId().'#anzeigen');
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('Vorschlag ist beim Admin', $crawler->filter('.hinweis.erfolg')->text());
        self::assertSame('vorgeschlagen am 02.12.2026', $this->vorschlagBei($crawler, $b));
        self::assertNull($this->vorschlagBei($crawler, $a));
        self::assertCount(1, $crawler->filter('form.anzeige-vorschlagen'), 'nur noch an der anderen Anzeige');
        self::assertCount(2, $crawler->filter('.detail-anzeigen > li'), 'bis zur Entscheidung bleibt alles, wie es ist');

        $vorschlaege = $this->vorschlaege();
        self::assertCount(1, $vorschlaege);
        self::assertSame($b->getId(), $vorschlaege[0]->getAnzeige()->getId());
        self::assertSame($anna->getId(), $vorschlaege[0]->getJobsuchender()?->getId());
        self::assertEquals(new \DateTimeImmutable('2026-12-02 10:15:00'), $vorschlaege[0]->getVorgeschlagenAm());
        self::assertNull($vorschlaege[0]->getErgebnis());
        self::assertFalse($this->neuGeladen($b)->istGetrennt());
        self::assertSame([], $this->asyncNachrichten(NachTrennenSichten::class));
    }

    public function testHoechstensEinOffenerVorschlagJeJobsuchendemUndAnzeige(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $a = $this->baZuordnen('A-1');
        $b = $this->baZuordnen('A-2');
        $treffer = $this->trefferAnlegen($anna, $a);
        $this->client->request('GET', '/treffer/'.$treffer->getId());

        $this->client->request('POST', '/treffer/'.$treffer->getId().'/anzeige/'.$b->getId().'/vorschlagen', ['_token' => $this->token($b)]);
        $this->client->followRedirect();
        $this->client->request('POST', '/treffer/'.$treffer->getId().'/anzeige/'.$b->getId().'/vorschlagen', ['_token' => $this->token($b)]);

        self::assertResponseRedirects('/treffer/'.$treffer->getId().'#anzeigen');
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('schon vorgeschlagen', $crawler->filter('.hinweis.fehler')->text());
        self::assertCount(0, $crawler->filter('.hinweis.erfolg'));
        self::assertCount(1, $this->vorschlaege());
    }

    public function testAdminsSchlagenNichtVorSondernTrennen(): void
    {
        $admin = $this->anmelden('admin@example.org', istAdmin: true);
        $a = $this->baZuordnen('A-1');
        $this->baZuordnen('A-2');
        $treffer = $this->trefferAnlegen($admin, $a);

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertCount(0, $crawler->filter('form.anzeige-vorschlagen'));
        self::assertCount(2, $crawler->filter('form.anzeige-trennen'));

        $this->client->request('POST', '/treffer/'.$treffer->getId().'/anzeige/'.$a->getId().'/vorschlagen', ['_token' => 'egal']);
        self::assertResponseStatusCodeSame(403);
        self::assertSame([], $this->vorschlaege());
    }

    public function testOhneZweiteAnzeigeEinerAnderenQuelleGibtEsKeinenVorschlag(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $bob = $this->jobsuchendenAnlegen('bob@example.org');
        $a = $this->baZuordnen('A-1');
        $eigene = $this->zuordnen(new NormalisierteAnzeige(Anzeige::QUELLE_MANUELL, 'm-anna', 'Muster GmbH', 'PHP-Entwickler (m/w/d)', hinzugefuegtVon: $anna));
        $treffer = $this->trefferAnlegen($anna, $a);
        $bobsTreffer = $this->trefferAnlegen($bob, $a);

        // Anna sieht zwei Anzeigen, aber ihre eigene manuelle Anzeige sieht der Admin nicht, und neben ihr bleibt nur eine
        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertCount(2, $crawler->filter('.detail-anzeigen > li'));
        self::assertCount(0, $crawler->filter('form.anzeige-vorschlagen'));

        $this->client->request('POST', '/treffer/'.$treffer->getId().'/anzeige/'.$eigene->getId().'/vorschlagen', ['_token' => $this->token($eigene)]);
        self::assertResponseRedirects('/treffer/'.$treffer->getId().'#anzeigen');
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('lässt sich nicht vorschlagen', $crawler->filter('.hinweis.fehler')->text());

        // Ein fremder Treffer und eine unbekannte Anzeige gibt es für sie nicht
        $this->client->request('POST', '/treffer/'.$bobsTreffer->getId().'/anzeige/'.$a->getId().'/vorschlagen', ['_token' => $this->token($a)]);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('POST', '/treffer/'.$treffer->getId().'/anzeige/999999/vorschlagen', ['_token' => 'egal']);
        self::assertResponseStatusCodeSame(404);
        self::assertSame([], $this->vorschlaege());
    }

    /**
     * Mängelliste zu `245153b`, Mangel 1: Eine Anzeige aus einer Mail ist privat wie eine manuelle (ADR 0007, E6). Ihr
     * Empfänger bekommt an ihr kein „Ist eigene Stelle?“, sonst stünde sie als Vorschlag beim Admin.
     */
    public function testAnDerEigenenAnzeigeAusEinerMailGibtEsKeinenVorschlag(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $a = $this->baZuordnen('A-1');
        $b = $this->baZuordnen('A-2');
        $ausMail = $this->ausMailZuordnen($anna, '4000000001');
        self::assertSame($a->getStelle()->getId(), $ausMail->getStelle()->getId());
        $treffer = $this->trefferAnlegen($anna, $a);

        self::assertFalse(self::getContainer()->get(VorschlaegeZumTrennen::class)->darfVorschlagen($ausMail, $this->geladen($anna)));
        self::assertTrue(self::getContainer()->get(VorschlaegeZumTrennen::class)->darfVorschlagen($b, $this->geladen($anna)));

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertCount(3, $crawler->filter('.detail-anzeigen > li'));
        self::assertCount(2, $crawler->filter('form.anzeige-vorschlagen'));
        self::assertCount(0, $crawler->filter('form.anzeige-vorschlagen[action$="/anzeige/'.$ausMail->getId().'/vorschlagen"]'));

        // Am Knopf vorbei: kein Vorschlag
        $this->client->request('POST', '/treffer/'.$treffer->getId().'/anzeige/'.$ausMail->getId().'/vorschlagen', ['_token' => $this->token($ausMail)]);
        self::assertResponseRedirects('/treffer/'.$treffer->getId().'#anzeigen');
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('lässt sich nicht vorschlagen', $crawler->filter('.hinweis.fehler')->text());
        self::assertSame([], $this->vorschlaege());
    }

    /**
     * Mängelliste zu `245153b`, Mangel 1: Private Anzeigen anderer gibt es für den Admin nicht, auch nicht über die
     * Adressen der Statusseite und mit gültigem Token; er bekommt 404 statt eines Hinweises.
     */
    public function testPrivateAnzeigenGibtEsAufDerStatusseiteNicht(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $bob = $this->jobsuchendenAnlegen('bob@example.org');
        $this->baZuordnen('A-1');
        $this->baZuordnen('A-2');
        $ausMail = $this->ausMailZuordnen($anna, '4000000001');
        $manuell = $this->zuordnen(new NormalisierteAnzeige(Anzeige::QUELLE_MANUELL, 'm-bob', 'Muster GmbH', 'PHP-Entwickler (m/w/d)', hinzugefuegtVon: $bob));
        // Am Vorschlagen vorbei angelegt, damit nur die Prüfung im Controller greift
        $this->vorschlagen($anna, $ausMail, '2026-12-02 10:15:00');
        $this->anmelden('admin@example.org', istAdmin: true);
        $this->client->request('GET', '/status');

        foreach ([$ausMail, $manuell] as $anzeige) {
            foreach (['trennen', 'ablehnen'] as $aktion) {
                $this->client->request('POST', '/status/vorschlaege/'.$anzeige->getId().'/'.$aktion, ['_token' => $this->token($anzeige, 'vorschlag-'.$aktion.'-')]);
                self::assertResponseStatusCodeSame(404, $anzeige->getQuelle().' '.$aktion);
            }
        }

        self::assertFalse($this->neuGeladen($ausMail)->istGetrennt());
        self::assertFalse($this->neuGeladen($manuell)->istGetrennt());
        self::assertNull($this->vorschlaege()[0]->getErgebnis());
        self::assertSame([], $this->asyncNachrichten(NachTrennenSichten::class));
    }

    public function testUngueltigesTokenWirdAbgelehnt(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $a = $this->baZuordnen('A-1');
        $this->baZuordnen('A-2');
        $treffer = $this->trefferAnlegen($anna, $a);

        $this->client->request('POST', '/treffer/'.$treffer->getId().'/anzeige/'.$a->getId().'/vorschlagen', ['_token' => 'falsch']);

        self::assertResponseStatusCodeSame(403);
        self::assertSame([], $this->vorschlaege());
    }

    public function testDieStatusseiteZeigtDieOffenenVorschlaegeJeAnzeige(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $bob = $this->jobsuchendenAnlegen('bob@example.org');
        $a = $this->baZuordnen('A-1');
        $b = $this->baZuordnen('A-2');
        $this->vorschlagen($bob, $b, '2026-12-03 09:00:00');
        $this->vorschlagen($anna, $b, '2026-12-02 10:15:00');
        $this->vorschlagen($anna, $a, '2026-12-04 11:00:00');
        $this->anmelden('admin@example.org', istAdmin: true);

        $crawler = $this->client->request('GET', '/status');

        self::assertResponseIsSuccessful();
        $abschnitt = $crawler->filter('#vorschlaege-trennen');
        self::assertSame('Vorschläge zum Trennen', $abschnitt->filter('h2')->text());
        $zeilen = $abschnitt->filter('tbody tr');
        self::assertCount(2, $zeilen);
        // Der älteste Vorschlag zuerst
        $erste = $zeilen->first();
        self::assertStringContainsString('PHP-Entwickler (m/w/d)', $erste->filter('.vorschlag-stelle')->text());
        self::assertStringContainsString('Muster GmbH', $erste->filter('.vorschlag-stelle')->text());
        self::assertStringContainsString('A-2', $erste->filter('.vorschlag-anzeige')->text());
        self::assertSame('2', $erste->filter('.vorschlag-anzahl')->text());
        self::assertSame('02.12.2026 10:15', $erste->filter('.vorschlag-aeltester')->text());
        self::assertSame(['Trennen', 'Ablehnen'], $erste->filter('button')->each(static fn (Crawler $knopf): string => trim($knopf->text())));
        self::assertStringContainsString('nicht rückgängig', (string) $erste->filter('form.vorschlag-trennen')->attr('data-turbo-confirm'));
        self::assertStringContainsString('A-1', $zeilen->eq(1)->filter('.vorschlag-anzeige')->text());
        self::assertSame('1', $zeilen->eq(1)->filter('.vorschlag-anzahl')->text());
    }

    public function testOhneOffeneVorschlaegeSagtDieStatusseiteDas(): void
    {
        $this->anmelden('admin@example.org', istAdmin: true);

        $crawler = $this->client->request('GET', '/status');

        self::assertStringContainsString('Keine offenen Vorschläge.', $crawler->filter('#vorschlaege-trennen')->text());
    }

    public function testTrennenAufDerStatusseiteZeigtDemJobsuchendenGetrennt(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $bob = $this->jobsuchendenAnlegen('bob@example.org');
        $a = $this->baZuordnen('A-1');
        $b = $this->baZuordnen('A-2');
        $alteStelleId = $a->getStelle()->getId();
        $treffer = $this->trefferAnlegen($anna, $a);
        $this->vorschlagen($anna, $b, '2026-12-02 10:15:00');
        $this->vorschlagen($bob, $b, '2026-12-03 09:00:00');
        $this->anmelden('admin@example.org', istAdmin: true);

        $crawler = $this->client->request('GET', '/status');
        self::mockTime(new \DateTimeImmutable('2026-12-05 08:00:00'));
        $this->client->submit($crawler->filter('#vorschlaege-trennen form.vorschlag-trennen')->form());

        self::assertResponseRedirects('/status#vorschlaege-trennen');
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('ist jetzt eine eigene Stelle', $crawler->filter('.hinweis.erfolg')->text());
        self::assertStringContainsString('Keine offenen Vorschläge.', $crawler->filter('#vorschlaege-trennen')->text());

        $b = $this->neuGeladen($b);
        self::assertTrue($b->istGetrennt());
        self::assertNotSame($alteStelleId, $b->getStelle()->getId());
        self::assertSame(
            [Vorschlagsergebnis::Getrennt, Vorschlagsergebnis::Getrennt],
            array_map(static fn (VorschlagZumTrennen $v): ?Vorschlagsergebnis => $v->getErgebnis(), $this->vorschlaege()),
        );
        self::assertCount(1, $this->asyncNachrichten(NachTrennenSichten::class));

        // Anna sieht an ihrem Treffer der alten Stelle die abgetrennte Anzeige mit „getrennt“
        $this->client->loginUser($this->geladen($anna));
        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertCount(1, $crawler->filter('.detail-anzeigen > li:not(.anzeige-abgetrennt)'));
        $abgetrennt = $crawler->filter('.detail-anzeigen > li.anzeige-abgetrennt');
        self::assertCount(1, $abgetrennt);
        self::assertSame('vorgeschlagen am 02.12.2026 · getrennt', $abgetrennt->filter('.vorschlag-trennen')->text());
        self::assertSame('BA · vorgeschlagen am 02.12.2026 · getrennt · jetzt eine eigene Stelle', $abgetrennt->text(), 'ganze Zeile laut Entscheidung 10 des PO');
        self::assertCount(0, $crawler->filter('form.anzeige-vorschlagen'), 'neben A-1 bleibt keine zweite Anzeige');
    }

    public function testAblehnenZeigtDemJobsuchendenAbgelehntUndSperrtEinenNeuenVorschlag(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $a = $this->baZuordnen('A-1');
        $b = $this->baZuordnen('A-2');
        $treffer = $this->trefferAnlegen($anna, $a);
        $this->vorschlagen($anna, $b, '2026-12-02 10:15:00');
        $this->anmelden('admin@example.org', istAdmin: true);

        $crawler = $this->client->request('GET', '/status');
        $this->client->submit($crawler->filter('#vorschlaege-trennen form.vorschlag-ablehnen')->form());

        self::assertResponseRedirects('/status#vorschlaege-trennen');
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('abgelehnt', $crawler->filter('.hinweis.erfolg')->text());
        self::assertStringContainsString('Keine offenen Vorschläge.', $crawler->filter('#vorschlaege-trennen')->text());
        self::assertFalse($this->neuGeladen($b)->istGetrennt());
        self::assertSame(Vorschlagsergebnis::Abgelehnt, $this->vorschlaege()[0]->getErgebnis());
        self::assertSame([], $this->asyncNachrichten(NachTrennenSichten::class));

        $this->client->loginUser($this->geladen($anna));
        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertSame('vorgeschlagen am 02.12.2026 · abgelehnt', $this->vorschlagBei($crawler, $b));
        self::assertCount(0, $crawler->filter('form.anzeige-vorschlagen[action$="/anzeige/'.$b->getId().'/vorschlagen"]'));

        // Am Knopf vorbei: kein neuer Vorschlag
        $this->client->request('POST', '/treffer/'.$treffer->getId().'/anzeige/'.$b->getId().'/vorschlagen', ['_token' => $this->token($b)]);
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('abgelehnt', $crawler->filter('.hinweis')->text());
        self::assertCount(1, $this->vorschlaege());
        self::assertSame(Vorschlagsergebnis::Abgelehnt, $this->vorschlaege()[0]->getErgebnis());
    }

    public function testTrenntDerAdminInDerDetailansichtGeltenOffeneVorschlaegeAlsGetrennt(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $a = $this->baZuordnen('A-1');
        $b = $this->baZuordnen('A-2');
        $this->vorschlagen($anna, $b, '2026-12-02 10:15:00');
        $admin = $this->anmelden('admin@example.org', istAdmin: true);
        $treffer = $this->trefferAnlegen($admin, $a);

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        $this->client->submit($crawler->filter('form.anzeige-trennen[action$="/anzeige/'.$b->getId().'/trennen"]')->form());

        self::assertTrue($this->neuGeladen($b)->istGetrennt());
        self::assertSame(Vorschlagsergebnis::Getrennt, $this->vorschlaege()[0]->getErgebnis());
    }

    public function testNurAdminsEntscheiden(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $this->baZuordnen('A-1');
        $b = $this->baZuordnen('A-2');
        $this->vorschlagen($anna, $b, '2026-12-02 10:15:00');

        $this->client->request('POST', '/status/vorschlaege/'.$b->getId().'/trennen', ['_token' => 'egal']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/status/vorschlaege/'.$b->getId().'/ablehnen', ['_token' => 'egal']);
        self::assertResponseStatusCodeSame(403);

        $this->client->loginUser($this->jobsuchendenAnlegen('admin@example.org', istAdmin: true));
        $this->client->request('GET', '/status');
        $this->client->request('POST', '/status/vorschlaege/'.$b->getId().'/ablehnen', ['_token' => 'falsch']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/status/vorschlaege/999999/ablehnen', ['_token' => 'egal']);
        self::assertResponseStatusCodeSame(404);

        self::assertNull($this->vorschlaege()[0]->getErgebnis());
    }

    private function vorschlagBei(Crawler $crawler, Anzeige $anzeige): ?string
    {
        $zeile = $crawler->filter('.detail-anzeigen > li[data-anzeige="'.$anzeige->getId().'"] .vorschlag-trennen');

        return 0 === $zeile->count() ? null : $zeile->text();
    }

    private function vorschlagen(Jobsuchender $jobsuchender, Anzeige $anzeige, string $am): void
    {
        $this->em()->persist(new VorschlagZumTrennen($anzeige, $jobsuchender, new \DateTimeImmutable($am)));
        $this->em()->flush();
    }

    /**
     * @return list<VorschlagZumTrennen>
     */
    private function vorschlaege(): array
    {
        $this->em()->clear();

        return $this->em()->getRepository(VorschlagZumTrennen::class)->findBy([], ['id' => 'ASC']);
    }

    private function anmelden(string $email, bool $istAdmin = false): Jobsuchender
    {
        $jobsuchender = $this->jobsuchendenAnlegen($email, $istAdmin);
        $this->client->loginUser($jobsuchender);

        return $jobsuchender;
    }

    private function geladen(Jobsuchender $jobsuchender): Jobsuchender
    {
        $geladen = $this->em()->find(Jobsuchender::class, $jobsuchender->getId());
        self::assertInstanceOf(Jobsuchender::class, $geladen);

        return $geladen;
    }

    private function baZuordnen(string $referenznummer): Anzeige
    {
        $normalisiert = self::getContainer()->get(BaNormalisierung::class)->normalisieren([
            'referenznummer' => $referenznummer,
            'firma' => 'Muster GmbH',
            'stellenangebotsTitel' => 'PHP-Entwickler (m/w/d)',
        ], null);

        return $this->zuordnen($normalisiert);
    }

    /**
     * Eine Stelle aus einer LinkedIn-Mail an den Jobsuchenden, wie AnzeigenAusMail sie anlegt (#251).
     */
    private function ausMailZuordnen(Jobsuchender $empfaenger, string $linkedinId): Anzeige
    {
        return $this->zuordnen(new NormalisierteAnzeige(
            quelle: Anzeige::QUELLE_LINKEDIN,
            externeId: $empfaenger->getId().':'.$linkedinId,
            firma: 'Muster GmbH',
            titel: 'PHP-Entwickler (m/w/d)',
            url: 'https://www.linkedin.com/jobs/view/'.$linkedinId.'/',
            hinzugefuegtVon: $empfaenger,
        ));
    }

    private function zuordnen(NormalisierteAnzeige $anzeige): Anzeige
    {
        return self::getContainer()->get(Zuordnung::class)->zuordnen($anzeige)->anzeige;
    }

    private function trefferAnlegen(Jobsuchender $jobsuchender, Anzeige $anzeige): Sichtung
    {
        $sichtung = new Sichtung($jobsuchender, $anzeige->getStelle(), new \DateTimeImmutable('2026-12-01 08:30:00'));
        $sichtung->ergebnisUebernehmen(new Sichtungsergebnis([1], [], null), new \DateTimeImmutable('2026-12-01 08:30:00'));
        $this->em()->persist($sichtung);
        $this->em()->flush();

        return $sichtung;
    }

    /**
     * Ein gültiges Token für das Formular einer Anzeige, auch wenn die Seite es nicht zeigt.
     */
    private function token(Anzeige $anzeige, string $praefix = 'anzeige-vorschlagen-'): string
    {
        $session = $this->client->getRequest()->getSession();
        $token = bin2hex(random_bytes(16));
        $session->set('_csrf/'.$praefix.$anzeige->getId(), $token);
        $session->save();

        return $token;
    }

    private function neuGeladen(Anzeige $anzeige): Anzeige
    {
        $this->em()->clear();
        $geladen = self::getContainer()->get(AnzeigeRepository::class)->find($anzeige->getId());
        self::assertInstanceOf(Anzeige::class, $geladen);

        return $geladen;
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
