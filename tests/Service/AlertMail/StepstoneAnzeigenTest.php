<?php

declare(strict_types=1);

namespace App\Tests\Service\AlertMail;

use App\Entity\Anzeige;
use App\Entity\Jobsuchender;
use App\Entity\QuellenLauf;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Repository\AnzeigeRepository;
use App\Repository\SichtungRepository;
use App\Service\AlertMail\AlertAdressen;
use App\Service\AlertMail\AlertPostfach;
use App\Service\AlertMail\AlertPostfachLauf;
use App\Service\AlertMail\NichtErkannteMails;
use App\Service\Geocoding\Geocoder;
use App\Service\Geocoding\Geocodierung;
use App\Service\Llm\ApiKeyVerschluesselung;
use App\Service\Suchprofil\SuchprofilAngaben;
use App\Service\Zuordnung\NormalisierteAnzeige;
use App\Service\Zuordnung\Zuordnung;
use App\Tests\AlertPostfachAttrappe;
use App\Tests\Fixtures\AlertMailFixturesTest;
use App\Tests\GeocoderAttrappe;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Stellen aus StepStone-Mails (Konzept § 4.3, § 4.4, #252): Der Lauf über das Alert-Postfach liest Titel, Firma, Orte,
 * Link, Ausschnitt und Gehalt jeder Stelle und legt je Stelle eine private Anzeige des Empfängers an (Quelle
 * „stepstone“, externe ID `<Empfänger>:<Hash aus Firma, Titel und Ort>`). Der Link steht nur verschlüsselt in der
 * Datenbank. Gegen echte, anonymisierte Mails aus tests/Fixtures/stepstone/.
 */
final class StepstoneAnzeigenTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use JobsuchendeAnlegen;
    use TestzustandZuruecksetzen;

    private const string JETZT = '2026-12-25 10:30:00';

    private AlertPostfachAttrappe $postfach;
    private Jobsuchender $anna;

    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime(new \DateTimeImmutable(self::JETZT));
        $this->postfach = new AlertPostfachAttrappe();
        self::getContainer()->set(AlertPostfach::class, $this->postfach);
        self::getContainer()->set(Geocoder::class, new GeocoderAttrappe(Geocodierung::gefunden(48.137154, 11.576124)));
        $this->anna = $this->jobsuchendenAnlegen('anna@example.org');
    }

    public function testStellenAusDerMailWerdenPrivateAnzeigenMitVerschluesseltemLink(): void
    {
        $uid = $this->einliefern($this->anna, 'alert');

        $lauf = $this->lesen();

        self::assertSame([$uid], $this->postfach->geloescht);
        self::assertSame(9, $lauf->getNeu());
        $anzeigen = $this->anzeigen();
        self::assertCount(9, $anzeigen);
        $erste = $anzeigen[0];
        self::assertSame(Anzeige::QUELLE_STEPSTONE, $erste->getQuelle());
        self::assertTrue($erste->istPrivat());
        self::assertSame($this->anna->getId(), $erste->getHinzugefuegtVon()?->getId());
        self::assertMatchesRegularExpression('/^'.$this->anna->getId().':[0-9a-f]{64}$/', $erste->getExterneId());
        self::assertSame('IT Spezialist Softwareentwicklung (m/w/d)', $erste->getTitel());
        self::assertSame('Verlagsgruppe Muster Beispiel GmbH', $erste->getFirma());
        self::assertNull($erste->getUrl(), 'Kein Link im Klartext');
        self::assertSame('https://click.stepstone.de/f/a/anonym-alert-001~~/AAAmIhA~/anonym~~', $this->entschluesseln($erste));
        self::assertSame("- Feste Anstellung\n- Homeoffice möglich, Vollzeit\n- 61.000 - 80.000 €/Jahr (geschätzt für Vollzeit)", $erste->getBeschreibung());
        self::assertSame([
            'titel' => 'IT Spezialist Softwareentwicklung (m/w/d)',
            'firma' => 'Verlagsgruppe Muster Beispiel GmbH',
            'ort' => 'München',
            'ausschnitt' => ['Feste Anstellung', 'Homeoffice möglich, Vollzeit'],
            'gehalt' => '61.000 - 80.000 €/Jahr (geschätzt für Vollzeit)',
        ], $erste->getRohdaten());

        $ansicht = $erste->getStelle()->fuer($this->frisch($this->anna));
        self::assertTrue($ansicht->istBeschreibungAusMail());
        self::assertTrue($ansicht->hatNurAngabenAusMails(), 'Mit nur einem Ausschnitt ist die Datengrundlage dünn.');

        // Mehrere Orte, der abgeschnittene am Ende fällt weg
        $randstad = $this->anzeigeMitFirma('Randstad Digital Germany AG');
        self::assertSame(['Düsseldorf', 'Eschborn', 'Hamburg'], array_map(
            static fn ($ort): string => $ort->getLabel(),
            $randstad->getStelle()->fuer($this->frisch($this->anna))->getOrte(),
        ));
        self::assertNull($this->anzeigeMitFirma('SPIE SAG GmbH GB City Networks & Grids')->getBeschreibung());
    }

    public function testDerLinkStehtNurVerschluesseltInDerDatenbankUndNichtImLog(): void
    {
        $protokoll = new TestHandler(Level::Debug);
        $logger = self::getContainer()->get('monolog.logger');
        self::assertInstanceOf(Logger::class, $logger);
        $logger->pushHandler($protokoll);
        $this->einliefern($this->anna, 'alert');

        $this->lesen();

        $tabellen = (string) json_encode([
            $this->db()->fetchAllAssociative('SELECT * FROM anzeige'),
            $this->db()->fetchAllAssociative('SELECT * FROM stelle'),
            $this->db()->fetchAllAssociative('SELECT * FROM stellen_ort'),
            $this->db()->fetchAllAssociative('SELECT * FROM unverarbeitete_mail'),
        ]);
        self::assertStringNotContainsString('click.stepstone', $tabellen);
        self::assertStringNotContainsString('anonym-alert', $tabellen);
        self::assertNotEmpty($protokoll->getRecords());
        foreach ($protokoll->getRecords() as $eintrag) {
            $text = $eintrag->message.json_encode($eintrag->context);
            self::assertStringNotContainsString('click.stepstone', $text);
            self::assertStringNotContainsString('anonym-alert', $text);
        }
    }

    /**
     * Die Mails nennen keine Kennung der Stelle, die von Mail zu Mail gleich bleibt; die Links wechseln. Erkannt wird
     * dieselbe Stelle an Firma, Titel und Ort; eine zweite Mail aktualisiert die Anzeigen samt Link, und dieselbe Stelle
     * zweimal in einer Mail ergibt eine Anzeige.
     */
    public function testEineSpaetereMailMitDenselbenStellenErzeugtKeineZweiteAnzeige(): void
    {
        $this->einliefern($this->anna, 'alert-doppelt-1');
        $erster = $this->lesen();
        self::mockTime(new \DateTimeImmutable('2026-12-26 08:00:00'));
        $this->einliefern($this->anna, 'alert-doppelt-2');

        $zweiter = $this->lesen();

        self::assertSame(8, $erster->getNeu(), 'Die doppelte Stelle in der Mail zählt einmal.');
        self::assertSame(0, $zweiter->getNeu());
        self::assertSame(8, $zweiter->getAktualisiert());
        $anzeigen = $this->anzeigen();
        self::assertCount(8, $anzeigen);
        self::assertEquals(new \DateTimeImmutable('2026-12-26 08:00:00'), $anzeigen[0]->getZuletztGesehen());
        self::assertSame('https://click.stepstone.de/f/a/anonym-alert-doppelt-2-001~~/AAAmIhA~/anonym~~', $this->entschluesseln($this->anzeigeMitFirma('NEOCOSMO GmbH')));
    }

    public function testZweiJobsuchendeMitDerselbenStelleHabenJeEineEigeneAnzeige(): void
    {
        $ben = $this->jobsuchendenAnlegen('ben@example.org');
        $this->einliefern($this->anna, 'alert-doppelt-1');
        $this->einliefern($ben, 'alert-doppelt-2');

        $this->lesen();

        $anzeigen = $this->anzeigen();
        self::assertCount(16, $anzeigen);
        self::assertCount(8, array_unique(array_map(static fn (Anzeige $a): int => (int) $a->getStelle()->getId(), $anzeigen)));
    }

    /**
     * Ein abgeschnittener Titel hängt an der einzigen Stelle derselben Firma, deren Titel genauso beginnt (§ 4.4).
     */
    public function testEinAbgeschnittenerTitelHaengtAnDerBekanntenStelle(): void
    {
        $ba = self::getContainer()->get(Zuordnung::class)->zuordnen(new NormalisierteAnzeige('ba', '10001-1', 'Ingenics Digital GmbH', 'Softwareentwickler C++ (gn) mit Embedded Linux'))->stelle();
        $this->einliefern($this->anna, 'alert');

        $this->lesen();

        $anzeige = $this->anzeigeMitFirma('Ingenics Digital GmbH');
        self::assertSame('Softwareentwickler C++ (gn) mit Embedded L...', $anzeige->getTitel());
        self::assertSame($ba->getId(), $anzeige->getStelle()->getId());
    }

    /**
     * Wie bei LinkedIn (#251): Der Empfänger sichtet die Stellen ohne Keyword-Treffer, andere bekommen keine Sichtung.
     */
    public function testDerEmpfaengerSichtetOhneKeywordAndereGarNicht(): void
    {
        $this->suchprofil($this->anna, ['Python']);
        $ben = $this->jobsuchendenAnlegen('ben@example.org');
        $this->suchprofil($ben, ['Entwickler']);
        $this->einliefern($this->anna, 'alert');

        $this->lesen();

        $stelle = $this->anzeigeMitFirma('BIZ Factory GmbH')->getStelle();
        self::assertTrue($this->sichtung($this->anna, $stelle)?->istTreffer());
        self::assertNull($this->sichtung($ben, $stelle));
    }

    public function testMailOhneStelleLandetUnterNichtErkannt(): void
    {
        $uid = $this->einliefern($this->anna, 'ohne-stelle');

        $this->lesen();

        self::assertSame([$uid], $this->postfach->geloescht);
        self::assertSame([], $this->anzeigen());
        $mails = self::getContainer()->get(NichtErkannteMails::class)->von($this->frisch($this->anna));
        self::assertCount(1, $mails);
        self::assertSame(AlertPostfachLauf::HINWEIS_KEINE_STELLE, $mails[0]->fehler);
    }

    public function testEineTeilweiseGeleseneMailStehtZusaetzlichUnterNichtErkannt(): void
    {
        $roh = AlertMailFixturesTest::mitGeaendertemText('stepstone', 'alert', "Verlagsgruppe Muster Beispiel GmbH\nMünchen\n", "Verlagsgruppe Muster Beispiel GmbH\n");
        $adresse = self::getContainer()->get(AlertAdressen::class)->adresseVon($this->anna);
        $uid = $this->postfach->einliefern(str_replace(AlertMailFixturesTest::ALERT_ADRESSE, $adresse, $roh));

        $lauf = $this->lesen();

        self::assertSame([$uid], $this->postfach->geloescht);
        self::assertSame(8, $lauf->getNeu());
        $mails = self::getContainer()->get(NichtErkannteMails::class)->von($this->frisch($this->anna));
        self::assertCount(1, $mails);
        self::assertSame('1 von 9 Stellen nicht gelesen, die übrigen sind übernommen.', $mails[0]->fehler);
        self::assertTrue($mails[0]->teilweiseGelesen);
    }

    public function testVollstaendigGeleseneMailsLandenNichtUnterNichtErkannt(): void
    {
        $this->einliefern($this->anna, 'alert');
        $this->einliefern($this->anna, 'alert-doppelt-1');

        $this->lesen();

        self::assertSame([], self::getContainer()->get(NichtErkannteMails::class)->von($this->frisch($this->anna)));
    }

    private function einliefern(Jobsuchender $empfaenger, string $datei): int
    {
        $adresse = self::getContainer()->get(AlertAdressen::class)->adresseVon($empfaenger);

        return $this->postfach->einliefern(str_replace(AlertMailFixturesTest::ALERT_ADRESSE, $adresse, AlertMailFixturesTest::roh('stepstone', $datei)));
    }

    private function lesen(): QuellenLauf
    {
        $lauf = self::getContainer()->get(AlertPostfachLauf::class)->lesen();
        self::assertInstanceOf(QuellenLauf::class, $lauf);
        self::assertNull($lauf->getFehler());

        return $lauf;
    }

    /**
     * @param list<string> $keywords
     */
    private function suchprofil(Jobsuchender $jobsuchender, array $keywords): void
    {
        $suchprofil = $this->suchprofilDirektAnlegen($jobsuchender);
        $angaben = SuchprofilAngaben::aus($suchprofil);
        $angaben->keywords = $keywords;
        $angaben->umkreisKm = null;
        $suchprofil->aendern($angaben, new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();
    }

    private function entschluesseln(Anzeige $anzeige): string
    {
        return self::getContainer()->get(ApiKeyVerschluesselung::class)->entschluesseln($anzeige->getOriginalLink() ?? self::fail('Kein Originallink'));
    }

    /**
     * @return list<Anzeige>
     */
    private function anzeigen(): array
    {
        $this->em()->clear();

        return self::getContainer()->get(AnzeigeRepository::class)->findBy(['quelle' => Anzeige::QUELLE_STEPSTONE], ['id' => 'ASC']);
    }

    private function anzeigeMitFirma(string $firma): Anzeige
    {
        foreach ($this->anzeigen() as $anzeige) {
            if ($firma === $anzeige->getFirma()) {
                return $anzeige;
            }
        }
        self::fail('Keine Anzeige der Firma '.$firma);
    }

    private function sichtung(Jobsuchender $jobsuchender, Stelle $stelle): ?Sichtung
    {
        $id = (int) $stelle->getId();

        return self::getContainer()->get(SichtungRepository::class)->vonJobsuchendemZuStellen($this->frisch($jobsuchender), [$id])[$id] ?? null;
    }

    private function frisch(Jobsuchender $jobsuchender): Jobsuchender
    {
        return $this->em()->find(Jobsuchender::class, $jobsuchender->getId()) ?? self::fail();
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private function db(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
