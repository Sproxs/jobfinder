<?php

declare(strict_types=1);

namespace App\Tests\Service\AlertMail;

use App\Entity\Anzeige;
use App\Entity\Arbeitsmodell;
use App\Entity\Jobsuchender;
use App\Entity\Kandidatenprofil;
use App\Entity\QuellenLauf;
use App\Entity\RemoteModus;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Repository\AnzeigeRepository;
use App\Repository\SichtungRepository;
use App\Service\AlertMail\AlertAdressen;
use App\Service\AlertMail\AlertPostfach;
use App\Service\AlertMail\AlertPostfachLauf;
use App\Service\AlertMail\Mailinhalt;
use App\Service\Bewertung\Bewertungseingabe;
use App\Service\Geocoding\Geocoder;
use App\Service\Geocoding\Geocodierung;
use App\Service\Sichtung\Sichten;
use App\Service\Suchprofil\SuchprofilAngaben;
use App\Service\Trefferliste\Trefferfilter;
use App\Service\Zuordnung\NormalisierteAnzeige;
use App\Service\Zuordnung\NormalisierterOrt;
use App\Service\Zuordnung\Zuordnung;
use App\Tests\AlertPostfachAttrappe;
use App\Tests\Fixtures\AlertMailFixturesTest;
use App\Tests\GeocoderAttrappe;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Arbeitsmodell aus Job-Alert-Mails (Konzept § 4.3, § 4.4, § 4.5, #293): LinkedIn nennt es im HTML-Teil („(Remote)“,
 * „(Hybrid)“, „(Vor Ort)“), StepStone als „Homeoffice möglich“, Indeed mit dem Ort „Home Office“. Es steht an der
 * privaten Anzeige des Empfängers (`anzeige.arbeitsmodell`) und gilt nur für ihn; die genauere Angabe aus der Mail
 * ersetzt für ihn „unbekannt“ und „Homeoffice möglich“ einer anderen Quelle (Entscheidungen des PO vom 26.12.2026).
 */
final class ArbeitsmodellAusMailsTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use JobsuchendeAnlegen;
    use TestzustandZuruecksetzen;

    private const string JETZT = '2026-12-26 10:30:00';

    /** Wohnort Augsburg; München liegt 59 km entfernt, Münster rund 500 km */
    private const array AUGSBURG = [48.3705449, 10.8979522];

    private AlertPostfachAttrappe $postfach;
    private GeocoderAttrappe $geocoder;
    private Jobsuchender $anna;

    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime(new \DateTimeImmutable(self::JETZT));
        $this->postfach = new AlertPostfachAttrappe();
        $this->geocoder = new GeocoderAttrappe(Geocodierung::keinTreffer(), [
            'Münster' => Geocodierung::gefunden(51.9625101, 7.6251879),
            'München' => Geocodierung::gefunden(48.137154, 11.576124),
            'Bremen' => Geocodierung::gefunden(53.0758196, 8.8071646),
            'Straubing' => Geocodierung::gefunden(48.8819801, 12.569716),
            'Berlin' => Geocodierung::gefunden(52.5170365, 13.3888599),
        ]);
        self::getContainer()->set(AlertPostfach::class, $this->postfach);
        self::getContainer()->set(Geocoder::class, $this->geocoder);
        $this->anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->wohnortSetzen($this->anna, 'Augsburg', ...self::AUGSBURG);
    }

    /**
     * @return iterable<string, array{RemoteModus}>
     */
    public static function remoteModi(): iterable
    {
        foreach (RemoteModus::cases() as $modus) {
            yield $modus->value => [$modus];
        }
    }

    /**
     * „Münster (Remote)“ kommt bei jedem Remote-Modus durch das Ortskriterium, „Straubing (Hybrid)“ und
     * „München (Hybrid)“ außerhalb des Umkreises nicht, „Bremen“ ohne Angabe auch nicht.
     */
    #[DataProvider('remoteModi')]
    public function testEineRemoteStelleAusEinerLinkedinMailWirdBeiJedemRemoteModusZumTreffer(RemoteModus $modus): void
    {
        $this->suchprofil($this->anna, $modus);
        $this->einliefern($this->anna, 'linkedin', 'alert');

        $this->lesen();

        $treffer = [];
        foreach ($this->anzeigen(Anzeige::QUELLE_LINKEDIN) as $anzeige) {
            $treffer[$anzeige->getTitel().' · '.$anzeige->getArbeitsmodell()?->value] = $this->sichtung($this->anna, $anzeige->getStelle())->istTreffer();
        }
        self::assertSame([
            'Frontend Developer · remote' => true,
            'Webentwickler (m/w/d) · ' => false,
            'Junior Web Developer · remote' => true,
            'Full-Stack-Entwickler (m/w/d) · hybrid' => false,
            'Webentwickler - Blazor (m/w/d) · hybrid' => false,
            'Junior Full-stack Developer · remote' => true,
        ], $treffer);
    }

    /**
     * Das Arbeitsmodell steht an der Anzeige des Empfängers. Ben hat dieselbe Stelle aus einer öffentlichen Anzeige; für
     * ihn bleibt es unbekannt, und auch an der Stelle ändert sich nichts.
     */
    public function testDasArbeitsmodellAusDerMailGiltNurFuerDenEmpfaenger(): void
    {
        $ben = $this->jobsuchendenAnlegen('ben@example.org');
        $stelle = $this->oeffentlicheAnzeige('Good in Cart', 'Junior Web Developer', 'Münster', Arbeitsmodell::Unbekannt);
        $this->einliefern($this->anna, 'linkedin', 'alert');

        $this->lesen();

        $this->em()->clear();
        $stelle = $this->em()->find(Stelle::class, $stelle->getId()) ?? self::fail();
        self::assertCount(1, $this->eigeneAnzeigen($stelle, $this->anna), 'die Anzeige aus der Mail hängt an derselben Stelle');
        self::assertSame(Arbeitsmodell::Remote, $stelle->fuer($this->frisch($this->anna))->getArbeitsmodell());
        self::assertSame(Arbeitsmodell::Unbekannt, $stelle->fuer($this->frisch($ben))->getArbeitsmodell());
        self::assertSame(Arbeitsmodell::Unbekannt, $stelle->getArbeitsmodell());
    }

    /**
     * Vorrang (Entscheidung des PO vom 26.12.2026): „Homeoffice möglich“ aus einer öffentlichen Anzeige ersetzt die Mail
     * für den Empfänger, „hybrid“ bleibt.
     */
    public function testDieMailErsetztHomeofficeMoeglichAberNichtHybridEinerOeffentlichenAnzeige(): void
    {
        $homeoffice = $this->oeffentlicheAnzeige('Good in Cart', 'Junior Web Developer', 'Münster', Arbeitsmodell::HomeofficeMoeglich);
        $hybrid = $this->oeffentlicheAnzeige('Good in Cart', 'Junior Full-stack Developer', 'Münster', Arbeitsmodell::Hybrid);
        $this->suchprofil($this->anna, RemoteModus::Egal);
        $this->einliefern($this->anna, 'linkedin', 'alert');

        $this->lesen();

        $this->em()->clear();
        $homeoffice = $this->em()->find(Stelle::class, $homeoffice->getId()) ?? self::fail();
        $hybrid = $this->em()->find(Stelle::class, $hybrid->getId()) ?? self::fail();
        self::assertSame(Arbeitsmodell::Remote, $homeoffice->fuer($this->frisch($this->anna))->getArbeitsmodell());
        self::assertTrue($this->sichtung($this->anna, $homeoffice)->istTreffer(), 'remote außerhalb des Umkreises');
        self::assertSame(Arbeitsmodell::Hybrid, $hybrid->fuer($this->frisch($this->anna))->getArbeitsmodell());
        self::assertFalse($this->sichtung($this->anna, $hybrid)->istTreffer(), 'hybrid außerhalb des Umkreises');
        self::assertSame(Arbeitsmodell::HomeofficeMoeglich, $homeoffice->fuerAlle()->getArbeitsmodell());
    }

    /**
     * Eine spätere Mail ohne Angabe (LinkedIn nennt das Arbeitsmodell nicht in jeder Mail) lässt das bekannte stehen;
     * eine mit anderer Angabe ersetzt es.
     */
    public function testEineSpaetereMailOhneAngabeLaesstDasArbeitsmodellStehen(): void
    {
        $this->einliefern($this->anna, 'linkedin', 'alert');
        $this->lesen();
        // Dieselbe Mail ohne HTML-Teil
        $inhalt = Mailinhalt::ausRoh(AlertMailFixturesTest::roh('linkedin', 'alert'));
        $this->postfach->einliefern($this->linkedinMail($this->anna, (string) $inhalt->text, null));
        $this->lesen();

        self::assertSame(Arbeitsmodell::Remote, $this->anzeigeMitTitel(Anzeige::QUELLE_LINKEDIN, 'Junior Web Developer')->getArbeitsmodell());

        $html = str_replace('Good in Cart · Münster (Remote)', 'Good in Cart · Münster (Hybrid)', (string) $inhalt->html, $ersetzt);
        self::assertSame(2, $ersetzt);
        $this->postfach->einliefern($this->linkedinMail($this->anna, (string) $inhalt->text, $html));
        $this->lesen();

        self::assertSame(Arbeitsmodell::Hybrid, $this->anzeigeMitTitel(Anzeige::QUELLE_LINKEDIN, 'Junior Web Developer')->getArbeitsmodell());
    }

    public function testStepstoneHomeofficeMoeglich(): void
    {
        $this->einliefern($this->anna, 'stepstone', 'alert');

        $this->lesen();

        $anzeige = $this->anzeigeMitTitel(Anzeige::QUELLE_STEPSTONE, 'IT Spezialist Softwareentwicklung (m/w/d)');
        self::assertSame(Arbeitsmodell::HomeofficeMoeglich, $anzeige->getArbeitsmodell());
        self::assertSame(Arbeitsmodell::HomeofficeMoeglich, $anzeige->getStelle()->fuer($this->frisch($this->anna))->getArbeitsmodell());
        self::assertNull($this->anzeigeMitTitel(Anzeige::QUELLE_STEPSTONE, 'Bauleiter Elektrotechnik m/w/d')->getArbeitsmodell());
    }

    /**
     * Indeed, Ort „Home Office“: unbekannt wie „Deutschland“, nie geocodiert, Arbeitsmodell „Homeoffice möglich“; die
     * Stelle kommt bei jedem Remote-Modus durch das Ortskriterium.
     */
    #[DataProvider('remoteModi')]
    public function testIndeedImHomeofficeKommtBeiJedemRemoteModusDurch(RemoteModus $modus): void
    {
        $this->suchprofil($this->anna, $modus);
        $this->einliefern($this->anna, 'indeed', 'vorschlag-homeoffice');

        $this->lesen();

        self::assertNotContains('Home Office', $this->geocoder->anfragen);
        $anzeige = $this->anzeigeMitTitel(Anzeige::QUELLE_INDEED, 'TYPO3-Entwickler (m/w/d)');
        self::assertSame(Arbeitsmodell::HomeofficeMoeglich, $anzeige->getArbeitsmodell());
        $ansicht = $anzeige->getStelle()->fuer($this->frisch($this->anna));
        self::assertSame([['Home Office', null, null]], array_map(static fn ($ort): array => [$ort->getLabel(), $ort->getLat(), $ort->getLon()], $ansicht->getOrte()));
        $sichtung = $this->sichtung($this->anna, $anzeige->getStelle());
        self::assertTrue($sichtung->istTreffer(), $modus->value);
    }

    public function testDieTrefferlisteFiltertNachDemArbeitsmodellDesEmpfaengers(): void
    {
        $ben = $this->jobsuchendenAnlegen('ben@example.org');
        $this->wohnortSetzen($ben, 'Augsburg', ...self::AUGSBURG);
        $this->suchprofil($ben, RemoteModus::Egal, 600, ['Developer']);
        $homeoffice = $this->oeffentlicheAnzeige('Good in Cart', 'Junior Web Developer', 'Münster', Arbeitsmodell::HomeofficeMoeglich);
        self::assertTrue(self::getContainer()->get(Sichten::class)->stelleSichtenFuer($this->frisch($ben), $homeoffice)->istTreffer());
        $this->em()->flush();
        $this->suchprofil($this->anna, RemoteModus::Egal);
        $this->einliefern($this->anna, 'linkedin', 'alert');
        $this->lesen();
        $this->em()->clear();

        $titel = function (Jobsuchender $jobsuchender, Arbeitsmodell $arbeitsmodell): array {
            [$treffer] = self::getContainer()->get(SichtungRepository::class)->trefferliste($this->frisch($jobsuchender), new Trefferfilter(arbeitsmodell: $arbeitsmodell), 50, 0);

            return array_map(static fn (Sichtung $s): string => $s->getStellenansicht()->getTitel(), $treffer);
        };

        $remote = $titel($this->anna, Arbeitsmodell::Remote);
        sort($remote);
        self::assertSame(['Frontend Developer', 'Junior Full-stack Developer', 'Junior Web Developer'], $remote);
        self::assertSame([], $titel($this->anna, Arbeitsmodell::HomeofficeMoeglich));
        self::assertSame(['Junior Web Developer'], $titel($ben, Arbeitsmodell::HomeofficeMoeglich), 'für andere bleibt es „Homeoffice möglich“');
        self::assertSame([], $titel($ben, Arbeitsmodell::Remote));
        self::assertNotNull($homeoffice->getId());
    }

    public function testDieEingabeDerBewertungNenntDasArbeitsmodellAusDerMail(): void
    {
        $ben = $this->jobsuchendenAnlegen('ben@example.org');
        $stelle = $this->oeffentlicheAnzeige('Good in Cart', 'Junior Web Developer', 'Münster', Arbeitsmodell::Unbekannt);
        $this->einliefern($this->anna, 'linkedin', 'alert');
        $this->lesen();
        $this->em()->clear();
        $stelle = $this->em()->find(Stelle::class, $stelle->getId()) ?? self::fail();
        $eingabe = self::getContainer()->get(Bewertungseingabe::class);

        self::assertStringContainsString('<arbeitsmodell>remote</arbeitsmodell>', $eingabe->fuer(new Kandidatenprofil($this->frisch($this->anna), 'PHP', '', new \DateTimeImmutable(self::JETZT)), $stelle));
        self::assertStringContainsString('<arbeitsmodell>unbekannt</arbeitsmodell>', $eingabe->fuer(new Kandidatenprofil($this->frisch($ben), 'PHP', '', new \DateTimeImmutable(self::JETZT)), $stelle));
    }

    /**
     * Vom HTML-Teil bleibt nichts gespeichert: weder in den Rohdaten noch in der Beschreibung der Anzeige.
     */
    public function testVomHtmlTeilWirdNichtsGespeichert(): void
    {
        $this->einliefern($this->anna, 'linkedin', 'alert');

        $this->lesen();

        $anzeige = $this->anzeigeMitTitel(Anzeige::QUELLE_LINKEDIN, 'Junior Web Developer');
        self::assertSame(['titel', 'firma', 'ort', 'link'], array_keys($anzeige->getRohdaten()));
        self::assertNull($anzeige->getBeschreibung());
        $gespeichert = json_encode($this->em()->getConnection()->fetchAllAssociative('SELECT * FROM anzeige'), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE);
        self::assertStringNotContainsString('(Remote)', $gespeichert);
        self::assertStringNotContainsString('<html', $gespeichert);
        self::assertSame(0, $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM unverarbeitete_mail'));
    }

    private function oeffentlicheAnzeige(string $firma, string $titel, string $ort, Arbeitsmodell $arbeitsmodell): Stelle
    {
        $geocodierung = $this->geocoder->nachOrt[$ort] ?? self::fail();

        return self::getContainer()->get(Zuordnung::class)->zuordnen(new NormalisierteAnzeige(
            quelle: 'ba',
            externeId: 'ba-'.bin2hex(random_bytes(4)),
            firma: $firma,
            titel: $titel,
            orte: [new NormalisierterOrt($ort, null, $geocodierung->lat, $geocodierung->lon)],
            arbeitsmodell: $arbeitsmodell,
        ))->stelle();
    }

    /**
     * @return list<Anzeige>
     */
    private function eigeneAnzeigen(Stelle $stelle, Jobsuchender $jobsuchender): array
    {
        return array_values(array_filter(
            $this->anzeigen(Anzeige::QUELLE_LINKEDIN),
            static fn (Anzeige $a): bool => $a->getStelle()->getId() === $stelle->getId() && $a->getHinzugefuegtVon()?->getId() === $jobsuchender->getId(),
        ));
    }

    /**
     * @param list<string> $keywords
     */
    private function suchprofil(Jobsuchender $jobsuchender, RemoteModus $modus, int $umkreisKm = 30, array $keywords = ['Python']): void
    {
        $suchprofil = $this->suchprofilDirektAnlegen($jobsuchender);
        $angaben = SuchprofilAngaben::aus($suchprofil);
        $angaben->keywords = $keywords;
        $angaben->remoteModus = $modus;
        $angaben->umkreisKm = $modus->hatUmkreis() ? $umkreisKm : null;
        $suchprofil->aendern($angaben, new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();
    }

    private function roh(Jobsuchender $empfaenger, string $portal, string $datei): string
    {
        return str_replace(AlertMailFixturesTest::ALERT_ADRESSE, self::getContainer()->get(AlertAdressen::class)->adresseVon($empfaenger), AlertMailFixturesTest::roh($portal, $datei));
    }

    private function einliefern(Jobsuchender $empfaenger, string $portal, string $datei): void
    {
        $this->postfach->einliefern($this->roh($empfaenger, $portal, $datei));
    }

    /**
     * Eine LinkedIn-Mail an $empfaenger aus Textteil und, wenn angegeben, HTML-Teil (beide base64).
     */
    private function linkedinMail(Jobsuchender $empfaenger, string $text, ?string $html): string
    {
        $kopf = 'X-Original-To: '.self::getContainer()->get(AlertAdressen::class)->adresseVon($empfaenger)."\r\nFrom: LinkedIn <jobalerts-noreply@linkedin.com>\r\nSubject: Neue Jobs\r\nMIME-Version: 1.0\r\n";
        $teil = static fn (string $typ, string $inhalt): string => "Content-Type: {$typ}; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n".chunk_split(base64_encode($inhalt));
        if (null === $html) {
            return $kopf.$teil('text/plain', $text);
        }

        return $kopf."Content-Type: multipart/alternative; boundary=\"grenze\"\r\n\r\n--grenze\r\n".$teil('text/plain', $text)."--grenze\r\n".$teil('text/html', $html)."--grenze--\r\n";
    }

    private function lesen(): QuellenLauf
    {
        $lauf = self::getContainer()->get(AlertPostfachLauf::class)->lesen();
        self::assertInstanceOf(QuellenLauf::class, $lauf);
        self::assertNull($lauf->getFehler());

        return $lauf;
    }

    /**
     * @return list<Anzeige>
     */
    private function anzeigen(string $quelle): array
    {
        $this->em()->clear();

        return self::getContainer()->get(AnzeigeRepository::class)->findBy(['quelle' => $quelle], ['id' => 'ASC']);
    }

    private function anzeigeMitTitel(string $quelle, string $titel): Anzeige
    {
        foreach ($this->anzeigen($quelle) as $anzeige) {
            if ($titel === $anzeige->getTitel()) {
                return $anzeige;
            }
        }
        self::fail('Keine Anzeige mit Titel '.$titel);
    }

    private function sichtung(Jobsuchender $jobsuchender, Stelle $stelle): Sichtung
    {
        $id = (int) $stelle->getId();

        return self::getContainer()->get(SichtungRepository::class)->vonJobsuchendemZuStellen($this->frisch($jobsuchender), [$id])[$id] ?? self::fail('Keine Sichtung');
    }

    private function frisch(Jobsuchender $jobsuchender): Jobsuchender
    {
        return $this->em()->find(Jobsuchender::class, $jobsuchender->getId()) ?? self::fail();
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
