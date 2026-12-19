<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Anzeige;
use App\Entity\Bewertung;
use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Message\NachTrennenSichten;
use App\Repository\AnzeigeRepository;
use App\Service\Ba\BaNormalisierung;
use App\Service\Bewertung\Bewertungsantwort;
use App\Service\Sichtung\Sichtungsergebnis;
use App\Service\Zuordnung\NormalisierteAnzeige;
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
 * „Ist eigene Stelle“ in der Detailansicht (Konzept § 4.4 Punkt 3, § 4.7 Punkt 2, #233): Nur ein Admin trennt, nach
 * einer Rückfrage, an einer Stelle mit mindestens zwei Anzeigen, die er sieht.
 */
final class TrennenControllerTest extends WebTestCase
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

    public function testEinAdminSiehtAnJederAnzeigeIstEigeneStelleMitRueckfrage(): void
    {
        $admin = $this->anmelden('admin@example.org', istAdmin: true);
        $a = $this->baZuordnen('A-1');
        $b = $this->baZuordnen('A-2');
        $treffer = $this->trefferAnlegen($admin, $a);

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());

        self::assertResponseIsSuccessful();
        $formulare = $crawler->filter('.detail-anzeigen form.anzeige-trennen');
        self::assertCount(2, $formulare);
        self::assertSame(
            ['/treffer/'.$treffer->getId().'/anzeige/'.$a->getId().'/trennen', '/treffer/'.$treffer->getId().'/anzeige/'.$b->getId().'/trennen'],
            $formulare->each(static fn (Crawler $f): string => (string) $f->attr('action')),
        );
        self::assertSame('Ist eigene Stelle', trim($formulare->first()->filter('button')->text()));
        self::assertStringContainsString('nicht rückgängig', (string) $formulare->first()->attr('data-turbo-confirm'));
    }

    public function testMitNurEinerAnzeigeGibtEsKeinTrennen(): void
    {
        $admin = $this->anmelden('admin@example.org', istAdmin: true);
        $treffer = $this->trefferAnlegen($admin, $this->baZuordnen('A-1'));

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('.detail-anzeigen li'));
        self::assertCount(0, $crawler->filter('form.anzeige-trennen'));
    }

    public function testAndereSehenKeinTrennenUndDuerfenNicht(): void
    {
        $anna = $this->anmelden('anna@example.org');
        $a = $this->baZuordnen('A-1');
        $this->baZuordnen('A-2');
        $treffer = $this->trefferAnlegen($anna, $a);

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertCount(2, $crawler->filter('.detail-anzeigen li'));
        self::assertCount(0, $crawler->filter('form.anzeige-trennen'));

        $this->client->request('POST', '/treffer/'.$treffer->getId().'/anzeige/'.$a->getId().'/trennen', ['_token' => 'egal']);
        self::assertResponseStatusCodeSame(403);
        self::assertFalse($this->neuGeladen($a)->istGetrennt());
    }

    public function testFremdeManuelleAnzeigenVerratenSichNicht(): void
    {
        $admin = $this->anmelden('admin@example.org', istAdmin: true);
        $bob = $this->jobsuchendenAnlegen('bob@example.org');
        $a = $this->baZuordnen('A-1');
        $m = $this->zuordnen(new NormalisierteAnzeige(Anzeige::QUELLE_MANUELL, 'm-bob', 'Muster GmbH', 'PHP-Entwickler (m/w/d)', hinzugefuegtVon: $bob));
        $treffer = $this->trefferAnlegen($admin, $a);

        // Der Admin sieht nur eine Anzeige: kein Trennen, auch nicht an der BA-Anzeige
        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertCount(1, $crawler->filter('.detail-anzeigen li'));
        self::assertCount(0, $crawler->filter('form.anzeige-trennen'));

        // Bobs Anzeige gibt es für ihn nicht, wie eine unbekannte
        $this->client->request('POST', '/treffer/'.$treffer->getId().'/anzeige/'.$m->getId().'/trennen', ['_token' => $this->token($m)]);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('POST', '/treffer/'.$treffer->getId().'/anzeige/999999/trennen', ['_token' => 'egal']);
        self::assertResponseStatusCodeSame(404);

        // Am Knopf vorbei: abgelehnt mit derselben Meldung wie bei einer Stelle mit nur einer Anzeige
        $this->client->request('POST', '/treffer/'.$treffer->getId().'/anzeige/'.$a->getId().'/trennen', ['_token' => $this->token($a)]);
        self::assertResponseRedirects('/treffer/'.$treffer->getId().'#anzeigen');
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('lässt sich nicht trennen', $crawler->filter('.hinweis.fehler')->text());
        self::assertFalse($this->neuGeladen($a)->istGetrennt());
        self::assertFalse($this->neuGeladen($m)->istGetrennt());
        self::assertSame([], $this->asyncNachrichten(NachTrennenSichten::class));
    }

    public function testUngueltigesTokenWirdAbgelehnt(): void
    {
        $admin = $this->anmelden('admin@example.org', istAdmin: true);
        $a = $this->baZuordnen('A-1');
        $this->baZuordnen('A-2');
        $treffer = $this->trefferAnlegen($admin, $a);

        $this->client->request('POST', '/treffer/'.$treffer->getId().'/anzeige/'.$a->getId().'/trennen', ['_token' => 'falsch']);

        self::assertResponseStatusCodeSame(403);
        self::assertFalse($this->neuGeladen($a)->istGetrennt());
    }

    public function testTrennenMachtDieAnzeigeZurEigenenStelleUndDieBewertungVeraltet(): void
    {
        $admin = $this->anmelden('admin@example.org', istAdmin: true);
        $a = $this->baZuordnen('A-1');
        $b = $this->baZuordnen('A-2');
        $alteStelleId = $a->getStelle()->getId();
        $treffer = $this->trefferAnlegen($admin, $a);
        $this->em()->persist(new Bewertung($treffer, Bewertungsantwort::pruefen(['score' => 70, 'begruendung' => 'Passt.', 'pro' => [], 'contra' => [], 'datengrundlage' => 'mittel', 'aus_text' => []]), 'claude-haiku-5-5', 1, new \DateTimeImmutable('2026-12-01 09:00:00')));
        $this->em()->flush();

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        self::assertCount(0, $crawler->filter('.bewertung-veraltet'));
        $formular = $crawler->filter('form.anzeige-trennen')->eq(1)->form();
        self::mockTime(new \DateTimeImmutable('2026-12-02 10:00:00'));
        $this->client->submit($formular);

        self::assertResponseRedirects('/treffer/'.$treffer->getId().'#anzeigen');
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('ist jetzt eine eigene Stelle', $crawler->text());
        self::assertCount(1, $crawler->filter('.detail-anzeigen li'));
        self::assertCount(0, $crawler->filter('form.anzeige-trennen'));
        self::assertStringContainsString('Veraltet: Am 02.12.2026 wurde eine Anzeige von dieser Stelle abgetrennt.', $crawler->filter('.bewertung-veraltet')->text());

        $b = $this->neuGeladen($b);
        self::assertTrue($b->istGetrennt());
        self::assertNotSame($alteStelleId, $b->getStelle()->getId());
        self::assertSame($alteStelleId, $this->em()->find(Sichtung::class, $treffer->getId())?->getStelle()->getId());
        self::assertEquals(
            [new NachTrennenSichten((int) $alteStelleId, (int) $b->getStelle()->getId())],
            $this->asyncNachrichten(NachTrennenSichten::class),
        );
    }

    /**
     * Mängelliste zu `a12ab1b`, Mangel 2: Trennt der Admin seine eigene manuelle Anzeige ab, ist sie an der neuen Stelle
     * sein Treffer (§ 4.3), auch ohne aktives Suchprofil; er findet sie in der Detailansicht.
     */
    public function testEigeneManuelleAnzeigeIstDanachEinEigenerTreffer(): void
    {
        $admin = $this->anmelden('admin@example.org', istAdmin: true);
        $a = $this->baZuordnen('A-1');
        $m = $this->zuordnen(new NormalisierteAnzeige(Anzeige::QUELLE_MANUELL, 'm-admin', 'Muster GmbH', 'PHP-Entwickler (m/w/d)', beschreibung: 'Text des Admins', hinzugefuegtVon: $admin));
        $treffer = $this->trefferAnlegen($admin, $a);

        $crawler = $this->client->request('GET', '/treffer/'.$treffer->getId());
        $this->client->submit($crawler->filter('form.anzeige-trennen[action$="/anzeige/'.$m->getId().'/trennen"]')->form());

        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('Deine Anzeige ist jetzt eine eigene Stelle und dort dein Treffer.', $crawler->filter('.hinweis.erfolg')->text());
        $neueStelleId = $this->neuGeladen($m)->getStelle()->getId();
        $neuerTreffer = $this->em()->getRepository(Sichtung::class)->findOneBy(['stelle' => $neueStelleId, 'jobsuchender' => $admin->getId()]);
        self::assertInstanceOf(Sichtung::class, $neuerTreffer);
        self::assertTrue($neuerTreffer->istTreffer());

        $crawler = $this->client->request('GET', '/treffer/'.$neuerTreffer->getId());
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Text des Admins', $crawler->text());
    }

    private function anmelden(string $email, bool $istAdmin = false): Jobsuchender
    {
        $jobsuchender = $this->jobsuchendenAnlegen($email, $istAdmin);
        $this->client->loginUser($jobsuchender);

        return $jobsuchender;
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
    private function token(Anzeige $anzeige): string
    {
        $session = $this->client->getRequest()->getSession();
        $token = bin2hex(random_bytes(16));
        $session->set('_csrf/anzeige-trennen-'.$anzeige->getId(), $token);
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
