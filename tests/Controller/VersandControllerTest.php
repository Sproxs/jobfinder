<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Anschreiben;
use App\Entity\AutomatischeBewerbung;
use App\Entity\AutomatischeBewerbungZustand;
use App\Entity\Bewerbungsstand;
use App\Entity\Jobsuchender;
use App\Entity\Postfach;
use App\Entity\Sichtung;
use App\Entity\StandVerlauf;
use App\Entity\Stelle;
use App\Entity\Versandmodus;
use App\Service\AutomatischeBewerbung\Bewerbungsvorbereitung;
use App\Service\Llm\ApiKeyVerschluesselung;
use App\Service\Sichtung\Sichtungsergebnis;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/**
 * Schalter für den Versand automatischer Bewerbungen (Konzept § 4.12, #303): Aus (Standard), Probelauf, Echt; „Echt“
 * fragt nach und nennt, wie viele Bewerbungen aus dem Probelauf nachgeholt werden; nur für freigegebene Konten.
 * Dazu „Verwerfen“ an einer Bewerbung aus dem Probelauf in der Detailansicht.
 */
final class VersandControllerTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use JobsuchendeAnlegen;
    use TestzustandZuruecksetzen;

    private const string JETZT = '2026-12-29 14:00:00';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        self::mockTime(new \DateTimeImmutable(self::JETZT, new \DateTimeZone('Europe/Berlin')));
    }

    public function testOhneFreigabeGibtEsDenSchalterNichtUndDieAktionenErgeben404(): void
    {
        $this->anmelden(freigegeben: false);

        $crawler = $this->client->request('GET', '/einstellungen');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('#versand'));

        $this->client->request('POST', '/einstellungen/versand', ['_token' => 'egal', 'versand' => 'probelauf']);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/einstellungen/versand/echt');
        self::assertResponseStatusCodeSame(404);
        $this->client->request('POST', '/einstellungen/versand/echt', ['_token' => 'egal']);
        self::assertResponseStatusCodeSame(404);
    }

    public function testStandardIstAus(): void
    {
        $anna = $this->anmelden();
        self::assertSame(Versandmodus::Aus, $anna->getVersand());
        self::assertNull($anna->getVersandEingeschaltetAm());
        self::assertSame('aus', $this->em()->getConnection()->fetchOne('SELECT versand FROM jobsuchender WHERE id = ?', [$anna->getId()]));

        $crawler = $this->client->request('GET', '/einstellungen');
        self::assertStringContainsString('Versand: Aus', $crawler->filter('#versand .versand-stand')->text());
        self::assertSame('aus', $crawler->filter('#versand input[name="versand"][checked]')->attr('value'));
        self::assertSame(['aus', 'probelauf', 'echt'], $crawler->filter('#versand input[name="versand"]')->each(static fn ($feld): ?string => $feld->attr('value')));
    }

    public function testSchalterUndRueckfrageSagenDassAuchAeltereTrefferDabeiSind(): void
    {
        $this->anmelden(Versandmodus::Probelauf);

        $crawler = $this->client->request('GET', '/einstellungen');
        self::assertStringContainsString('auch ältere Treffer von vor dem Einschalten', $crawler->filter('#versand .versand-aeltere')->text());
        self::assertStringContainsString('wenn sie eine Bewerbungsadresse haben', $crawler->filter('#versand .versand-aeltere')->text());
        // Bewerbungsauswahl::kommtInFrage() mit PassenderTreffer nimmt ältere Treffer bei „Neu“ und „Gemerkt“ (#344)
        self::assertStringContainsString('solange sie auf „Neu“ oder „Gemerkt“ stehen', $crawler->filter('#versand .versand-aeltere')->text());
        self::assertStringNotContainsString('neue Treffer ab dem Einschalten', $crawler->filter('#versand')->text());
        self::assertStringNotContainsString('Neue Treffer', $crawler->filter('#bewerbung_schwelle_hilfe')->text());
        self::assertStringContainsString('ältere von vor dem Einschalten erst mit Bewerbungsadresse', $crawler->filter('#bewerbung_schwelle_hilfe')->text());
        $zeiten = $crawler->filter('#versand .versand-zeiten')->text();
        self::assertStringContainsString('die erste des Tages frühestens zu einer zufälligen Uhrzeit zwischen 7:01 und 7:15 Uhr, jede weitere 3 bis 12 Minuten nach der vorigen', $zeiten);
        self::assertStringContainsString('„Abschicken“ frei, geht sie ohne Abstand innerhalb einer Minute raus', $zeiten);
        self::assertStringNotContainsString('geht ab 7 Uhr raus', $crawler->filter('#versand')->text());

        $crawler = $this->client->request('GET', '/einstellungen/versand/echt');
        self::assertStringContainsString('Auch ältere Treffer von vor dem Einschalten sind dabei', $crawler->filter('#versand-echt .versand-echt-aeltere')->text());
        self::assertStringContainsString('sobald er eine Bewerbungsadresse hat', $crawler->filter('#versand-echt .versand-echt-aeltere')->text());
        self::assertStringContainsString('Sie gehen einzeln raus, auch die nachgeholten', $crawler->filter('#versand-echt .versand-echt-zeiten')->text());
    }

    public function testProbelaufUndAusSchaltenSofortOhneRueckfrage(): void
    {
        $anna = $this->anmelden();

        $crawler = $this->client->request('GET', '/einstellungen');
        $formular = $crawler->filter('#versand form.versand-formular')->form(['versand' => 'probelauf']);
        $this->client->submit($formular);
        self::assertResponseRedirects('/einstellungen#versand', 303);
        $anna = $this->konto($anna);
        self::assertSame(Versandmodus::Probelauf, $anna->getVersand());
        self::assertEquals(new \DateTimeImmutable(self::JETZT), $anna->getVersandEingeschaltetAm());

        $this->client->request('POST', '/einstellungen/versand', ['_token' => $this->csrfToken('versand'), 'versand' => 'aus']);
        self::assertResponseRedirects('/einstellungen#versand', 303);
        $anna = $this->konto($anna);
        self::assertSame(Versandmodus::Aus, $anna->getVersand());
        self::assertNull($anna->getVersandEingeschaltetAm());
    }

    public function testEchtFragtNachUndNenntDieZahlDerNachzuholendenBewerbungen(): void
    {
        $anna = $this->anmelden(Versandmodus::Probelauf);
        $this->probelaufBewerbung($anna, 'Muster GmbH');
        $this->probelaufBewerbung($anna, 'Zweite GmbH');
        $verworfen = $this->probelaufBewerbung($anna, 'Dritte GmbH');
        $verworfen->getSichtung()->standWechseln(Bewerbungsstand::Verworfen, new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();

        $crawler = $this->client->request('GET', '/einstellungen');
        $this->client->submit($crawler->filter('#versand form.versand-formular')->form(['versand' => 'echt']));

        self::assertResponseRedirects('/einstellungen/versand/echt', 303);
        self::assertSame(Versandmodus::Probelauf, $this->konto($anna)->getVersand(), 'erst nach der Rückfrage');
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('2 Bewerbungen aus dem Probelauf werden nachgeholt', $crawler->filter('#versand-echt .versand-echt-nachholen')->text());
        self::assertStringContainsString('einen verworfenen Treffer holt der Jobfinder nicht nach', $crawler->filter('#versand-echt .versand-echt-nachholen')->text());

        $this->client->submit($crawler->filter('#versand-echt form.versand-echt-bestaetigen')->form());
        self::assertResponseRedirects('/einstellungen#versand', 303);
        $anna = $this->konto($anna);
        self::assertSame(Versandmodus::Echt, $anna->getVersand());
        self::assertEquals(new \DateTimeImmutable('2026-12-28 10:00:00'), $anna->getVersandEingeschaltetAm(), 'der Wechsel aus dem Probelauf schaltet nicht neu ein');
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('auch 2 aus dem Probelauf', $crawler->filter('.hinweis.erfolg')->text());
    }

    public function testRueckfrageZaehltImProbelaufBearbeiteteNichtMitUndNenntSieGesondert(): void
    {
        $anna = $this->anmelden(Versandmodus::Probelauf);
        $this->probelaufBewerbung($anna, 'Muster GmbH');
        $bearbeitet = $this->probelaufBewerbung($anna, 'Zweite GmbH');
        $anschreiben = $this->em()->getRepository(Anschreiben::class)->findOneBy(['sichtung' => $bearbeitet->getSichtung()]) ?? self::fail();
        $anschreiben->textAendern(self::getContainer()->get(ApiKeyVerschluesselung::class)->verschluesseln('Sehr geehrte Damen und Herren, ich bewerbe mich gern.'), new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();

        $crawler = $this->client->request('GET', '/einstellungen/versand/echt');

        self::assertResponseIsSuccessful();
        $text = $crawler->filter('#versand-echt .versand-echt-nachholen')->text();
        self::assertStringContainsString('1 Bewerbung aus dem Probelauf wird nachgeholt', $text);
        $bearbeitet = $crawler->filter('#versand-echt .versand-echt-bearbeitet')->text();
        self::assertStringContainsString('1 Bewerbung hast du im Probelauf bearbeitet', $bearbeitet);
        self::assertStringContainsString('„Erneut vorbereiten“', $bearbeitet, 'nennt den Weg, wie sie nach bestandener Prüfung nachgeholt wird');
    }

    public function testRueckfrageNenntVersandfertigeDieNochNichtImProbelaufGingenGesondert(): void
    {
        $anna = $this->anmelden(Versandmodus::Probelauf);
        $this->probelaufBewerbung($anna, 'Muster GmbH');
        $this->probelaufBewerbung($anna, 'Zweite GmbH', verschickt: false);

        $crawler = $this->client->request('GET', '/einstellungen/versand/echt');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('1 Bewerbung aus dem Probelauf wird nachgeholt', $crawler->filter('#versand-echt .versand-echt-nachholen')->text());
        $versandfertig = $crawler->filter('#versand-echt .versand-echt-versandfertig')->text();
        self::assertStringContainsString('1 versandfertige Bewerbung ging mit ihrem jetzigen Text noch nicht im Probelauf an dich', $versandfertig);
        self::assertStringContainsString('geht ebenfalls an die Firma', $versandfertig);

        $this->client->submit($crawler->filter('#versand-echt form.versand-echt-bestaetigen')->form());
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('auch 1 aus dem Probelauf und 1 versandfertige, die mit ihrem jetzigen Text noch nicht im Probelauf an dich ging', $crawler->filter('.hinweis.erfolg')->text());
    }

    public function testOhneVersandfertigeFehltDerAbsatz(): void
    {
        $anna = $this->anmelden(Versandmodus::Probelauf);
        $this->probelaufBewerbung($anna, 'Muster GmbH');

        $crawler = $this->client->request('GET', '/einstellungen/versand/echt');

        self::assertCount(0, $crawler->filter('#versand-echt .versand-echt-versandfertig'));
    }

    public function testHinweisOhnePostfachUndBeiPausiertemVersand(): void
    {
        $anna = $this->anmelden(Versandmodus::Probelauf);
        $crawler = $this->client->request('GET', '/einstellungen');
        self::assertCount(1, $crawler->filter('#versand .versand-ohne-postfach'));

        $postfach = new Postfach($this->konto($anna), 'anna@example.org', self::getContainer()->get(ApiKeyVerschluesselung::class)->verschluesseln('app-passwort'), 'smtp.example.org', 465, new \DateTimeImmutable('2026-12-28 10:00:00'));
        $postfach->anmeldungAbgelehnt(new \DateTimeImmutable('2026-12-29 09:30:00'));
        $this->em()->persist($postfach);
        $this->em()->flush();

        $crawler = $this->client->request('GET', '/einstellungen');
        self::assertCount(0, $crawler->filter('#versand .versand-ohne-postfach'));
        self::assertStringContainsString('seit 29.12.2026, 09:30 Uhr', $crawler->filter('#versand .versand-pausiert')->text());
    }

    public function testEchtOhneBestaetigungMitFalschemTokenAendertNichts(): void
    {
        $anna = $this->anmelden();

        $this->client->request('POST', '/einstellungen/versand/echt', ['_token' => 'falsch']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/einstellungen/versand', ['_token' => 'falsch', 'versand' => 'probelauf']);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(Versandmodus::Aus, $this->konto($anna)->getVersand());
    }

    public function testVerwerfenSetztDenTrefferAufVerworfenMitGrundUndVerlauf(): void
    {
        $anna = $this->anmelden(Versandmodus::Probelauf);
        $bewerbung = $this->probelaufBewerbung($anna, 'Muster GmbH');
        $id = $bewerbung->getSichtung()->getId();

        $crawler = $this->client->request('GET', '/treffer/'.$id);
        self::assertStringContainsString('Im Probelauf an dich verschickt', $crawler->filter('#automatische-bewerbung .automatische-bewerbung-stand')->text());
        self::assertSame('jobs@muster.example', $crawler->filter('#automatische-bewerbung .automatische-bewerbung-empfaenger')->text());
        self::assertStringContainsString('Versand: Probelauf', $crawler->filter('#automatische-bewerbung .automatische-bewerbung-versand')->text());
        $this->client->submit($crawler->filter('#automatische-bewerbung form.automatische-bewerbung-verwerfen')->form(['verwerfgrund' => 'zu weit weg']));

        self::assertResponseRedirects('/treffer/'.$id.'#automatische-bewerbung', 303);
        $sichtung = $this->em()->find(Sichtung::class, $id) ?? self::fail();
        self::assertSame(Bewerbungsstand::Verworfen, $sichtung->getBewerbungsstand());
        self::assertSame('zu weit weg', $sichtung->getVerwerfgrund());
        self::assertCount(1, $this->em()->getRepository(StandVerlauf::class)->findBy(['sichtung' => $sichtung, 'nach' => Bewerbungsstand::Verworfen]));

        $crawler = $this->client->request('GET', '/treffer/'.$id);
        self::assertCount(0, $crawler->filter('#automatische-bewerbung form.automatische-bewerbung-verwerfen'), 'schon verworfen');
    }

    public function testVerwerfenMitFalschemTokenErgibt403(): void
    {
        $anna = $this->anmelden(Versandmodus::Probelauf);
        $bewerbung = $this->probelaufBewerbung($anna, 'Muster GmbH');

        $this->client->request('POST', '/treffer/'.$bewerbung->getSichtung()->getId().'/bewerbung/verwerfen', ['_token' => 'falsch']);
        self::assertResponseStatusCodeSame(403);
    }

    public function testEchtVerschickteZeigtEmpfaengerUndSperrtErneutesVorbereiten(): void
    {
        $anna = $this->anmelden(Versandmodus::Echt);
        $bewerbung = $this->probelaufBewerbung($anna, 'Muster GmbH', probelauf: false);
        $id = $bewerbung->getSichtung()->getId();

        $crawler = $this->client->request('GET', '/treffer/'.$id);
        self::assertStringContainsString('Verschickt', $crawler->filter('#automatische-bewerbung .automatische-bewerbung-stand')->text());
        self::assertStringContainsString('verschickt an jobs@muster.example', $crawler->filter('#automatische-bewerbung .automatische-bewerbung-verschickt')->text());
        self::assertStringContainsString('ich bewerbe mich', $crawler->filter('#automatische-bewerbung .automatische-bewerbung-verschickter-text')->text());
        self::assertNotNull($crawler->filter('#automatische-bewerbung form.automatische-bewerbung-vorbereiten button')->attr('disabled'));
        self::assertSame(Bewerbungsvorbereitung::VERSCHICKT, $crawler->filter('#automatische-bewerbung-gesperrt')->text());
        self::assertCount(0, $crawler->filter('#automatische-bewerbung form.automatische-bewerbung-verwerfen'));
    }

    public function testDieDetailansichtZeigtJedeVerschickteMailAuchDieAusDemProbelauf(): void
    {
        $anna = $this->anmelden(Versandmodus::Echt);
        $bewerbung = $this->probelaufBewerbung($anna, 'Muster GmbH');
        $verschluesselung = self::getContainer()->get(ApiKeyVerschluesselung::class);
        $bewerbung->neuAnstossen(new \DateTimeImmutable('2026-12-29 10:00:00'));
        $bewerbung->abschliessen([], null, new \DateTimeImmutable('2026-12-29 10:00:00'));
        $bewerbung->verschickt(false, $verschluesselung->verschluesseln('jobs@muster.example'), false, $verschluesselung->verschluesseln('Zweiter Text, echt verschickt.'), [], new \DateTimeImmutable('2026-12-29 11:00:00'));
        $this->em()->flush();

        $crawler = $this->client->request('GET', '/treffer/'.$bewerbung->getSichtung()->getId());

        $mails = $crawler->filter('#automatische-bewerbung .automatische-bewerbung-verschickt');
        self::assertCount(2, $mails, 'die Mail aus dem Probelauf bleibt neben der echten stehen');
        self::assertStringContainsString('29.12.2026, 11:00 Uhr verschickt an jobs@muster.example', $mails->eq(0)->text(), 'neueste zuerst');
        self::assertStringContainsString('Zweiter Text, echt verschickt.', $mails->eq(0)->text());
        self::assertStringContainsString('29.12.2026, 09:00 Uhr im Probelauf an deine eigene Adresse verschickt', $mails->eq(1)->text());
        self::assertStringContainsString('ich bewerbe mich', $mails->eq(1)->text());
    }

    private function anmelden(Versandmodus $versand = Versandmodus::Aus, bool $freigegeben = true): Jobsuchender
    {
        $jobsuchender = $this->jobsuchendenAnlegen('anna@example.org');
        if ($freigegeben) {
            $jobsuchender->automatischBewerbenFreigeben(new \DateTimeImmutable('2026-12-28 09:00:00'));
        }
        $jobsuchender->versandSchalten($versand, new \DateTimeImmutable('2026-12-28 10:00:00'));
        $this->em()->flush();
        $this->client->loginUser($jobsuchender);

        return $jobsuchender;
    }

    private function konto(Jobsuchender $jobsuchender): Jobsuchender
    {
        $this->em()->clear();

        return $this->em()->find(Jobsuchender::class, $jobsuchender->getId()) ?? self::fail();
    }

    /**
     * Eine im Probelauf (oder echt) verschickte Bewerbung, wie sie AutomatischeBewerbungVersand hinterlässt.
     */
    private function probelaufBewerbung(Jobsuchender $jobsuchender, string $firma, bool $probelauf = true, bool $verschickt = true): AutomatischeBewerbung
    {
        $am = new \DateTimeImmutable('2026-12-01 10:00:00');
        $konto = $this->em()->find(Jobsuchender::class, $jobsuchender->getId()) ?? self::fail();
        $stelle = new Stelle($firma, 'PHP-Entwickler', $am);
        $stelle->setBeschreibung('Bitte senden Sie Ihre Bewerbung an jobs@muster.example.');
        $sichtung = new Sichtung($konto, $stelle, $am);
        $sichtung->ergebnisUebernehmen(new Sichtungsergebnis([1], []), $am);
        $verschluesselung = self::getContainer()->get(ApiKeyVerschluesselung::class);
        $text = 'Sehr geehrte Damen und Herren, ich bewerbe mich.';
        $anschreiben = new Anschreiben($sichtung, $am);
        $anschreiben->textAendern($verschluesselung->verschluesseln($text), $am);
        $bewerbung = new AutomatischeBewerbung($sichtung, $am);
        $bewerbung->geschrieben(Bewerbungsvorbereitung::pruefsumme($text), 4, 'Bewerbung als PHP-Entwickler', false, false, $am);
        $bewerbung->abschliessen([], null, $am);
        if (!$verschickt) {
            foreach ([$stelle, $sichtung, $anschreiben, $bewerbung] as $entitaet) {
                $this->em()->persist($entitaet);
            }
            $this->em()->flush();
            self::assertSame(AutomatischeBewerbungZustand::Bereit, $bewerbung->getZustand());

            return $bewerbung;
        }
        $bewerbung->verschickt($probelauf, $verschluesselung->verschluesseln('jobs@muster.example'), false, $verschluesselung->verschluesseln($text), [], new \DateTimeImmutable('2026-12-29 09:00:00'));
        if (!$probelauf) {
            $sichtung->standWechseln(Bewerbungsstand::Beworben, new \DateTimeImmutable('2026-12-29 09:00:00'));
        }
        foreach ([$stelle, $sichtung, $anschreiben, $bewerbung] as $entitaet) {
            $this->em()->persist($entitaet);
        }
        $this->em()->flush();
        self::assertSame($probelauf ? AutomatischeBewerbungZustand::ProbelaufVerschickt : AutomatischeBewerbungZustand::Verschickt, $bewerbung->getZustand());

        return $bewerbung;
    }

    private function csrfToken(string $id): string
    {
        $this->client->request('GET', '/einstellungen');
        $session = $this->client->getRequest()->getSession();
        $anfrage = new Request();
        $anfrage->setSession($session);
        $stapel = self::getContainer()->get(RequestStack::class);
        $stapel->push($anfrage);
        try {
            $tokenManager = self::getContainer()->get('security.csrf.token_manager');
            self::assertInstanceOf(CsrfTokenManagerInterface::class, $tokenManager);
            $token = $tokenManager->getToken($id)->getValue();
        } finally {
            $stapel->pop();
        }
        $session->save();

        return $token;
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
