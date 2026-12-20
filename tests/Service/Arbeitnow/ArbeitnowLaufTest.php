<?php

declare(strict_types=1);

namespace App\Tests\Service\Arbeitnow;

use App\Entity\Anzeige;
use App\Entity\Arbeitsmodell;
use App\Entity\Jobsuchender;
use App\Entity\QuellenLauf;
use App\Entity\QuellenLaufArt;
use App\Entity\RemoteModus;
use App\Entity\Sichtung;
use App\Entity\StellenOrt;
use App\Entity\Suchprofil;
use App\Message\StellenSichten;
use App\Repository\AnzeigeRepository;
use App\Repository\QuellenLaufRepository;
use App\Repository\SuchprofilRepository;
use App\Service\Arbeitnow\ArbeitnowFeedFehler;
use App\Service\Arbeitnow\ArbeitnowLauf;
use App\Service\Arbeitnow\ArbeitnowNormalisierung;
use App\Service\Geocoding\Geocoder;
use App\Service\Geocoding\Geocodierung;
use App\Service\Sichtung\Sichten;
use App\Service\Suchprofil\SuchprofilAngaben;
use App\Service\Zuordnung\Zuordnung;
use App\Tests\ArbeitnowFeedAttrappe;
use App\Tests\Fixtures\ArbeitnowFixturesTest;
use App\Tests\GeocoderAttrappe;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Arbeitnow-Lauf (Konzept § 4.3 „Arbeitnow“, #231): Feed blättern, nur passende Anzeigen übernehmen, Orte weltweit
 * geocodieren, zuordnen und einen QuellenLauf je Lauf führen. Gegen die gespeicherten echten Seiten in
 * tests/Fixtures/arbeitnow/ und gegen im Test gebaute Feed-Einträge.
 */
final class ArbeitnowLaufTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use JobsuchendeAnlegen;
    use TestzustandZuruecksetzen;

    private const string JETZT = '2026-12-19 07:15:00';

    private Jobsuchender $jobsuchender;
    private GeocoderAttrappe $geocoder;

    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime(new \DateTimeImmutable(self::JETZT));
        $this->geocoder = new GeocoderAttrappe(nachOrt: [
            'Penzberg' => Geocodierung::gefunden(47.7529, 11.3766),
            'München' => Geocodierung::gefunden(48.1371, 11.5754),
            'Berlin' => Geocodierung::gefunden(52.5170, 13.3889),
            'London' => Geocodierung::gefunden(51.5074, -0.1278),
        ]);
        $this->jobsuchender = $this->jobsuchendenAnlegen('anna@example.org');
        $this->wohnortSetzen($this->jobsuchender, 'Penzberg', 47.7529, 11.3766);
    }

    public function testStartenLegtEinenOffenenQuellenLaufOhneAbfrageAn(): void
    {
        $auftrag = $this->lauf(new ArbeitnowFeedAttrappe([]))->starten();

        $laeufe = $this->laeufe();
        self::assertCount(1, $laeufe);
        self::assertSame($laeufe[0]->getId(), $auftrag->quellenLaufId);
        self::assertSame('arbeitnow', $laeufe[0]->getQuelle());
        self::assertSame(QuellenLaufArt::Regulaer, $laeufe[0]->getArt());
        self::assertNull($laeufe[0]->getAbfrage());
        self::assertNull($laeufe[0]->getAbfrageSchluessel());
        self::assertFalse($laeufe[0]->istBeendet());
        self::assertEquals(new \DateTimeImmutable(self::JETZT), $laeufe[0]->getGestartet());
    }

    /**
     * Eine Seite mit deutschen, ausländischen und Remote-Anzeigen, Anzeigen ohne Ort, einer unbrauchbaren und einer, die
     * zu keinem Keyword passt; danach eine leere Seite.
     */
    public function testUebernimmtNurPassendeAnzeigenUndZaehltDenRest(): void
    {
        $this->suchprofilAnlegen(['PHP']);
        $feed = new ArbeitnowFeedAttrappe([[
            self::eintrag('berlin', 'PHP Developer', location: 'Berlin'),
            self::eintrag('london', 'Senior PHP Engineer', location: 'London'),
            self::eintrag('remote-ohne-ort', 'Remote Backend (PHP)', location: '', remote: true),
            self::eintrag('ohne-ort', 'PHP Developer Nirgendwo', location: ''),
            self::eintrag('java', 'Java Developer', location: 'München', beschreibung: '<p>Spring Boot</p>'),
            self::eintrag('ohne-firma', 'PHP Developer', location: 'Berlin', firma: ''),
            self::eintrag('beschreibung', 'Backend Developer', location: 'München', beschreibung: '<p>Wir nutzen <b>PHP</b> 8.5</p>'),
        ]]);

        $sichten = $this->abrufen($feed);

        self::assertSame([1, 2], $feed->abgerufen);
        $lauf = $this->laeufe()[0];
        self::assertTrue($lauf->istBeendet());
        self::assertNull($lauf->getFehler());
        self::assertTrue($lauf->istVollstaendig());
        self::assertSame(7, $lauf->getAbgerufen());
        self::assertSame(4, $lauf->getNeu());
        self::assertSame(0, $lauf->getAktualisiert());
        self::assertSame(2, $lauf->getUebersprungen());
        self::assertSame(1, $lauf->getNichtPassend());

        $anzeigen = $this->anzeigen();
        self::assertSame(['berlin', 'beschreibung', 'london', 'remote-ohne-ort'], array_keys($anzeigen));
        self::assertInstanceOf(StellenSichten::class, $sichten);
        self::assertCount(4, $sichten->stellenIds);

        $remote = $anzeigen['remote-ohne-ort']->getStelle();
        self::assertSame(Arbeitsmodell::Remote, $remote->getArbeitsmodell());
        self::assertSame([], $remote->getOrte());
        self::assertSame('Wir nutzen PHP 8.5', $anzeigen['beschreibung']->getStelle()->getBeschreibung());
        self::assertSame('https://www.arbeitnow.com/jobs/companies/beispiel/berlin', $anzeigen['berlin']->getUrl());
    }

    /**
     * Ein Eintrag in `data`, der kein Objekt ist, zählt als abgerufen und übersprungen, statt still wegzufallen; die
     * Anzeigen dahinter werden übernommen, und der Lauf ist erfolgreich.
     */
    public function testEintraegeOhneObjektWerdenAlsUebersprungenGezaehlt(): void
    {
        $this->suchprofilAnlegen(['PHP']);
        $feed = new ArbeitnowFeedAttrappe([[
            'kein Objekt',
            42,
            self::eintrag('berlin', 'PHP Developer', location: 'Berlin'),
        ]]);

        $this->abrufen($feed);

        $lauf = $this->laeufe()[0];
        self::assertTrue($lauf->istBeendet());
        self::assertNull($lauf->getFehler());
        self::assertSame(3, $lauf->getAbgerufen());
        self::assertSame(1, $lauf->getNeu());
        self::assertSame(2, $lauf->getUebersprungen());
        self::assertSame(['berlin'], array_keys($this->anzeigen()));
    }

    /**
     * Ein `slug` oder Ort über 255 Zeichen passt nicht in die Datenbank. Die Anzeige wird übersprungen, statt den Lauf
     * beim Speichern abzubrechen; die Anzeigen dahinter werden übernommen, und der Lauf ist erfolgreich.
     */
    public function testZuLangeWerteWerdenUebersprungenUndDerLaufGehtWeiter(): void
    {
        $this->suchprofilAnlegen(['PHP']);
        $feed = new ArbeitnowFeedAttrappe([[
            self::eintrag(str_repeat('s', 256), 'PHP Developer', location: 'Berlin'),
            self::eintrag('langer-ort', 'PHP Developer', location: 'Berlin; '.str_repeat('o', 256)),
            self::eintrag('berlin', 'PHP Developer', location: 'Berlin'),
        ]]);

        $this->abrufen($feed);

        $lauf = $this->laeufe()[0];
        self::assertTrue($lauf->istBeendet());
        self::assertNull($lauf->getFehler());
        self::assertTrue($lauf->istVollstaendig());
        self::assertSame(3, $lauf->getAbgerufen());
        self::assertSame(1, $lauf->getNeu());
        self::assertSame(2, $lauf->getUebersprungen());
        self::assertSame(['berlin'], array_keys($this->anzeigen()));
    }

    /**
     * Die gespeicherte echte Seite (13 Anzeigen: deutsche, ausländische, remote, ohne Ort), danach die gespeicherte leere
     * Seite. „Software Engineer“ treffen vier Anzeigen im Titel oder in der Beschreibung, zwei ohne Ort sind nicht
     * remote und werden übersprungen, sieben passen nicht.
     */
    public function testLaufGegenDieGespeichertenSeiten(): void
    {
        $this->suchprofilAnlegen(['Software Engineer']);
        $feed = new ArbeitnowFeedAttrappe([
            self::gespeicherteSeite('seite-1.json'),
            self::gespeicherteSeite('leer.json'),
        ]);

        $sichten = $this->abrufen($feed);

        self::assertSame([1, 2], $feed->abgerufen);
        $lauf = $this->laeufe()[0];
        self::assertNull($lauf->getFehler());
        self::assertTrue($lauf->istVollstaendig());
        self::assertSame(13, $lauf->getAbgerufen());
        self::assertSame(4, $lauf->getNeu());
        self::assertSame(0, $lauf->getAktualisiert());
        self::assertSame(2, $lauf->getUebersprungen());
        self::assertSame(7, $lauf->getNichtPassend());

        $anzeigen = $this->anzeigen();
        self::assertSame([
            'remote-junior-software-data-engineer-288655',
            'senior-software-engineer-aachen-492743',
            'senior-software-engineer-developer-infrastructure-gilching-342071',
            'senior-software-engineer-reporting-ia-f-h-lyon-307514',
        ], array_keys($anzeigen));
        self::assertInstanceOf(StellenSichten::class, $sichten);
        self::assertCount(4, $sichten->stellenIds);
        // „Remote“ der Remote-Anzeige ist kein Ort und wird nicht geocodiert
        self::assertSame(['Gilching, Bayern, Germany', 'Aachen', 'Lyon 🇫🇷'], $this->geocoder->weltweit);

        $remote = $anzeigen['remote-junior-software-data-engineer-288655']->getStelle();
        self::assertSame(Arbeitsmodell::Remote, $remote->getArbeitsmodell());
        self::assertSame('CoW DAO', $remote->getFirma());

        // Die Beschreibung kam als Entitäten kodiertes HTML
        $aachen = $anzeigen['senior-software-engineer-aachen-492743']->getStelle()->getBeschreibung();
        self::assertNotNull($aachen);
        self::assertStringNotContainsString('<p>', $aachen);
        self::assertStringNotContainsString('&lt;', $aachen);
        self::assertStringEndsWith('Find more English Speaking Jobs in Germany on Arbeitnow', $aachen);
    }

    /**
     * Orte von Arbeitnow werden weltweit geocodiert (Konzept § 4.3); nur die übernommenen Anzeigen fragen an.
     */
    public function testOrteWerdenWeltweitGeocodiert(): void
    {
        $this->suchprofilAnlegen(['PHP']);
        $feed = new ArbeitnowFeedAttrappe([[
            self::eintrag('london', 'PHP Engineer', location: 'London; Berlin'),
            self::eintrag('java', 'Java Developer', location: 'Paris'),
        ]]);

        $this->abrufen($feed);

        self::assertSame(['London', 'Berlin'], $this->geocoder->weltweit);
        self::assertSame(['London', 'Berlin'], $this->geocoder->anfragen);
        $orte = $this->anzeigen()['london']->getStelle()->getOrte();
        self::assertSame(['London', 'Berlin'], array_map(static fn (StellenOrt $ort): string => $ort->getLabel(), $orte));
        self::assertSame(51.5074, $orte[0]->getLat());
        self::assertSame(-0.1278, $orte[0]->getLon());
    }

    /**
     * Suchprofile von Konten in der Löschfrist und von wartenden Konten zählen nicht (Konzept § 4.3), inaktive auch nicht.
     */
    public function testNurKeywordsAktiverSuchprofileZugelassenerKontenAusserhalbDerLoeschfrist(): void
    {
        $this->suchprofilAnlegen(['PHP']);
        $this->suchprofilAnlegen(['Rust'], aktiv: false);
        $bert = $this->jobsuchendenAnlegen('bert@example.org');
        $this->suchprofilAnlegen(['Kotlin'], jobsuchender: $bert);
        $bert->loeschungBeantragen(new \DateTimeImmutable(self::JETZT));
        $carla = $this->jobsuchendenAnlegen('carla@example.org', zugelassen: false);
        $this->suchprofilAnlegen(['Golang'], jobsuchender: $carla);
        $this->em()->flush();
        $feed = new ArbeitnowFeedAttrappe([[
            self::eintrag('php', 'PHP Developer', location: 'Berlin'),
            self::eintrag('rust', 'Rust Developer', location: 'Berlin'),
            self::eintrag('kotlin', 'Kotlin Developer', location: 'Berlin'),
            self::eintrag('golang', 'Golang Developer', location: 'Berlin'),
        ]]);

        $this->abrufen($feed);

        self::assertSame(['php'], array_keys($this->anzeigen()));
        self::assertSame(3, $this->laeufe()[0]->getNichtPassend());
    }

    public function testOhneAktiveSuchprofileWirdNichtsUebernommen(): void
    {
        $feed = new ArbeitnowFeedAttrappe([[self::eintrag('php', 'PHP Developer', location: 'Berlin')]]);

        self::assertNull($this->abrufen($feed));

        self::assertSame([], $this->anzeigen());
        self::assertSame(1, $this->laeufe()[0]->getNichtPassend());
    }

    public function testEinZweiterLaufAktualisiertBekannteAnzeigen(): void
    {
        $this->suchprofilAnlegen(['PHP']);
        $this->abrufen(new ArbeitnowFeedAttrappe([[self::eintrag('php', 'PHP Developer', location: 'Berlin')]]));

        $this->abrufen(new ArbeitnowFeedAttrappe([[self::eintrag('php', 'PHP Developer', location: 'Berlin')]]));

        $laeufe = $this->laeufe();
        self::assertSame([1, 0], [$laeufe[0]->getNeu(), $laeufe[1]->getNeu()]);
        self::assertSame([0, 1], [$laeufe[0]->getAktualisiert(), $laeufe[1]->getAktualisiert()]);
        self::assertCount(1, $this->anzeigen());
    }

    /**
     * Ohne erfolgreichen Lauf blättert der Lauf bis zum Seitenlimit (Konzept § 4.3); dann ist er unvollständig, aber
     * ohne Fehler.
     */
    public function testOhneErfolgreichenLaufBisZumSeitenlimit(): void
    {
        $this->suchprofilAnlegen(['PHP']);
        $alt = (new \DateTimeImmutable(self::JETZT))->modify('-20 days')->getTimestamp();
        $feed = new ArbeitnowFeedAttrappe([
            [self::eintrag('a', 'PHP A', location: 'Berlin', erstellt: $alt)],
            [self::eintrag('b', 'PHP B', location: 'Berlin', erstellt: $alt)],
            [self::eintrag('c', 'PHP C', location: 'Berlin', erstellt: $alt)],
        ]);

        $this->abrufen($feed, seitenlimit: 2);

        self::assertSame([1, 2], $feed->abgerufen);
        $lauf = $this->laeufe()[0];
        self::assertFalse($lauf->istVollstaendig());
        self::assertNull($lauf->getFehler());
        self::assertSame(2, $lauf->getNeu());
    }

    /**
     * Geblättert wird bis zu einer Seite, deren Anzeigen alle älter sind als der Start des letzten erfolgreichen Laufs
     * minus 1 Tag (Konzept § 4.3). Diese Seite wird noch übernommen, die nächste nicht mehr abgerufen. Ein späterer
     * Lauf mit Fehler zählt nicht als erfolgreich.
     */
    public function testBlaettertBisZurSeiteMitNurAelterenAnzeigen(): void
    {
        $this->suchprofilAnlegen(['PHP']);
        $this->beendeterLauf('2026-12-18 19:15:00');
        $this->beendeterLauf('2026-12-19 01:00:00', fehler: 'Arbeitnow antwortet mit HTTP 500');
        // Grenze: 2026-12-17 19:15
        $jung = (new \DateTimeImmutable('2026-12-17 19:16:00'))->getTimestamp();
        $alt = (new \DateTimeImmutable('2026-12-17 19:14:00'))->getTimestamp();
        $feed = new ArbeitnowFeedAttrappe([
            [self::eintrag('a', 'PHP A', location: 'Berlin', erstellt: $jung), self::eintrag('b', 'PHP B', location: 'Berlin', erstellt: $alt)],
            // Nicht streng sortiert: eine jüngere Anzeige auf Seite 2 hält das Blättern am Laufen
            [self::eintrag('c', 'PHP C', location: 'Berlin', erstellt: $alt), self::eintrag('d', 'PHP D', location: 'Berlin', erstellt: $jung)],
            [self::eintrag('e', 'PHP E', location: 'Berlin', erstellt: $alt), self::eintrag('f', 'Java F', location: 'Berlin', erstellt: $alt)],
            [self::eintrag('g', 'PHP G', location: 'Berlin', erstellt: $alt)],
        ]);

        $this->abrufen($feed);

        self::assertSame([1, 2, 3], $feed->abgerufen);
        $lauf = $this->laeufe()[2];
        self::assertTrue($lauf->istVollstaendig());
        self::assertSame(5, $lauf->getNeu());
        self::assertSame(['a', 'b', 'c', 'd', 'e'], array_keys($this->anzeigen()));
    }

    /**
     * Ein Fehler bricht das Blättern ab; die bis dahin gelesenen Anzeigen bleiben (Konzept § 4.3).
     */
    public function testEinFehlerBrichtAbUndDieGelesenenAnzeigenBleiben(): void
    {
        $this->suchprofilAnlegen(['PHP']);
        $feed = new ArbeitnowFeedAttrappe([
            [self::eintrag('a', 'PHP A', location: 'Berlin')],
            new ArbeitnowFeedFehler('Seite 2: HTTP 503'),
            [self::eintrag('c', 'PHP C', location: 'Berlin')],
        ]);

        $sichten = $this->abrufen($feed);

        self::assertSame([1, 2], $feed->abgerufen);
        $lauf = $this->laeufe()[0];
        self::assertTrue($lauf->istBeendet());
        self::assertSame('Seite 2: HTTP 503', $lauf->getFehler());
        self::assertFalse($lauf->istVollstaendig());
        self::assertSame(1, $lauf->getNeu());
        self::assertSame(['a'], array_keys($this->anzeigen()));
        self::assertNotNull($sichten);
    }

    /**
     * Eine Ausnahme mitten im Lauf (hier aus dem Geocoder, stellvertretend für Zuordnung oder Datenbank): Die schon
     * zugeordneten Anzeigen bleiben gespeichert, und die Zähler des abgebrochenen Laufs passen dazu. abbrechen() im
     * Befehl sieht den Zwischenstand im Speicher, also auch die nicht passende Anzeige.
     */
    public function testEineAusnahmeMittenImLaufHinterlaesstZaehlerPassendZumDatenbestand(): void
    {
        $this->suchprofilAnlegen(['PHP']);
        $lauf = $this->lauf($this->feedMitAusnahme(), geocoder: $this->geocoderMitAusnahme());
        $auftrag = $lauf->starten();

        try {
            $lauf->abrufen($auftrag);
            self::fail('Die Ausnahme aus dem Geocoder hätte durchschlagen müssen.');
        } catch (\RuntimeException $e) {
            self::assertSame('Geocoder kaputt', $e->getMessage());
        }
        $lauf->abbrechen($auftrag->quellenLaufId, 'Geocoder kaputt');

        $beendet = $this->laeufe()[0];
        self::assertSame('Abgebrochen: Geocoder kaputt', $beendet->getFehler());
        self::assertSame(['a'], array_keys($this->anzeigen()));
        self::assertSame(2, $beendet->getAbgerufen());
        self::assertSame(1, $beendet->getNeu());
        self::assertSame(0, $beendet->getAktualisiert());
        self::assertSame(0, $beendet->getUebersprungen());
        self::assertSame(1, $beendet->getNichtPassend());
    }

    /**
     * Wie oben, aber im Worker nach einem Datenbankfehler: QuellenLaufAbbrechen liest den Lauf neu aus der Datenbank.
     * Dort steht der Zwischenstand der letzten Zuordnung, passend zu den gespeicherten Anzeigen.
     */
    public function testNachEinerAusnahmeStehtDerZwischenstandInDerDatenbank(): void
    {
        $this->suchprofilAnlegen(['PHP']);
        $lauf = $this->lauf($this->feedMitAusnahme(), geocoder: $this->geocoderMitAusnahme());
        $auftrag = $lauf->starten();

        try {
            $lauf->abrufen($auftrag);
            self::fail('Die Ausnahme aus dem Geocoder hätte durchschlagen müssen.');
        } catch (\RuntimeException) {
        }
        $this->em()->clear();
        $lauf->abbrechen($auftrag->quellenLaufId, 'Datenbank weg');

        $beendet = $this->laeufe()[0];
        self::assertSame('Abgebrochen: Datenbank weg', $beendet->getFehler());
        self::assertSame(['a'], array_keys($this->anzeigen()));
        self::assertSame(1, $beendet->getAbgerufen());
        self::assertSame(1, $beendet->getNeu());
        self::assertSame(0, $beendet->getAktualisiert());
        self::assertSame(0, $beendet->getUebersprungen());
    }

    /**
     * Scheitert das Geocoding technisch (Drossel, Timeout, Nominatim nicht erreichbar), stünde ein Ort im Ausland ohne
     * Koordinaten da und gälte als im Umkreis (ADR 0003). Eine solche Anzeige wird deshalb zurückgestellt: Der Lauf
     * übernimmt sie nicht, zählt sie als übersprungen und endet mit Fehler, sodass der nächste Lauf wieder bis zum
     * Start des letzten erfolgreichen Laufs blättert und sie erneut liest. Remote-Anzeigen kommen ohnehin durch; sie
     * werden übernommen, der Ort bleibt ohne Koordinaten.
     */
    public function testScheitertDasGeocodingWirdDieAnzeigeZurueckgestellt(): void
    {
        $this->suchprofilAnlegen(['PHP'], umkreisKm: 50);
        $this->geocoder->nachOrt['London'] = Geocodierung::fehler();
        $seite = [
            self::eintrag('london', 'PHP Developer', location: 'London', firma: 'London Ltd'),
            self::eintrag('muenchen', 'PHP Developer', location: 'München', firma: 'München GmbH'),
            self::eintrag('london-remote', 'PHP Developer', location: 'London', firma: 'Remote Ltd', remote: true),
        ];

        $this->abrufen(new ArbeitnowFeedAttrappe([$seite, []]));

        $lauf = $this->laeufe()[0];
        self::assertSame(3, $lauf->getAbgerufen());
        self::assertSame(2, $lauf->getNeu());
        self::assertSame(1, $lauf->getUebersprungen());
        self::assertSame(0, $lauf->getNichtPassend());
        self::assertSame('1 Anzeige zurückgestellt: Geocoding technisch gescheitert', $lauf->getFehler());
        self::assertFalse($lauf->istVollstaendig());
        self::assertSame(['london-remote', 'muenchen'], array_keys($this->anzeigen()));

        // Der nächste Lauf liest die Anzeige erneut, das Geocoding geht wieder: London ist kein Treffer
        $this->geocoder->nachOrt['London'] = Geocodierung::gefunden(51.5074, -0.1278);
        $sichten = $this->abrufen(new ArbeitnowFeedAttrappe([$seite, []]));

        $zweiter = $this->laeufe()[1];
        self::assertNull($zweiter->getFehler());
        self::assertSame(1, $zweiter->getNeu());
        self::assertSame(['london', 'london-remote', 'muenchen'], array_keys($this->anzeigen()));
        self::assertNotNull($sichten);
        self::getContainer()->get(Sichten::class)->stellenSichten($sichten->stellenIds);
        self::assertFalse($this->sichtung('london')->istTreffer());
    }

    public function testZaehltMehrereZurueckgestellteAnzeigen(): void
    {
        $this->suchprofilAnlegen(['PHP']);
        $this->geocoder->nachOrt['London'] = Geocodierung::fehler();

        $this->abrufen(new ArbeitnowFeedAttrappe([[
            self::eintrag('a', 'PHP A', location: 'London'),
            self::eintrag('b', 'PHP B', location: 'Berlin; London', firma: 'Andere'),
        ]]));

        $lauf = $this->laeufe()[0];
        self::assertSame(2, $lauf->getUebersprungen());
        self::assertSame('2 Anzeigen zurückgestellt: Geocoding technisch gescheitert', $lauf->getFehler());
        self::assertSame([], $this->anzeigen());
    }

    /**
     * Ein gemerktes „kein Treffer“ ist kein technischer Fehler: Die Anzeige wird übernommen, der Ort bleibt ohne
     * Koordinaten (ADR 0003).
     */
    public function testOhneTrefferWirdDieAnzeigeUebernommen(): void
    {
        $this->suchprofilAnlegen(['PHP']);

        $this->abrufen(new ArbeitnowFeedAttrappe([[self::eintrag('a', 'PHP A', location: 'Nirgendwo')], []]));

        $lauf = $this->laeufe()[0];
        self::assertNull($lauf->getFehler());
        self::assertSame(1, $lauf->getNeu());
        self::assertSame(['a'], array_keys($this->anzeigen()));
    }

    public function testEineErneutZugestellteMessageTutNichts(): void
    {
        $this->suchprofilAnlegen(['PHP']);
        $lauf = $this->lauf(new ArbeitnowFeedAttrappe([[self::eintrag('a', 'PHP A', location: 'Berlin')]]));
        $auftrag = $lauf->starten();
        $lauf->abrufen($auftrag);

        self::assertNull($lauf->abrufen($auftrag));

        self::assertSame(1, $this->laeufe()[0]->getNeu());
    }

    /**
     * Zuordnung und Sichten wie bei der BA: Eine Stelle in London ist für ein Suchprofil mit Wohnort in Bayern und
     * Remote-Modus „egal“ kein Treffer, eine in München im Umkreis schon, und eine Remote-Stelle in London auch.
     */
    public function testStelleInLondonIstFuerWohnortInBayernKeinTreffer(): void
    {
        $this->suchprofilAnlegen(['PHP'], umkreisKm: 50);
        $feed = new ArbeitnowFeedAttrappe([[
            self::eintrag('london', 'PHP Developer', location: 'London', firma: 'London Ltd'),
            self::eintrag('muenchen', 'PHP Developer', location: 'München', firma: 'München GmbH'),
            self::eintrag('london-remote', 'PHP Developer', location: 'London', firma: 'Remote Ltd', remote: true),
        ]]);

        $sichten = $this->abrufen($feed);
        self::assertNotNull($sichten);
        self::getContainer()->get(Sichten::class)->stellenSichten($sichten->stellenIds);

        self::assertSame(['london' => false, 'muenchen' => true, 'london-remote' => true], $this->treffer());
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $london = $this->sichtung('london');
        self::assertGreaterThan(900, $london->getEntfernungKm());
    }

    private function lauf(ArbeitnowFeedAttrappe $feed, int $seitenlimit = 10, ?Geocoder $geocoder = null): ArbeitnowLauf
    {
        $container = self::getContainer();

        return new ArbeitnowLauf(
            $feed,
            new ArbeitnowNormalisierung(),
            $geocoder ?? $this->geocoder,
            $container->get(Zuordnung::class),
            $container->get(SuchprofilRepository::class),
            $container->get(QuellenLaufRepository::class),
            $this->em(),
            $container->get(ClockInterface::class),
            $seitenlimit,
        );
    }

    private function feedMitAusnahme(): ArbeitnowFeedAttrappe
    {
        return new ArbeitnowFeedAttrappe([[
            self::eintrag('a', 'PHP A', location: 'Berlin'),
            self::eintrag('x', 'Java X', location: 'Berlin'),
            self::eintrag('b', 'PHP B', location: 'Kaputtstadt'),
            self::eintrag('c', 'PHP C', location: 'Berlin'),
        ]]);
    }

    private function geocoderMitAusnahme(): Geocoder
    {
        return new class($this->geocoder) implements Geocoder {
            public function __construct(private readonly Geocoder $sonst)
            {
            }

            public function geocode(string $anfrage, bool $weltweit = false): Geocodierung
            {
                if ('Kaputtstadt' === $anfrage) {
                    throw new \RuntimeException('Geocoder kaputt');
                }

                return $this->sonst->geocode($anfrage, $weltweit);
            }
        };
    }

    private function abrufen(ArbeitnowFeedAttrappe $feed, int $seitenlimit = 10): ?StellenSichten
    {
        $lauf = $this->lauf($feed, $seitenlimit);

        return $lauf->abrufen($lauf->starten());
    }

    /**
     * @param list<string> $keywords
     */
    private function suchprofilAnlegen(array $keywords, int $umkreisKm = 40, RemoteModus $remoteModus = RemoteModus::Egal, bool $aktiv = true, ?Jobsuchender $jobsuchender = null): void
    {
        $am = new \DateTimeImmutable(self::JETZT);
        $angaben = new SuchprofilAngaben();
        $angaben->name = implode(', ', $keywords);
        $angaben->keywords = $keywords;
        $angaben->umkreisKm = $umkreisKm;
        $angaben->remoteModus = $remoteModus;
        $angaben->aktiv = $aktiv;
        $suchprofil = new Suchprofil($jobsuchender ?? $this->jobsuchender, $am);
        $suchprofil->aendern($angaben, $am);
        $this->em()->persist($suchprofil);
        $this->em()->flush();
    }

    private function beendeterLauf(string $gestartet, ?string $fehler = null): void
    {
        $lauf = new QuellenLauf(ArbeitnowNormalisierung::QUELLE, QuellenLaufArt::Regulaer, null, new \DateTimeImmutable($gestartet));
        $lauf->beenden((new \DateTimeImmutable($gestartet))->modify('+5 minutes'), 0, 0, 0, true, $fehler);
        $this->em()->persist($lauf);
        $this->em()->flush();
    }

    /**
     * @return array<string, mixed>
     */
    private static function eintrag(string $slug, string $titel, string $location, bool $remote = false, string $firma = 'Beispiel', string $beschreibung = '<p>Text</p>', ?int $erstellt = null): array
    {
        return [
            'slug' => $slug,
            'company_name' => $firma,
            'title' => $titel,
            'description' => $beschreibung,
            'remote' => $remote,
            'url' => 'https://www.arbeitnow.com/jobs/companies/beispiel/'.$slug,
            'tags' => [],
            'job_types' => [],
            'location' => $location,
            'created_at' => $erstellt ?? (new \DateTimeImmutable(self::JETZT))->modify('-1 hour')->getTimestamp(),
        ];
    }

    /**
     * @return list<array<mixed>>
     */
    private static function gespeicherteSeite(string $datei): array
    {
        return array_values(array_filter(ArbeitnowFixturesTest::seite($datei)['data'], \is_array(...)));
    }

    /**
     * @return list<QuellenLauf>
     */
    private function laeufe(): array
    {
        $this->em()->clear();

        return self::getContainer()->get(QuellenLaufRepository::class)->findBy([], ['id' => 'ASC']);
    }

    /**
     * @return array<string, Anzeige> nach externer ID, sortiert
     */
    private function anzeigen(): array
    {
        $this->em()->clear();
        $anzeigen = [];
        foreach (self::getContainer()->get(AnzeigeRepository::class)->findBy(['quelle' => 'arbeitnow'], ['externeId' => 'ASC']) as $anzeige) {
            $anzeigen[$anzeige->getExterneId()] = $anzeige;
        }

        return $anzeigen;
    }

    /**
     * @return array<string, bool> Treffer je externer ID der Anzeige
     */
    private function treffer(): array
    {
        $ergebnis = [];
        foreach (['london', 'muenchen', 'london-remote'] as $slug) {
            $ergebnis[$slug] = $this->sichtung($slug)->istTreffer();
        }

        return $ergebnis;
    }

    private function sichtung(string $slug): Sichtung
    {
        $anzeige = self::getContainer()->get(AnzeigeRepository::class)->findOneBy(['quelle' => 'arbeitnow', 'externeId' => $slug]);
        self::assertInstanceOf(Anzeige::class, $anzeige);
        $sichtung = $this->em()->getRepository(Sichtung::class)->findOneBy(['jobsuchender' => $this->jobsuchender->getId(), 'stelle' => $anzeige->getStelle()]);
        self::assertInstanceOf(Sichtung::class, $sichtung);

        return $sichtung;
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
