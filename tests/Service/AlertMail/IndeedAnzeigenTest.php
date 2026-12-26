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
 * Stellen aus Indeed-Mails (Konzept § 4.3, § 4.4, #253): Der Lauf über das Alert-Postfach liest Titel, Firma, Ort,
 * Link, Ausschnitt und Gehalt jeder Stelle und legt je Stelle eine private Anzeige des Empfängers an (Quelle „indeed“,
 * externe ID `<Empfänger>:<Hash aus Firma, Titel und Ort>`). Der Link steht nur verschlüsselt in der Datenbank. Gegen
 * echte, anonymisierte Mails aus tests/Fixtures/indeed/.
 */
final class IndeedAnzeigenTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use JobsuchendeAnlegen;
    use TestzustandZuruecksetzen;

    private const string JETZT = '2026-12-25 10:30:00';
    private const array AUGSBURG = [48.3705449, 10.8979522];

    private AlertPostfachAttrappe $postfach;
    private GeocoderAttrappe $geocoder;
    private Jobsuchender $anna;

    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime(new \DateTimeImmutable(self::JETZT));
        $this->postfach = new AlertPostfachAttrappe();
        self::getContainer()->set(AlertPostfach::class, $this->postfach);
        $this->geocoder = new GeocoderAttrappe(Geocodierung::gefunden(48.137154, 11.576124));
        self::getContainer()->set(Geocoder::class, $this->geocoder);
        $this->anna = $this->jobsuchendenAnlegen('anna@example.org');
    }

    public function testStellenAusDerMailWerdenPrivateAnzeigenMitVerschluesseltemLink(): void
    {
        $uid = $this->einliefern($this->anna, 'alert');

        $lauf = $this->lesen();

        self::assertSame([$uid], $this->postfach->geloescht);
        self::assertSame(2, $lauf->getNeu());
        $anzeigen = $this->anzeigen();
        self::assertCount(2, $anzeigen);
        $java = $anzeigen[1];
        self::assertSame(Anzeige::QUELLE_INDEED, $java->getQuelle());
        self::assertTrue($java->istPrivat());
        self::assertSame($this->anna->getId(), $java->getHinzugefuegtVon()?->getId());
        self::assertMatchesRegularExpression('/^'.$this->anna->getId().':[0-9a-f]{64}$/', $java->getExterneId());
        self::assertSame('Java Entwickler (w/m/d)', $java->getTitel());
        self::assertSame('Landesamt für Digitalisierung, Breitband und Vermessung', $java->getFirma());
        self::assertNull($java->getUrl(), 'Kein Link im Klartext');
        self::assertSame('https://de.indeed.com/pagead/clk/dl?mo=r&ad=anonym-alert-003&rm=anonym&xkcb=anonym&jsa=anonym&camk=anonym&tmtk=anonym&gdfvj=anonym&plid=anonym&alid=anonym&fvj=anonym&g1tAS=anonym', $this->entschluesseln($java));
        self::assertSame("- Weiterentwicklung verteilter Java-Anwendungen für den Schulbereich. Erweiterung und Pflege von Datenbankzugriffen sowie APIs für auf Angular basierende…\n- 60.000 € – 75.000 € pro Jahr", $java->getBeschreibung());
        self::assertSame([
            'titel' => 'Java Entwickler (w/m/d)',
            'firma' => 'Landesamt für Digitalisierung, Breitband und Vermessung',
            'ort' => 'München',
            'ausschnitt' => ['Weiterentwicklung verteilter Java-Anwendungen für den Schulbereich. Erweiterung und Pflege von Datenbankzugriffen sowie APIs für auf Angular basierende…'],
            'gehalt' => '60.000 € – 75.000 € pro Jahr',
        ], $java->getRohdaten());

        $ansicht = $java->getStelle()->fuer($this->frisch($this->anna));
        self::assertTrue($ansicht->istBeschreibungAusMail());
        self::assertTrue($ansicht->hatNurAngabenAusMails(), 'Mit nur einem Ausschnitt ist die Datengrundlage dünn.');
        self::assertSame(['München'], array_map(static fn ($ort): string => $ort->getLabel(), $ansicht->getOrte()));
    }

    public function testVorschlagMitPlzUndGehalt(): void
    {
        $this->einliefern($this->anna, 'vorschlag-plz');
        $this->einliefern($this->anna, 'vorschlag-mit-gehalt');

        $lauf = $this->lesen();

        self::assertSame(2, $lauf->getNeu());
        $cipsoft = $this->anzeigeMitFirma('CipSoft GmbH');
        self::assertSame('https://cts.indeed.com/v3/anonym-vorschlag-plz-001/anonym', $this->entschluesseln($cipsoft));
        self::assertSame([['Regensburg', '93049']], array_map(
            static fn ($ort): array => [$ort->getLabel(), $ort->getPlz()],
            $cipsoft->getStelle()->fuer($this->frisch($this->anna))->getOrte(),
        ));
        self::assertSame(
            "- Anstellungsart: Vollzeit\n- Leistungen: Flexible Arbeitszeiten, Betriebliche Altersvorsorge, Firmenevents, Firmenfahrrad-Leasing\n- 70.000 € – 80.000 € pro Jahr",
            $this->anzeigeMitFirma('Ortivity GmbH')->getBeschreibung(),
        );
    }

    /**
     * „Home Office“ wird wie jeder Ort aus einer Mail geocodiert (Konzept § 4.3; als Ausnahme hat der PO nur
     * „Deutschland“ entschieden, die Frage zu „Home Office“ ist offen, § 8). Findet die Suche nichts, ist die Entfernung
     * unbekannt, und die Stelle gilt als im Umkreis.
     */
    public function testHomeOfficeWirdWieJederOrtGeocodiert(): void
    {
        $this->geocoder->ergebnis = Geocodierung::keinTreffer();
        $this->wohnortSetzen($this->anna, 'Augsburg', ...self::AUGSBURG);
        $this->suchprofil($this->anna, ['Python'], 30);
        $this->einliefern($this->anna, 'vorschlag-homeoffice');

        $this->lesen();

        self::assertContains('Home Office', $this->geocoder->anfragen);
        $anzeige = $this->anzeigeMitFirma('Vibe Digital GmbH');
        $orte = $anzeige->getStelle()->fuer($this->frisch($this->anna))->getOrte();
        self::assertSame([['Home Office', null, null]], array_map(static fn ($ort): array => [$ort->getLabel(), $ort->getLat(), $ort->getLon()], $orte));
        self::assertTrue($this->sichtung($this->anna, $anzeige->getStelle())?->istTreffer());
    }

    public function testDerLinkStehtNurVerschluesseltInDerDatenbankUndNichtImLog(): void
    {
        $protokoll = new TestHandler(Level::Debug);
        $logger = self::getContainer()->get('monolog.logger');
        self::assertInstanceOf(Logger::class, $logger);
        $logger->pushHandler($protokoll);
        foreach (['alert', 'alert-aktiviert', 'vorschlag-homeoffice', 'vorschlag-mit-gehalt', 'vorschlag-plz'] as $datei) {
            $this->einliefern($this->anna, $datei);
        }

        $this->lesen();

        $tabellen = (string) json_encode([
            $this->db()->fetchAllAssociative('SELECT * FROM anzeige'),
            $this->db()->fetchAllAssociative('SELECT * FROM stelle'),
            $this->db()->fetchAllAssociative('SELECT * FROM stellen_ort'),
            $this->db()->fetchAllAssociative('SELECT * FROM unverarbeitete_mail'),
        ]);
        self::assertCount(8, $this->anzeigen());
        foreach (['indeed.com', 'anonym-', 'Alex'] as $verboten) {
            self::assertStringNotContainsString($verboten, $tabellen);
        }
        self::assertNotEmpty($protokoll->getRecords());
        foreach ($protokoll->getRecords() as $eintrag) {
            $text = $eintrag->message.json_encode($eintrag->context);
            self::assertStringNotContainsString('indeed.com', $text);
            self::assertStringNotContainsString('anonym-', $text);
        }
    }

    /**
     * Die Mails nennen keine Kennung der Stelle, die von Mail zu Mail gleich bleibt; die Links wechseln. Die Stelle
     * „Java Entwickler“ steht in der Bestätigung des Alerts und im ersten Alert; erkannt wird sie an Firma, Titel und
     * Ort, die zweite Mail aktualisiert die Anzeige samt Link.
     */
    public function testEineSpaetereMailMitDerselbenStelleErzeugtKeineZweiteAnzeige(): void
    {
        $this->einliefern($this->anna, 'alert-aktiviert');
        $erster = $this->lesen();
        self::mockTime(new \DateTimeImmutable('2026-12-26 08:00:00'));
        $this->einliefern($this->anna, 'alert');

        $zweiter = $this->lesen();

        self::assertSame(4, $erster->getNeu());
        self::assertSame(1, $zweiter->getNeu());
        self::assertSame(1, $zweiter->getAktualisiert());
        self::assertCount(5, $this->anzeigen());
        $java = $this->anzeigeMitFirma('Landesamt für Digitalisierung, Breitband und Vermessung');
        self::assertEquals(new \DateTimeImmutable('2026-12-26 08:00:00'), $java->getZuletztGesehen());
        self::assertStringContainsString('ad=anonym-alert-003', $this->entschluesseln($java));
    }

    public function testZweiJobsuchendeMitDerselbenStelleHabenJeEineEigeneAnzeige(): void
    {
        $ben = $this->jobsuchendenAnlegen('ben@example.org');
        $this->einliefern($this->anna, 'alert');
        $this->einliefern($ben, 'alert');

        $this->lesen();

        $anzeigen = $this->anzeigen();
        self::assertCount(4, $anzeigen);
        self::assertCount(2, array_unique(array_map(static fn (Anzeige $a): int => (int) $a->getStelle()->getId(), $anzeigen)));
    }

    /**
     * Wie bei LinkedIn (#251): Der Empfänger sichtet die Stellen ohne Keyword-Treffer, andere bekommen keine Sichtung.
     */
    public function testDerEmpfaengerSichtetOhneKeywordAndereGarNicht(): void
    {
        $this->suchprofil($this->anna, ['Python'], null);
        $ben = $this->jobsuchendenAnlegen('ben@example.org');
        $this->suchprofil($ben, ['Entwickler'], null);
        $this->einliefern($this->anna, 'vorschlag-mit-gehalt');

        $this->lesen();

        $stelle = $this->anzeigeMitFirma('Ortivity GmbH')->getStelle();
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
        $roh = AlertMailFixturesTest::mitGeaendertemText('indeed', 'alert', "ITQ GmbH - Garching bei München\n", '');
        $adresse = self::getContainer()->get(AlertAdressen::class)->adresseVon($this->anna);
        $uid = $this->postfach->einliefern(str_replace(AlertMailFixturesTest::ALERT_ADRESSE, $adresse, $roh));

        $lauf = $this->lesen();

        self::assertSame([$uid], $this->postfach->geloescht);
        self::assertSame(1, $lauf->getNeu());
        self::assertSame(['Java Entwickler (w/m/d)'], array_map(static fn (Anzeige $a): ?string => $a->getTitel(), $this->anzeigen()));
        $mails = self::getContainer()->get(NichtErkannteMails::class)->von($this->frisch($this->anna));
        self::assertCount(1, $mails);
        self::assertSame('1 von 2 Stellen nicht gelesen, die übrige ist übernommen.', $mails[0]->fehler);
        self::assertTrue($mails[0]->teilweiseGelesen);
    }

    public function testVollstaendigGeleseneMailsLandenNichtUnterNichtErkannt(): void
    {
        foreach (['alert', 'alert-aktiviert', 'vorschlag-homeoffice', 'vorschlag-mit-gehalt', 'vorschlag-plz'] as $datei) {
            $this->einliefern($this->anna, $datei);
        }

        $this->lesen();

        self::assertSame([], self::getContainer()->get(NichtErkannteMails::class)->von($this->frisch($this->anna)));
    }

    private function einliefern(Jobsuchender $empfaenger, string $datei): int
    {
        $adresse = self::getContainer()->get(AlertAdressen::class)->adresseVon($empfaenger);

        return $this->postfach->einliefern(str_replace(AlertMailFixturesTest::ALERT_ADRESSE, $adresse, AlertMailFixturesTest::roh('indeed', $datei)));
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
    private function suchprofil(Jobsuchender $jobsuchender, array $keywords, ?int $umkreisKm): void
    {
        $suchprofil = $this->suchprofilDirektAnlegen($jobsuchender);
        $angaben = SuchprofilAngaben::aus($suchprofil);
        $angaben->keywords = $keywords;
        $angaben->umkreisKm = $umkreisKm;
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

        return self::getContainer()->get(AnzeigeRepository::class)->findBy(['quelle' => Anzeige::QUELLE_INDEED], ['id' => 'ASC']);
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
