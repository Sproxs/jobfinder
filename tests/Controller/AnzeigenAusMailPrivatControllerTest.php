<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Anzeige;
use App\Entity\Jobsuchender;
use App\Entity\RemoteModus;
use App\Entity\Sichtung;
use App\Entity\Suchprofil;
use App\Service\AlertMail\AngabenAusMail;
use App\Service\AlertMail\AnzeigenAusMail;
use App\Service\Geocoding\Geocoder;
use App\Service\Geocoding\Geocodierung;
use App\Service\Sichtung\Sichten;
use App\Service\Suchprofil\SuchprofilAngaben;
use App\Service\Zuordnung\NormalisierteAnzeige;
use App\Service\Zuordnung\NormalisierterOrt;
use App\Service\Zuordnung\Zuordnung;
use App\Tests\GeocoderAttrappe;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Anzeigen aus Mails sind privat wie manuelle Anzeigen (Konzept § 4.4 „Private Anzeigen“, #251): Der Empfänger sieht
 * seine Anzeige mit der Quelle „LinkedIn“ in Trefferliste und Detailansicht, andere sehen weder sie noch ihre Angaben.
 */
final class AnzeigenAusMailPrivatControllerTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use JobsuchendeAnlegen;
    use TestzustandZuruecksetzen;

    private const string BA_URL = 'https://www.arbeitsagentur.de/jobsuche/jobdetail/10001-1000000001-S';
    private const string LINKEDIN_URL = 'https://www.linkedin.com/jobs/view/4000000001/';
    private const string STEPSTONE_URL = 'https://click.stepstone.de/f/a/anonym-001~~/AAAmIhA~/anonym~~';
    private const string INDEED_URL = 'https://cts.indeed.com/v3/anonym-001/anonym';

    private KernelBrowser $client;
    private Jobsuchender $anna;
    private Jobsuchender $ben;
    private int $stelleId;

    /**
     * Eine BA-Stelle in Penzberg; Anna bekommt dieselbe Stelle per LinkedIn-Mail mit dem Ort München. Ben hat sie als
     * Treffer (Keyword „PHP“), Anna mit einem Suchprofil, dessen Keyword nicht trifft (Keyword-Ausnahme).
     */
    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        self::mockTime(new \DateTimeImmutable('2026-12-25 09:00:00', new \DateTimeZone('Europe/Berlin')));
        self::getContainer()->set(Geocoder::class, new GeocoderAttrappe(Geocodierung::gefunden(48.137154, 11.576124)));

        $this->anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->ben = $this->jobsuchendenAnlegen('ben@example.org');
        $this->suchprofilAnlegen($this->ben, 'PHP');
        $this->suchprofilAnlegen($this->anna, 'Python');

        $ergebnis = self::getContainer()->get(Zuordnung::class)->zuordnen(new NormalisierteAnzeige(
            quelle: 'ba',
            externeId: '10001-1000000001-S',
            firma: 'Muster GmbH',
            titel: 'PHP-Entwickler (m/w/d)',
            orte: [new NormalisierterOrt('Penzberg', '82377', 47.7529, 11.3766)],
            url: self::BA_URL,
        ));
        $this->stelleId = (int) $ergebnis->stelle()->getId();
        self::getContainer()->get(Sichten::class)->stellenSichten([$this->stelleId]);
        self::getContainer()->get(AnzeigenAusMail::class)->uebernehmen($this->jobsuchender($this->anna), Anzeige::QUELLE_LINKEDIN, [
            new AngabenAusMail('PHP-Entwickler (m/w/d)', 'Muster GmbH', 'München', self::LINKEDIN_URL, '4000000001'),
        ]);
    }

    public function testDerEmpfaengerSiehtSeineAnzeigeMitDerQuelleLinkedin(): void
    {
        $this->client->loginUser($this->jobsuchender($this->anna));
        $sichtung = $this->sichtungVon($this->anna);
        self::assertTrue($sichtung->istTreffer(), 'Treffer ohne Keyword dank der Anzeige aus der Mail');

        $treffer = $this->client->request('GET', '/')->filter('#treffer-'.$sichtung->getId());
        self::assertSame([['BA', self::BA_URL], ['LinkedIn', self::LINKEDIN_URL]], self::links($treffer->filter('.treffer-quellen a')));

        $crawler = $this->client->request('GET', '/treffer/'.$sichtung->getId());
        self::assertResponseIsSuccessful();
        self::assertSame([['BA', self::BA_URL], ['LinkedIn', self::LINKEDIN_URL]], self::links($crawler->filter('.detail-anzeigen a')));
        self::assertStringContainsString('München', $crawler->filter('.detail-orte')->text());
    }

    public function testAndereSehenDieAnzeigeAusDerMailNicht(): void
    {
        $this->client->loginUser($this->jobsuchender($this->ben));
        $sichtung = $this->sichtungVon($this->ben);

        $treffer = $this->client->request('GET', '/')->filter('#treffer-'.$sichtung->getId());
        self::assertSame([['BA', self::BA_URL]], self::links($treffer->filter('.treffer-quellen a')));

        $crawler = $this->client->request('GET', '/treffer/'.$sichtung->getId());
        self::assertResponseIsSuccessful();
        self::assertSame([['BA', self::BA_URL]], self::links($crawler->filter('.detail-anzeigen a')));
        $seite = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('LinkedIn', $seite);
        self::assertStringNotContainsString(self::LINKEDIN_URL, $seite);
        self::assertStringNotContainsString('München', $crawler->filter('.detail-orte')->text());
    }

    /**
     * StepStone (#252): Der Originallink steht nur verschlüsselt in der Datenbank; der Empfänger sieht ihn
     * entschlüsselt mit der Quelle „StepStone“, dazu den Ausschnitt aus der Mail, solange keine andere Quelle eine
     * Beschreibung hat. Andere sehen weder die Anzeige noch den Link.
     */
    public function testDerEmpfaengerSiehtDenOriginallinkVonStepstoneAndereNicht(): void
    {
        $this->stepstoneUebernehmen();
        $roh = (string) json_encode(self::getContainer()->get(\Doctrine\DBAL\Connection::class)->fetchAllAssociative('SELECT * FROM anzeige'));
        self::assertStringNotContainsString('click.stepstone.de', $roh);

        $this->client->loginUser($this->jobsuchender($this->anna));
        $sichtung = $this->sichtungVon($this->anna);
        $treffer = $this->client->request('GET', '/')->filter('#treffer-'.$sichtung->getId());
        self::assertSame([['BA', self::BA_URL], ['LinkedIn', self::LINKEDIN_URL], ['StepStone', self::STEPSTONE_URL]], self::links($treffer->filter('.treffer-quellen a')));
        $crawler = $this->client->request('GET', '/treffer/'.$sichtung->getId());
        self::assertSame([['BA', self::BA_URL], ['LinkedIn', self::LINKEDIN_URL], ['StepStone', self::STEPSTONE_URL]], self::links($crawler->filter('.detail-anzeigen a')));
        self::assertSame(['Feste Anstellung', '50.000 - 60.000 €/Jahr (geschätzt für Vollzeit)'], $crawler->filter('.detail-beschreibung li')->each(static fn (Crawler $li): string => $li->text()));

        $this->client->loginUser($this->jobsuchender($this->ben));
        $crawler = $this->client->request('GET', '/treffer/'.$this->sichtungVon($this->ben)->getId());
        self::assertSame([['BA', self::BA_URL]], self::links($crawler->filter('.detail-anzeigen a')));
        $seite = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('StepStone', $seite);
        self::assertStringNotContainsString('click.stepstone.de', $seite);
        self::assertStringNotContainsString('Feste Anstellung', $seite);
    }

    /**
     * Indeed (#253): wie StepStone. Der Empfänger sieht die Quelle „Indeed“ mit dem entschlüsselten Originallink und
     * den Ausschnitt; andere sehen weder die Anzeige noch den Link.
     */
    public function testDerEmpfaengerSiehtDenOriginallinkVonIndeedAndereNicht(): void
    {
        self::getContainer()->get(AnzeigenAusMail::class)->uebernehmen($this->jobsuchender($this->anna), Anzeige::QUELLE_INDEED, [
            new AngabenAusMail('PHP-Entwickler (m/w/d)', 'Muster GmbH', 'München', null, str_repeat('b', 64), ['München'], ['Anstellungsart: Vollzeit'], '60.000 € – 75.000 € pro Jahr', self::INDEED_URL),
        ]);
        $this->em()->clear();
        $roh = (string) json_encode(self::getContainer()->get(\Doctrine\DBAL\Connection::class)->fetchAllAssociative('SELECT * FROM anzeige'));
        self::assertStringNotContainsString('indeed.com', $roh);

        $this->client->loginUser($this->jobsuchender($this->anna));
        $sichtung = $this->sichtungVon($this->anna);
        $treffer = $this->client->request('GET', '/')->filter('#treffer-'.$sichtung->getId());
        self::assertSame([['BA', self::BA_URL], ['LinkedIn', self::LINKEDIN_URL], ['Indeed', self::INDEED_URL]], self::links($treffer->filter('.treffer-quellen a')));
        $crawler = $this->client->request('GET', '/treffer/'.$sichtung->getId());
        self::assertSame([['BA', self::BA_URL], ['LinkedIn', self::LINKEDIN_URL], ['Indeed', self::INDEED_URL]], self::links($crawler->filter('.detail-anzeigen a')));
        self::assertSame(['Anstellungsart: Vollzeit', '60.000 € – 75.000 € pro Jahr'], $crawler->filter('.detail-beschreibung li')->each(static fn (Crawler $li): string => $li->text()));

        $this->client->loginUser($this->jobsuchender($this->ben));
        $crawler = $this->client->request('GET', '/treffer/'.$this->sichtungVon($this->ben)->getId());
        self::assertSame([['BA', self::BA_URL]], self::links($crawler->filter('.detail-anzeigen a')));
        $seite = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('Indeed', $seite);
        self::assertStringNotContainsString('indeed.com', $seite);
        self::assertStringNotContainsString('Anstellungsart', $seite);
    }

    /**
     * Lässt sich der Originallink nicht entschlüsseln (etwa nach einem neuen LLM_KEY_SCHLUESSEL), steht die Quelle ohne
     * Link da, statt die Seite scheitern zu lassen.
     */
    public function testEinNichtEntschluesselbarerOriginallinkErscheintOhneLink(): void
    {
        $this->stepstoneUebernehmen();
        $this->em()->getConnection()->executeStatement("UPDATE anzeige SET original_link = 'kaputt' WHERE quelle = 'stepstone'");

        $this->client->loginUser($this->jobsuchender($this->anna));
        $crawler = $this->client->request('GET', '/treffer/'.$this->sichtungVon($this->anna)->getId());

        self::assertResponseIsSuccessful();
        self::assertSame([['BA', self::BA_URL], ['LinkedIn', self::LINKEDIN_URL]], self::links($crawler->filter('.detail-anzeigen a')));
        self::assertStringContainsString('StepStone', $crawler->filter('.detail-anzeigen')->text());
    }

    /**
     * Einzelvorschlag von StepStone (#320): Der Empfänger sieht die Beschreibung aus der Mail unter den kurzen Angaben,
     * als Text ohne Auszeichnung; andere sehen sie nicht.
     */
    public function testDerEmpfaengerSiehtDieBeschreibungAusEinemEinzelvorschlagAlsText(): void
    {
        self::getContainer()->get(AnzeigenAusMail::class)->uebernehmen($this->jobsuchender($this->anna), Anzeige::QUELLE_STEPSTONE, [
            new AngabenAusMail('PHP-Entwickler (m/w/d)', 'Muster GmbH', 'München', null, str_repeat('b', 64), ['München'], ['Feste Anstellung', 'Top-Fähigkeiten: PHP - Symfony'], '50.000 - 60.000 €/Jahr (geschätzt für Vollzeit)', self::STEPSTONE_URL, beschreibung: "Deine Aufgaben\n# Keine Überschrift\n- keine Liste\n**nicht fett** und <b>kein HTML</b>\n\nDein Profil\nErfahrung mit [Symfony](https://example.org)"),
        ]);
        $this->em()->clear();

        $this->client->loginUser($this->jobsuchender($this->anna));
        $crawler = $this->client->request('GET', '/treffer/'.$this->sichtungVon($this->anna)->getId());

        $beschreibung = $crawler->filter('.detail-beschreibung');
        self::assertSame(['Feste Anstellung', 'Top-Fähigkeiten: PHP - Symfony', '50.000 - 60.000 €/Jahr (geschätzt für Vollzeit)'], $beschreibung->filter('li')->each(static fn (Crawler $li): string => $li->text()));
        self::assertSame(
            ["Deine Aufgaben\n# Keine Überschrift\n- keine Liste\n**nicht fett** und <b>kein HTML</b>", "Dein Profil\nErfahrung mit [Symfony](https://example.org)"],
            $beschreibung->filter('p')->each(static fn (Crawler $p): string => trim($p->text(normalizeWhitespace: false))),
        );
        self::assertCount(0, $beschreibung->filter('h1, strong, b, a, ul ul'));

        $this->client->loginUser($this->jobsuchender($this->ben));
        $this->client->request('GET', '/treffer/'.$this->sichtungVon($this->ben)->getId());
        self::assertStringNotContainsString('Deine Aufgaben', (string) $this->client->getResponse()->getContent());
    }

    private function stepstoneUebernehmen(): void
    {
        self::getContainer()->get(AnzeigenAusMail::class)->uebernehmen($this->jobsuchender($this->anna), Anzeige::QUELLE_STEPSTONE, [
            new AngabenAusMail('PHP-Entwickler (m/w/d)', 'Muster GmbH', 'München', null, str_repeat('a', 64), ['München'], ['Feste Anstellung'], '50.000 - 60.000 €/Jahr (geschätzt für Vollzeit)', self::STEPSTONE_URL),
        ]);
        $this->em()->clear();
    }

    /**
     * @return list<array{string, string}>
     */
    private static function links(Crawler $links): array
    {
        /** @var list<array{string, string}> $paare */
        $paare = $links->each(static fn (Crawler $a): array => [trim($a->text()), (string) $a->attr('href')]);

        return $paare;
    }

    private function suchprofilAnlegen(Jobsuchender $jobsuchender, string $keyword): void
    {
        $angaben = new SuchprofilAngaben();
        $angaben->name = 'Nur '.$keyword;
        $angaben->keywords = [$keyword];
        $angaben->remoteModus = RemoteModus::Egal;
        $suchprofil = new Suchprofil($this->jobsuchender($jobsuchender), new \DateTimeImmutable());
        $suchprofil->aendern($angaben, new \DateTimeImmutable());
        $this->em()->persist($suchprofil);
        $this->em()->flush();
    }

    private function jobsuchender(Jobsuchender $jobsuchender): Jobsuchender
    {
        return $this->em()->find(Jobsuchender::class, $jobsuchender->getId()) ?? throw new \LogicException('Jobsuchender fehlt.');
    }

    private function sichtungVon(Jobsuchender $jobsuchender): Sichtung
    {
        return $this->em()->getRepository(Sichtung::class)->findOneBy(['jobsuchender' => $jobsuchender->getId(), 'stelle' => $this->stelleId])
            ?? throw new \LogicException('Sichtung fehlt.');
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
