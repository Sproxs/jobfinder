<?php

declare(strict_types=1);

namespace App\Tests\Service\Ba;

use App\Entity\Jobsuchender;
use App\Entity\QuellenLauf;
use App\Entity\QuellenLaufArt;
use App\Entity\RemoteModus;
use App\Entity\Stelle;
use App\Entity\StellenOrt;
use App\Entity\Suchprofil;
use App\Message\BaAbfrageSuchen;
use App\Message\BaAnzeigenZuordnen;
use App\Message\StellenSichten;
use App\Repository\AnzeigeRepository;
use App\Repository\QuellenLaufRepository;
use App\Repository\StelleRepository;
use App\Service\Ba\BaAbfrage;
use App\Service\Ba\BaJobsuche;
use App\Service\Ba\BaLauf;
use App\Service\Geocoding\Geocoder;
use App\Service\Geocoding\Geocodierung;
use App\Service\Suchprofil\SuchprofilAngaben;
use App\Tests\BaFixturesAttrappe;
use App\Tests\BaJobsucheAttrappe;
use App\Tests\GeocoderAttrappe;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

final class BaLaufTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use JobsuchendeAnlegen;
    use TestzustandZuruecksetzen;

    private const string JETZT = '2026-11-25 10:00:00';

    /** Anzeige aus `suche-v6-normal.json` mit gespeicherten Details und einem Ort, hier ohne Koordinaten */
    private const string OHNE_KOORDINATEN = '19157-6sa2fhdmcq-S';

    private Jobsuchender $jobsuchender;
    private BaJobsucheAttrappe $jobsuche;
    private GeocoderAttrappe $geocoder;

    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime(new \DateTimeImmutable(self::JETZT));
        $this->jobsuche = BaFixturesAttrappe::jobsuche();
        // Die Fixtures liefern Koordinaten; angefragt wird nur, wenn ein Test sie entfernt.
        $this->geocoder = new GeocoderAttrappe(Geocodierung::fehler());
        $this->jobsuchender = $this->jobsuchendenAnlegen('anna@example.org');
    }

    public function testStartenLegtProAbfrageEinenOffenenRegulaerenQuellenLaufAn(): void
    {
        $this->suchprofilAnlegen(['PHP', 'Symfony'], 'München', 25);
        $this->suchprofilAnlegen(['Go'], null, null, RemoteModus::NurRemote);

        $auftraege = $this->baLauf()->starten();

        self::assertCount(3, $auftraege);
        self::assertEquals(new BaAbfrage('PHP', 'München', 25, false), $auftraege[0]->abfrage);
        $laeufe = $this->laeufe();
        self::assertCount(3, $laeufe);
        self::assertSame(
            ['„PHP“ in München (25 km)', '„Symfony“ in München (25 km)', '„Go“ deutschlandweit'],
            array_map(static fn (QuellenLauf $l): ?string => $l->getAbfrage(), $laeufe),
        );
        foreach ($laeufe as $i => $lauf) {
            self::assertSame('ba', $lauf->getQuelle());
            self::assertSame(QuellenLaufArt::Regulaer, $lauf->getArt());
            self::assertFalse($lauf->istBeendet());
            self::assertEquals(new \DateTimeImmutable(self::JETZT), $lauf->getGestartet());
            self::assertSame($auftraege[$i]->abfrage->schluessel(), $lauf->getAbfrageSchluessel());
            self::assertSame($lauf->getId(), $auftraege[$i]->quellenLaufId);
        }
    }

    /**
     * Jeder Lauf merkt sich, aus den Suchprofilen welcher Konten seine Abfragen stammen (#182): Danach richtet sich
     * bei der endgültigen Löschung eines Kontos, welche Suchdaten nur von ihm stammen, auch nach einer Änderung
     * seiner Suchprofile. Ein weiterer Lauf legt nichts doppelt an.
     */
    public function testStartenMerktSichDieHerkunftDerAbfragen(): void
    {
        $anna = $this->jobsuchender;
        $this->suchprofilAnlegen(['PHP', 'Symfony'], 'München', 25);
        $bert = $this->jobsuchender = $this->jobsuchendenAnlegen('bert@example.org');
        $this->suchprofilAnlegen(['php'], 'München', 25);
        $this->suchprofilAnlegen(['Rust'], 'München', 25, aktiv: false);
        // Konten in der Löschfrist fragen nicht ab und bekommen keine Herkunft.
        $carla = $this->jobsuchender = $this->jobsuchendenAnlegen('carla@example.org');
        $this->suchprofilAnlegen(['Go'], 'München', 25);
        $carla->loeschungBeantragen(new \DateTimeImmutable(self::JETZT));
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $this->baLauf()->starten();
        $this->baLauf()->starten(QuellenLaufArt::VollAbgleich);

        $php = (new BaAbfrage('PHP', 'München', 25, false))->schluessel();
        $symfony = (new BaAbfrage('Symfony', 'München', 25, false))->schluessel();
        self::assertSame([
            ['jobsuchender_id' => $anna->getId(), 'quelle' => 'ba', 'abfrage_schluessel' => $php],
            ['jobsuchender_id' => $anna->getId(), 'quelle' => 'ba', 'abfrage_schluessel' => $symfony],
            ['jobsuchender_id' => $bert->getId(), 'quelle' => 'ba', 'abfrage_schluessel' => $php],
        ], self::getContainer()->get(EntityManagerInterface::class)->getConnection()->fetchAllAssociative(
            'SELECT jobsuchender_id, quelle, abfrage_schluessel FROM abfrage_herkunft ORDER BY jobsuchender_id, abfrage_schluessel',
        ));
    }

    public function testOhneAktiveSuchprofileGibtEsKeineAuftraegeUndKeineLaeufe(): void
    {
        self::assertSame([], $this->baLauf()->starten());
        self::assertSame([], $this->laeufe());
    }

    public function testBeimAllerstenLaufGiltDerStartwert(): void
    {
        $this->suchprofilAnlegen(['PHP'], 'München', 25);

        self::assertSame(14, $this->baLauf()->starten()[0]->veroeffentlichtseit);
    }

    public function testVeroeffentlichtseitZaehltAbDemLetztenErfolgreichenRegulaerenLaufDerselbenAbfrage(): void
    {
        $this->suchprofilAnlegen(['PHP'], 'München', 25);
        $php = new BaAbfrage('PHP', 'München', 25, false);
        // Erfolgreich vor zwei Tagen: zählt
        $this->beendeterLauf($php, '2026-11-23 18:00:00');
        // Danach nur Läufe, die nicht zählen
        $this->beendeterLauf($php, '2026-11-24 10:00:00', fehler: 'Seite 1: HTTP 500');
        $this->beendeterLauf($php, '2026-11-25 06:00:00', art: QuellenLaufArt::VollAbgleich);
        $this->beendeterLauf(new BaAbfrage('PHP', 'Berlin', 25, false), '2026-11-25 06:00:00');
        $this->beendeterLauf(new BaAbfrage('PHP', 'München', 25, true), '2026-11-25 06:00:00');
        $this->offenerLauf($php, '2026-11-25 06:00:00');

        self::assertSame(3, $this->baLauf()->starten()[0]->veroeffentlichtseit);
    }

    public function testDieSchreibweiseDerAbfrageZaehltNicht(): void
    {
        $this->suchprofilAnlegen(['php'], 'MÜNCHEN', 25);
        $this->beendeterLauf(new BaAbfrage('PHP', 'München', 25, false), '2026-11-25 06:00:00');

        self::assertSame(1, $this->baLauf()->starten()[0]->veroeffentlichtseit);
    }

    /**
     * Seitenlimit oder 10.000er-Grenze sind kein Fehler: Ein größeres Zeitfenster würde daran nichts ändern.
     */
    public function testEinUnvollstaendigerLaufOhneFehlerZaehltAlsErfolgreich(): void
    {
        $this->suchprofilAnlegen(['PHP'], 'München', 25);
        $this->beendeterLauf(new BaAbfrage('PHP', 'München', 25, false), '2026-11-24 06:00:00', vollstaendig: false);

        self::assertSame(2, $this->baLauf()->starten()[0]->veroeffentlichtseit);
    }

    public function testSuchenFragtMitVeroeffentlichtseitAbUndReichtDieEintraegeWeiter(): void
    {
        $lauf = $this->offenerLauf(new BaAbfrage('PHP', 'München', 25, false), self::JETZT);

        $folge = $this->baLauf()->suchen(new BaAbfrageSuchen((int) $lauf->getId(), new BaAbfrage('PHP', 'München', 25, false), 3));

        self::assertSame(['v6/jobs?was=PHP&wo=M%C3%BCnchen&umkreis=25&angebotsart=1&veroeffentlichtseit=3&page=1&size=100'], $this->jobsuche->pfade);
        self::assertInstanceOf(BaAnzeigenZuordnen::class, $folge);
        self::assertSame($lauf->getId(), $folge->quellenLaufId);
        self::assertCount(16, $folge->eintraege);
        self::assertTrue($folge->vollstaendig);
        self::assertNull($folge->fehler);
    }

    public function testZuordnenFuelltUndBeendetDenQuellenLauf(): void
    {
        $lauf = $this->offenerLauf(new BaAbfrage('PHP', 'München', 25, false), self::JETZT);
        $baLauf = $this->baLauf();
        $folge = $baLauf->suchen(new BaAbfrageSuchen((int) $lauf->getId(), new BaAbfrage('PHP', 'München', 25, false), 14));
        self::assertNotNull($folge);
        self::mockTime(new \DateTimeImmutable('2026-11-25 10:05:00'));

        $baLauf->zuordnen($folge);

        $lauf = $this->lauf((int) $lauf->getId());
        self::assertEquals(new \DateTimeImmutable('2026-11-25 10:05:00'), $lauf->getBeendet());
        // 16 Anzeigen gefunden, 6 mit Details neu zugeordnet, 10 übersprungen (Details 404)
        self::assertSame([16, 6, 0, true, null], [$lauf->getAbgerufen(), $lauf->getNeu(), $lauf->getAktualisiert(), $lauf->istVollstaendig(), $lauf->getFehler()]);
    }

    public function testBekannteAnzeigenZaehlenAlsAktualisiert(): void
    {
        $abfrage = new BaAbfrage('PHP', 'München', 25, false);
        $baLauf = $this->baLauf();
        $erster = $this->offenerLauf($abfrage, self::JETZT);
        $baLauf->zuordnen($baLauf->suchen(new BaAbfrageSuchen((int) $erster->getId(), $abfrage, 14)) ?? self::fail());
        $zweiter = $this->offenerLauf($abfrage, self::JETZT);

        $baLauf->zuordnen($baLauf->suchen(new BaAbfrageSuchen((int) $zweiter->getId(), $abfrage, 1)) ?? self::fail());

        $lauf = $this->lauf((int) $zweiter->getId());
        self::assertSame([16, 0, 6], [$lauf->getAbgerufen(), $lauf->getNeu(), $lauf->getAktualisiert()]);
    }

    public function testZuordnenMeldetDieAngelegtenStellenZumSichten(): void
    {
        $abfrage = new BaAbfrage('PHP', 'München', 25, false);
        $lauf = $this->offenerLauf($abfrage, self::JETZT);
        $baLauf = $this->baLauf();

        $sichten = $baLauf->zuordnen($baLauf->suchen(new BaAbfrageSuchen((int) $lauf->getId(), $abfrage, 14)) ?? self::fail());

        self::assertInstanceOf(StellenSichten::class, $sichten);
        $stellenIds = array_map(static fn (Stelle $s): int => (int) $s->getId(), self::getContainer()->get(StelleRepository::class)->findAll());
        self::assertNotEmpty($stellenIds);
        self::assertEqualsCanonicalizing($stellenIds, $sichten->stellenIds);
        self::assertSame($sichten->stellenIds, array_values(array_unique($sichten->stellenIds)));
    }

    public function testUnveraenderteBekannteAnzeigenLoesenKeinSichtenAus(): void
    {
        $abfrage = new BaAbfrage('PHP', 'München', 25, false);
        $baLauf = $this->baLauf();
        $erster = $this->offenerLauf($abfrage, self::JETZT);
        $baLauf->zuordnen($baLauf->suchen(new BaAbfrageSuchen((int) $erster->getId(), $abfrage, 14)) ?? self::fail());
        $zweiter = $this->offenerLauf($abfrage, self::JETZT);

        $sichten = $baLauf->zuordnen($baLauf->suchen(new BaAbfrageSuchen((int) $zweiter->getId(), $abfrage, 1)) ?? self::fail());

        self::assertNull($sichten);
        self::assertTrue($this->lauf((int) $zweiter->getId())->istBeendet());
    }

    public function testWiederAusgeschriebeneStelleWirdGesichtet(): void
    {
        $abfrage = new BaAbfrage('PHP', 'München', 25, false);
        $baLauf = $this->baLauf();
        $erster = $this->offenerLauf($abfrage, self::JETZT);
        $baLauf->zuordnen($baLauf->suchen(new BaAbfrageSuchen((int) $erster->getId(), $abfrage, 14)) ?? self::fail());
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $stelle = self::getContainer()->get(StelleRepository::class)->findOneBy([], ['id' => 'ASC']) ?? self::fail();
        foreach ($stelle->getAnzeigen() as $anzeige) {
            $anzeige->alsVerschwundenMarkieren(new \DateTimeImmutable(self::JETZT));
        }
        $stelle->alsNichtMehrAusgeschriebenMarkieren(new \DateTimeImmutable(self::JETZT));
        $em->flush();
        $zweiter = $this->offenerLauf($abfrage, self::JETZT);

        $sichten = $baLauf->zuordnen($baLauf->suchen(new BaAbfrageSuchen((int) $zweiter->getId(), $abfrage, 1)) ?? self::fail());

        self::assertInstanceOf(StellenSichten::class, $sichten);
        self::assertSame([(int) $stelle->getId()], $sichten->stellenIds);
    }

    /**
     * Liefert die BA einen Ort ohne Koordinaten, wird er beim Abruf in Deutschland geocodiert (#245); Orte mit
     * Koordinaten der BA werden nicht angefragt.
     */
    public function testOrteOhneKoordinatenWerdenBeimAbrufGeocodiert(): void
    {
        $this->geocoder = new GeocoderAttrappe(Geocodierung::keinTreffer(), ['80804 München' => Geocodierung::gefunden(48.17, 11.57)]);
        $this->jobsuche = self::jobsucheOhneKoordinaten();
        $abfrage = new BaAbfrage('PHP', 'München', 25, false);
        $lauf = $this->offenerLauf($abfrage, self::JETZT);
        $baLauf = $this->baLauf();

        $baLauf->zuordnen($baLauf->suchen(new BaAbfrageSuchen((int) $lauf->getId(), $abfrage, 14)) ?? self::fail());

        self::assertSame(['80804 München'], $this->geocoder->anfragen);
        self::assertSame([], $this->geocoder->weltweit);
        self::assertSame([[48.17, 11.57]], $this->koordinatenDerOrte(self::OHNE_KOORDINATEN));
    }

    /**
     * Scheitert das Geocoding technisch, wird die Anzeige trotzdem übernommen, ihr Ort vorerst ohne Koordinaten; der
     * Lauf endet deshalb nicht mit Fehler (#245, vom PO am 21.12.2026 entschieden).
     */
    public function testEinTechnischerFehlerDesGeocodingsLaesstDenLaufGelingen(): void
    {
        $this->geocoder = new GeocoderAttrappe(Geocodierung::fehler());
        $this->jobsuche = self::jobsucheOhneKoordinaten();
        $abfrage = new BaAbfrage('PHP', 'München', 25, false);
        $lauf = $this->offenerLauf($abfrage, self::JETZT);
        $baLauf = $this->baLauf();

        $baLauf->zuordnen($baLauf->suchen(new BaAbfrageSuchen((int) $lauf->getId(), $abfrage, 14)) ?? self::fail());

        $lauf = $this->lauf((int) $lauf->getId());
        self::assertSame([1, 1, 0, true, null], [$lauf->getAbgerufen(), $lauf->getNeu(), $lauf->getAktualisiert(), $lauf->istVollstaendig(), $lauf->getFehler()]);
        self::assertSame([[null, null]], $this->koordinatenDerOrte(self::OHNE_KOORDINATEN));
    }

    public function testEinFehlerDerSucheStehtImQuellenLauf(): void
    {
        $this->jobsuche = BaFixturesAttrappe::jobsuche(['PHP' => [500, 'Interner Fehler', 'text/plain']]);
        $abfrage = new BaAbfrage('PHP', 'München', 25, false);
        $lauf = $this->offenerLauf($abfrage, self::JETZT);
        $baLauf = $this->baLauf();

        self::assertNull($baLauf->zuordnen($baLauf->suchen(new BaAbfrageSuchen((int) $lauf->getId(), $abfrage, 14)) ?? self::fail()));

        $lauf = $this->lauf((int) $lauf->getId());
        self::assertTrue($lauf->istBeendet());
        self::assertSame([0, 0, 0, false, 'Seite 1: HTTP 500'], [$lauf->getAbgerufen(), $lauf->getNeu(), $lauf->getAktualisiert(), $lauf->istVollstaendig(), $lauf->getFehler()]);
    }

    /**
     * Wird eine Message erneut zugestellt, nachdem der Lauf schon abgeschlossen ist, passiert nichts mehr.
     */
    public function testEinBeendeterLaufWirdNichtNochEinmalBearbeitet(): void
    {
        $abfrage = new BaAbfrage('PHP', 'München', 25, false);
        $lauf = $this->beendeterLauf($abfrage, '2026-11-25 06:00:00');
        $baLauf = $this->baLauf();

        self::assertNull($baLauf->suchen(new BaAbfrageSuchen((int) $lauf->getId(), $abfrage, 14)));
        self::assertNull($baLauf->zuordnen(new BaAnzeigenZuordnen((int) $lauf->getId(), [['referenznummer' => 'x']], true, null)));

        self::assertSame([], $this->jobsuche->pfade);
        self::assertSame(0, $this->lauf((int) $lauf->getId())->getAbgerufen());
    }

    public function testEinUnbekannterLaufWirdIgnoriert(): void
    {
        self::assertNull($this->baLauf()->suchen(new BaAbfrageSuchen(999, new BaAbfrage('PHP', 'München', 25, false), 14)));
        self::assertSame([], $this->jobsuche->pfade);
    }

    public function testAbbrechenBeendetEinenOffenenLaufMitFehler(): void
    {
        $lauf = $this->offenerLauf(new BaAbfrage('PHP', 'München', 25, false), self::JETZT);

        $this->baLauf()->abbrechen((int) $lauf->getId(), 'Datenbank weg');

        $lauf = $this->lauf((int) $lauf->getId());
        self::assertTrue($lauf->istBeendet());
        self::assertFalse($lauf->istVollstaendig());
        self::assertSame('Abgebrochen: Datenbank weg', $lauf->getFehler());
    }

    public function testAbbrechenLaesstEinenBeendetenLaufInRuhe(): void
    {
        $lauf = $this->beendeterLauf(new BaAbfrage('PHP', 'München', 25, false), '2026-11-25 06:00:00');

        $this->baLauf()->abbrechen((int) $lauf->getId(), 'zu spät');

        self::assertNull($this->lauf((int) $lauf->getId())->getFehler());
    }

    /**
     * Ersetzt die BA-Jobsuche durch $this->jobsuche, bevor der Container sie das erste Mal baut.
     */
    private function baLauf(): BaLauf
    {
        $container = self::getContainer();
        if (!$container->initialized(BaJobsuche::class)) {
            $container->set(BaJobsuche::class, $this->jobsuche);
        }
        if (!$container->initialized(Geocoder::class)) {
            $container->set(Geocoder::class, $this->geocoder);
        }

        return $container->get(BaLauf::class);
    }

    /**
     * @param list<string> $keywords
     * @param string|null  $wohnort  wird als (gefundener) Wohnort des Jobsuchenden gesetzt; null lässt ihn, wie er ist
     */
    private function suchprofilAnlegen(array $keywords, ?string $wohnort, ?int $umkreisKm, RemoteModus $remoteModus = RemoteModus::Egal, bool $aktiv = true): void
    {
        if (null !== $wohnort) {
            $this->jobsuchender->setWohnort($wohnort, 48.137, 11.575);
        }
        $am = new \DateTimeImmutable(self::JETZT);
        $angaben = new SuchprofilAngaben();
        $angaben->name = implode(', ', $keywords);
        $angaben->keywords = $keywords;
        $angaben->umkreisKm = $umkreisKm;
        $angaben->remoteModus = $remoteModus;
        $angaben->aktiv = $aktiv;
        $suchprofil = new Suchprofil($this->jobsuchender, $am);
        $suchprofil->aendern($angaben, $am);

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist($suchprofil);
        $em->flush();
    }

    private function offenerLauf(BaAbfrage $abfrage, string $gestartet, QuellenLaufArt $art = QuellenLaufArt::Regulaer): QuellenLauf
    {
        $lauf = new QuellenLauf('ba', $art, $abfrage->bezeichnung(), new \DateTimeImmutable($gestartet), $abfrage->schluessel());
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist($lauf);
        $em->flush();

        return $lauf;
    }

    private function beendeterLauf(
        BaAbfrage $abfrage,
        string $gestartet,
        QuellenLaufArt $art = QuellenLaufArt::Regulaer,
        bool $vollstaendig = true,
        ?string $fehler = null,
    ): QuellenLauf {
        $lauf = $this->offenerLauf($abfrage, $gestartet, $art);
        $lauf->beenden((new \DateTimeImmutable($gestartet))->modify('+1 minute'), 0, 0, 0, $vollstaendig, $fehler);
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        return $lauf;
    }

    private function lauf(int $id): QuellenLauf
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();

        return $em->find(QuellenLauf::class, $id) ?? self::fail('Lauf fehlt');
    }

    /**
     * @return list<QuellenLauf>
     */
    private function laeufe(): array
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        return self::getContainer()->get(QuellenLaufRepository::class)->findBy([], ['id' => 'ASC']);
    }

    /**
     * Jobsuche, deren Suche nur die Anzeige OHNE_KOORDINATEN liefert, in Suche und Details ohne Koordinaten.
     */
    private static function jobsucheOhneKoordinaten(): BaJobsucheAttrappe
    {
        $ohneKoordinaten = static function (string $json): string {
            $daten = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
            \assert(\is_array($daten));
            $entfernen = static function (array $anzeige): array {
                if (\is_array($anzeige['stellenlokationen'] ?? null)) {
                    foreach ($anzeige['stellenlokationen'] as $i => $lokation) {
                        if (\is_array($lokation)) {
                            unset($lokation['breite'], $lokation['laenge']);
                            $anzeige['stellenlokationen'][$i] = $lokation;
                        }
                    }
                }

                return $anzeige;
            };
            if (\is_array($daten['ergebnisliste'] ?? null)) {
                $daten['ergebnisliste'] = array_map(static fn (mixed $e): mixed => \is_array($e) ? $entfernen($e) : $e, $daten['ergebnisliste']);
            } else {
                $daten = $entfernen($daten);
            }

            return json_encode($daten, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
        };
        $antworten = BaFixturesAttrappe::antworten(['PHP' => BaFixturesAttrappe::sucheMit([self::OHNE_KOORDINATEN])]);

        return new BaJobsucheAttrappe(static function (string $pfad) use ($antworten, $ohneKoordinaten): array {
            [$status, $inhalt, $contentType] = $antworten($pfad);

            return [$status, 200 === $status ? $ohneKoordinaten($inhalt) : $inhalt, $contentType];
        });
    }

    /**
     * Koordinaten der Orte der Stelle zur BA-Anzeige, frisch aus der Datenbank.
     *
     * @return list<array{?float, ?float}>
     */
    private function koordinatenDerOrte(string $referenznummer): array
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        $anzeige = self::getContainer()->get(AnzeigeRepository::class)->findOneBy(['quelle' => 'ba', 'externeId' => $referenznummer]) ?? self::fail('Anzeige fehlt');

        return array_map(static fn (StellenOrt $o): array => [$o->getLat(), $o->getLon()], $anzeige->getStelle()->getOrte());
    }
}
