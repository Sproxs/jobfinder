<?php

declare(strict_types=1);

namespace App\Tests\Service\AlertMail;

use App\Entity\Anzeige;
use App\Entity\Arbeitsmodell;
use App\Entity\Jobsuchender;
use App\Entity\Kandidatenprofil;
use App\Entity\QuellenLauf;
use App\Entity\Sichtung;
use App\Repository\AnzeigeRepository;
use App\Repository\SichtungRepository;
use App\Service\AlertMail\AlertAdressen;
use App\Service\AlertMail\AlertPostfach;
use App\Service\AlertMail\AlertPostfachLauf;
use App\Service\AlertMail\NichtErkannteMails;
use App\Service\Bewerbungsadresse\Bewerbungsadressenablage;
use App\Service\Bewertung\Bewertungseingabe;
use App\Service\Geocoding\Geocoder;
use App\Service\Geocoding\Geocodierung;
use App\Service\Llm\ApiKeyVerschluesselung;
use App\Service\Sichtung\Vermittlerregel;
use App\Service\Suchprofil\SuchprofilAngaben;
use App\Tests\AlertPostfachAttrappe;
use App\Tests\Fixtures\AlertMailFixturesTest;
use App\Tests\GeocoderAttrappe;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Einzelvorschläge von StepStone (Konzept § 4.3, § 4.6, #320): Aus jeder Mail wird genau eine private Anzeige des
 * Empfängers, mit vollem Titel und der Beschreibung aus der Mail. Die Beschreibung zählt wie eine echte, die
 * Datengrundlage ist also nicht mehr fest „dünn“. Ein späterer Job-Alert mit derselben Stelle ersetzt weder Titel noch
 * Beschreibung. Gegen echte, anonymisierte Mails aus tests/Fixtures/stepstone/.
 */
final class StepstoneEinzelvorschlagAnzeigenTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use JobsuchendeAnlegen;
    use TestzustandZuruecksetzen;

    private const string JETZT = '2026-12-30 10:30:00';

    /** Der erste Block des Job-Alerts mit der Stelle aus einzelvorschlag.eml, so abgeschnitten wie im Einzelvorschlag */
    private const string BLOCK_IM_ALERT = "(Senior) Software Engineer Frontend & Appl...\nhttps://click.stepstone.de/f/a/anonym-alert-001~~/AAAmIhA~/anonym~~\nMuster Medizintechnik\nMünchen\n";

    private const string BLOCK_ORIGINAL = "IT Spezialist Softwareentwicklung (m/w/d)\nhttps://click.stepstone.de/f/a/anonym-alert-001~~/AAAmIhA~/anonym~~\nVerlagsgruppe Muster Beispiel GmbH\nMünchen\n";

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

    /**
     * @return iterable<string, array{string, string, string, list<string>}>
     */
    public static function einzelvorschlaege(): iterable
    {
        yield 'einzelvorschlag' => ['einzelvorschlag', '(Senior) Software Engineer Frontend & Application Development (m/f/d)', 'Muster Medizintechnik', ['München']];
        yield 'ohne Firmengröße' => ['einzelvorschlag-ohne-firmengroesse', 'Senior Software Engineer (all genders)', 'Muster Bausoftware GmbH', ['München']];
        yield 'mehrere Orte' => ['einzelvorschlag-mehrere-orte', 'SAP Cloud Frontend/Fullstack Developer (m/w/d)', 'Muster Beratung', ['Berlin', 'Düsseldorf']];
        yield 'wenige Bewerber' => ['einzelvorschlag-wenige-bewerber', 'Software-Entwickler:in in C# /.NET mit DevOps...', 'Muster Leiterplatten GmbH', ['München']];
    }

    /**
     * @param list<string> $orte
     */
    #[DataProvider('einzelvorschlaege')]
    public function testJederEinzelvorschlagWirdGenauEineAnzeige(string $datei, string $titel, string $firma, array $orte): void
    {
        $uid = $this->einliefern($this->anna, $datei);

        $lauf = $this->lesen();

        self::assertSame([$uid], $this->postfach->geloescht);
        self::assertSame(1, $lauf->getNeu());
        self::assertSame([], self::getContainer()->get(NichtErkannteMails::class)->von($this->frisch($this->anna)), 'Nicht unter „nicht erkannt“');
        $anzeigen = $this->anzeigen();
        self::assertCount(1, $anzeigen);
        $anzeige = $anzeigen[0];
        self::assertTrue($anzeige->istPrivat());
        self::assertSame($titel, $anzeige->getTitel());
        self::assertSame($firma, $anzeige->getFirma());
        self::assertSame(Arbeitsmodell::HomeofficeMoeglich, $anzeige->getArbeitsmodell());
        self::assertNull($anzeige->getUrl());
        self::assertMatchesRegularExpression('#^https://click\.stepstone\.de/f/a/anonym-einzel-\d1~~/AAAmIhA~/anonym~~$#', $this->entschluesseln($anzeige));
        self::assertTrue($anzeige->hatVolleBeschreibungAusMail());

        $ansicht = $anzeige->getStelle()->fuer($this->frisch($this->anna));
        self::assertSame($titel, $ansicht->getTitel());
        self::assertSame($orte, array_map(static fn ($ort): string => $ort->getLabel(), $ansicht->getOrte()));
        self::assertFalse($ansicht->istBeschreibungAusMail());
        self::assertFalse($ansicht->hatNurAngabenAusMails(), 'Mit der Beschreibung der Stelle ist die Datengrundlage nicht fest dünn.');
    }

    public function testDieBeschreibungStehtAnDerPrivatenAnzeigeNurFuerDenEmpfaenger(): void
    {
        $ben = $this->jobsuchendenAnlegen('ben@example.org');
        $this->einliefern($this->anna, 'einzelvorschlag');

        $this->lesen();

        $anzeige = $this->anzeigen()[0];
        self::assertSame(
            "- 1000+ Mitarbeiter\n- Feste Anstellung\n- Homeoffice möglich, Vollzeit\n- Top-Fähigkeiten: SCSS - TypeScript - ReactJS - Library - Git\n- 61.000 - 86.000 €/Jahr (geschätzt für Vollzeit)\n\n"
            ."Introduction\nMuster Medizintechnik builds software for clinics. We are looking for a developer for our team in Munich.\n\n"
            ."Your tasks\nDevelop web applications with TypeScript and React\nMaintain our shared component library\nReview code and write automated tests\n\n"
            ."Your profile\nDegree in computer science or comparable experience\nSeveral years of experience with TypeScript and React\nGood command of English, German is a plus\n\n"
            ."We offer\n30 days of vacation\nFlexible working hours and hybrid work",
            $anzeige->getBeschreibung(),
        );
        $rohdaten = $anzeige->getRohdaten();
        self::assertSame('(Senior) Software Engineer Frontend & Application Development (m/f/d)', $rohdaten['titel'] ?? null);
        self::assertIsString($rohdaten['beschreibung'] ?? null);
        self::assertStringStartsWith('Introduction', $rohdaten['beschreibung']);

        $stelle = $anzeige->getStelle();
        self::assertStringStartsWith('- 1000+ Mitarbeiter', (string) $stelle->fuer($this->frisch($this->anna))->getBeschreibung());
        self::assertNull($stelle->fuer($this->frisch($ben))->getBeschreibung(), 'Andere sehen die Beschreibung nicht.');
        self::assertNull($stelle->getBeschreibung());

        // Weder die Anrede noch Links noch die Fußzeile
        $tabellen = (string) json_encode([
            $this->db()->fetchAllAssociative('SELECT * FROM anzeige'),
            $this->db()->fetchAllAssociative('SELECT * FROM stelle'),
        ]);
        foreach (['Hallo', 'click.stepstone', 'anonym-einzel', 'vor 7 Tagen', 'interessiert', 'melden', 'findest du hier'] as $text) {
            self::assertStringNotContainsString($text, $tabellen);
        }
    }

    public function testDieBewertungBekommtDieBeschreibung(): void
    {
        $this->einliefern($this->anna, 'einzelvorschlag');
        $this->lesen();
        $profil = new Kandidatenprofil($this->frisch($this->anna), 'PHP und Symfony seit 2019', 'Hybrid', new \DateTimeImmutable(self::JETZT));

        $eingabe = self::getContainer()->get(Bewertungseingabe::class)->fuer($profil, $this->anzeigen()[0]->getStelle());

        self::assertStringContainsString('<titel>(Senior) Software Engineer Frontend & Application Development (m/f/d)</titel>', $eingabe);
        self::assertStringContainsString('<quellen>StepStone (aus einer Mail, mit der Beschreibung der Stelle)</quellen>', $eingabe);
        self::assertStringContainsString("Your tasks\nDevelop web applications with TypeScript and React", $eingabe);
        self::assertStringNotContainsString('click.stepstone', $eingabe);
    }

    /**
     * Erst der Einzelvorschlag, dann ein Job-Alert mit derselben Stelle: eine Anzeige, ein Treffer, und der Alert
     * ersetzt weder den vollen Titel noch die Beschreibung.
     */
    public function testEinSpaetererJobAlertErsetztTitelUndBeschreibungNicht(): void
    {
        $this->suchprofil($this->anna, ['Python']);
        $this->einliefern($this->anna, 'einzelvorschlag');
        $this->lesen();
        $vorher = $this->anzeigeMitFirma('Muster Medizintechnik');
        $beschreibung = $vorher->getBeschreibung();
        self::mockTime(new \DateTimeImmutable('2026-12-31 08:00:00'));

        $this->alertEinliefern();
        $zweiter = $this->lesen();

        self::assertSame(8, $zweiter->getNeu());
        self::assertSame(1, $zweiter->getAktualisiert());
        $anzeige = $this->anzeigeMitFirma('Muster Medizintechnik');
        self::assertSame($vorher->getId(), $anzeige->getId());
        self::assertSame('(Senior) Software Engineer Frontend & Application Development (m/f/d)', $anzeige->getTitel());
        self::assertSame($beschreibung, $anzeige->getBeschreibung());
        self::assertTrue($anzeige->hatVolleBeschreibungAusMail());
        self::assertEquals(new \DateTimeImmutable('2026-12-31 08:00:00'), $anzeige->getZuletztGesehen());
        self::assertSame('https://click.stepstone.de/f/a/anonym-alert-001~~/AAAmIhA~/anonym~~', $this->entschluesseln($anzeige), 'Der Link der neuesten Mail');
        self::assertFalse($anzeige->getStelle()->fuer($this->frisch($this->anna))->hatNurAngabenAusMails());
        self::assertCount(1, $this->treffer($anzeige));
    }

    /**
     * Erst der Job-Alert, dann der Einzelvorschlag: Er bringt den vollen Titel und die Beschreibung an dieselbe
     * Anzeige, ein Treffer bleibt.
     */
    public function testEinSpaetererEinzelvorschlagErgaenztDieAnzeigeAusDemJobAlert(): void
    {
        $this->suchprofil($this->anna, ['Python']);
        $this->alertEinliefern();
        $this->lesen();
        $vorher = $this->anzeigeMitFirma('Muster Medizintechnik');
        self::assertSame('(Senior) Software Engineer Frontend & Appl...', $vorher->getTitel());
        self::assertTrue($vorher->getStelle()->fuer($this->frisch($this->anna))->hatNurAngabenAusMails());
        self::mockTime(new \DateTimeImmutable('2026-12-31 08:00:00'));

        $this->einliefern($this->anna, 'einzelvorschlag');
        $zweiter = $this->lesen();

        self::assertSame(0, $zweiter->getNeu());
        self::assertSame(1, $zweiter->getAktualisiert());
        $anzeige = $this->anzeigeMitFirma('Muster Medizintechnik');
        self::assertSame($vorher->getId(), $anzeige->getId());
        self::assertSame('(Senior) Software Engineer Frontend & Application Development (m/f/d)', $anzeige->getTitel());
        self::assertStringContainsString('Your tasks', (string) $anzeige->getBeschreibung());
        $ansicht = $anzeige->getStelle()->fuer($this->frisch($this->anna));
        self::assertSame('(Senior) Software Engineer Frontend & Application Development (m/f/d)', $ansicht->getTitel());
        self::assertFalse($ansicht->hatNurAngabenAusMails());
        self::assertCount(1, $this->treffer($anzeige));
    }

    /**
     * Die Beschreibung prüfen dieselben Regeln wie jeden Text einer Stelle: Suche nach der Bewerbungsadresse und
     * Vermittler-Textmuster.
     */
    public function testBewerbungsadresseUndVermittlerTextmusterInDerBeschreibung(): void
    {
        $roh = AlertMailFixturesTest::mitGeaendertemText('stepstone', 'einzelvorschlag', "We offer\n", "We offer\nIm Auftrag unseres Kunden suchen wir Verstärkung.\nBitte sende deine Bewerbung an jobs_it@example.org.\n");
        $adresse = self::getContainer()->get(AlertAdressen::class)->adresseVon($this->anna);
        $this->postfach->einliefern(str_replace(AlertMailFixturesTest::ALERT_ADRESSE, $adresse, $roh));

        $this->lesen();

        $anzeige = $this->anzeigen()[0];
        $ansicht = $anzeige->getStelle()->fuer($this->frisch($this->anna));
        $ergebnis = self::getContainer()->get(Bewerbungsadressenablage::class)->fuerAnsicht($ansicht);
        self::assertSame('jobs_it@example.org', $ergebnis->bewerbungsadresse()?->adresse);
        self::assertNotNull($anzeige->getBewerbungsadressen(), 'An der Anzeige gespeichert');
        self::assertSame('Vermittlerstelle (Textmuster „im Auftrag unseres Kunden“)', self::getContainer()->get(Vermittlerregel::class)->grund($ansicht));
    }

    public function testEinUnlesbarerEinzelvorschlagLandetUnterNichtErkannt(): void
    {
        $roh = AlertMailFixturesTest::mitGeaendertemText('stepstone', 'einzelvorschlag', "vor 7 Tagen\n", "\n");
        $adresse = self::getContainer()->get(AlertAdressen::class)->adresseVon($this->anna);
        $uid = $this->postfach->einliefern(str_replace(AlertMailFixturesTest::ALERT_ADRESSE, $adresse, $roh));

        $this->lesen();

        self::assertSame([$uid], $this->postfach->geloescht);
        self::assertSame([], $this->anzeigen());
        $mails = self::getContainer()->get(NichtErkannteMails::class)->von($this->frisch($this->anna));
        self::assertCount(1, $mails);
        self::assertSame(AlertPostfachLauf::HINWEIS_KEINE_STELLE, $mails[0]->fehler);
    }

    private function alertEinliefern(): void
    {
        $roh = AlertMailFixturesTest::mitGeaendertemText('stepstone', 'alert', self::BLOCK_ORIGINAL, self::BLOCK_IM_ALERT);
        $adresse = self::getContainer()->get(AlertAdressen::class)->adresseVon($this->anna);
        $this->postfach->einliefern(str_replace(AlertMailFixturesTest::ALERT_ADRESSE, $adresse, $roh));
    }

    /**
     * @return list<Sichtung> die Treffer des Empfängers zur Stelle der Anzeige
     */
    private function treffer(Anzeige $anzeige): array
    {
        $sichtungen = self::getContainer()->get(SichtungRepository::class)->findBy(['jobsuchender' => $this->frisch($this->anna)]);

        return array_values(array_filter(
            $sichtungen,
            static fn (Sichtung $sichtung): bool => $sichtung->istTreffer() && $sichtung->getStelle()->getId() === $anzeige->getStelle()->getId(),
        ));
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
        $gefunden = array_values(array_filter($this->anzeigen(), static fn (Anzeige $anzeige): bool => $firma === $anzeige->getFirma()));
        self::assertCount(1, $gefunden, 'Genau eine Anzeige der Firma '.$firma);

        return $gefunden[0];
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
