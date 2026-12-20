<?php

declare(strict_types=1);

namespace App\Tests\Service\Arbeitnow;

use App\Entity\Anzeige;
use App\Entity\Arbeitsmodell;
use App\Entity\Stelle;
use App\Entity\StellenOrt;
use App\Repository\AnzeigeRepository;
use App\Service\Arbeitnow\ArbeitnowAnzeigeNeuLesen;
use App\Service\Arbeitnow\ArbeitnowNormalisierung;
use App\Service\Arbeitnow\ArbeitnowOrte;
use App\Service\Ba\BaNormalisierung;
use App\Service\Geocoding\Geocoder;
use App\Service\Geocoding\Geocodierung;
use App\Service\Zuordnung\NormalisierteAnzeige;
use App\Service\Zuordnung\Trennen;
use App\Service\Zuordnung\Zuordnung;
use App\Tests\Fixtures\ArbeitnowFixturesTest;
use App\Tests\GeocoderAttrappe;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Eine gespeicherte Arbeitnow-Anzeige wird aus ihren Rohdaten genauso gelesen wie beim Einsammeln, samt weltweit
 * geocodierter Orte (docs/quellen.md, „Für jeden automatischen Quellen-Adapter“; #231). Das Trennen braucht das
 * (Konzept § 4.4 Punkt 3).
 */
final class ArbeitnowAnzeigeNeuLesenTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use JobsuchendeAnlegen;
    use TestzustandZuruecksetzen;

    private GeocoderAttrappe $geocoder;

    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime(new \DateTimeImmutable('2026-12-19 07:15:00'));
        $this->geocoder = new GeocoderAttrappe(nachOrt: [
            'Berlin' => Geocodierung::gefunden(52.5170, 13.3889),
            'Munich' => Geocodierung::gefunden(48.1371, 11.5754),
            'London' => Geocodierung::gefunden(51.5074, -0.1278),
        ]);
        self::getContainer()->set(Geocoder::class, $this->geocoder);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function gespeicherteAnzeigen(): iterable
    {
        yield 'zwei Orte' => ['senior-account-executive-enterprise-sales-berlin-munich-195193'];
        yield 'im Ausland' => ['environmental-sustainability-manager-london-414602'];
        yield 'nur Platzhalter, remote' => ['remote-junior-software-data-engineer-288655'];
    }

    #[DataProvider('gespeicherteAnzeigen')]
    public function testWieBeimEinsammeln(string $slug): void
    {
        $eingesammelt = $this->einsammeln(self::ausSeite($slug));

        $gelesen = $this->neuLesen($this->gespeichert($slug));

        self::assertEquals($eingesammelt, $gelesen);
    }

    public function testOrteKommenWeltweitGeocodiertMitKoordinaten(): void
    {
        $slug = 'senior-account-executive-enterprise-sales-berlin-munich-195193';
        $this->einsammeln(self::ausSeite($slug));
        $this->geocoder->anfragen = [];
        $this->geocoder->weltweit = [];

        $gelesen = $this->neuLesen($this->gespeichert($slug));

        self::assertNotNull($gelesen);
        self::assertSame(['Berlin', 'Munich'], $this->geocoder->weltweit);
        self::assertSame($this->geocoder->anfragen, $this->geocoder->weltweit);
        self::assertSame([[52.5170, 13.3889], [48.1371, 11.5754]], array_map(static fn ($o): array => [$o->lat, $o->lon], $gelesen->orte));
    }

    public function testScheitertDasGeocodingTechnischLiestErNichts(): void
    {
        $slug = 'environmental-sustainability-manager-london-414602';
        $this->einsammeln(self::ausSeite($slug));
        $this->geocoder->nachOrt['London'] = Geocodierung::fehler();

        // Ohne Koordinaten gälte London als im Umkreis (ADR 0003); wie im Lauf wird die Anzeige nicht so gelesen.
        self::assertNull($this->neuLesen($this->gespeichert($slug)));
    }

    public function testEineRemoteAnzeigeKommtAuchOhneKoordinatenDurch(): void
    {
        $eintrag = self::ausSeite('environmental-sustainability-manager-london-414602');
        $eintrag['remote'] = true;
        $this->einsammeln($eintrag);
        $this->geocoder->nachOrt['London'] = Geocodierung::fehler();

        $gelesen = $this->neuLesen($this->gespeichert('environmental-sustainability-manager-london-414602'));

        self::assertNotNull($gelesen);
        self::assertSame(Arbeitsmodell::Remote, $gelesen->arbeitsmodell);
        self::assertSame([['London', null, null]], array_map(static fn ($o): array => [$o->label, $o->lat, $o->lon], $gelesen->orte));
    }

    /**
     * @param array<mixed> $rohdaten
     */
    #[DataProvider('unbrauchbareRohdaten')]
    public function testUnbrauchbareRohdatenErgebenNichts(array $rohdaten): void
    {
        $anzeige = new Anzeige(new Stelle('Muster GmbH', 'PHP-Entwickler (m/w/d)', new \DateTimeImmutable()), ArbeitnowNormalisierung::QUELLE, 'x', new \DateTimeImmutable());
        $anzeige->setRohdaten($rohdaten);

        self::assertNull($this->neuLesen($anzeige));
    }

    /**
     * @return iterable<string, array{array<mixed>}>
     */
    public static function unbrauchbareRohdaten(): iterable
    {
        $eintrag = self::ausSeite('environmental-sustainability-manager-london-414602');

        yield 'keine Rohdaten' => [[]];
        yield 'Eintrag ist kein Array' => [['eintrag' => 'kaputt']];
        yield 'Eintrag auf oberster Ebene statt unter „eintrag“' => [$eintrag];
        $ohneSlug = $eintrag;
        unset($ohneSlug['slug']);
        yield 'ohne slug (UnbrauchbareArbeitnowAnzeige)' => [['eintrag' => $ohneSlug]];
        yield 'ohne Ort und nicht remote (UnbrauchbareArbeitnowAnzeige)' => [['eintrag' => ['location' => ''] + $eintrag]];
    }

    /**
     * Seit #233 lehnt das Trennen an Stellen mit Anzeigen einer Quelle ohne Leser ab. Mit dem Leser trennt ein Admin
     * eine Arbeitnow-Anzeige ab; die neue Stelle hat den Ort mit Koordinaten, die alte behält nur den der BA-Anzeige.
     */
    public function testEinAdminTrenntEineArbeitnowAnzeigeAb(): void
    {
        $admin = $this->jobsuchendenAnlegen('admin@example.org', istAdmin: true);
        $ba = $this->zuordnen(self::getContainer()->get(BaNormalisierung::class)->normalisieren([
            'referenznummer' => 'A-1',
            'firma' => 'Verdantis',
            'stellenangebotsTitel' => 'Environmental Sustainability Manager, London',
            'stellenlokationen' => [['adresse' => ['ort' => 'München', 'plz' => '81673'], 'breite' => 48.13, 'laenge' => 11.61]],
        ], null));
        $this->einsammeln(self::ausSeite('environmental-sustainability-manager-london-414602'));
        $arbeitnow = $this->gespeichert('environmental-sustainability-manager-london-414602');
        self::assertSame($ba->getStelle()->getId(), $arbeitnow->getStelle()->getId(), 'Beide Anzeigen gehören zu einer Stelle');
        $alteId = $arbeitnow->getStelle()->getId();

        $neu = self::getContainer()->get(Trennen::class)->trennen($arbeitnow, $admin);
        $this->em()->clear();

        $neu = $this->em()->find(Stelle::class, $neu->getId());
        $alt = $this->em()->find(Stelle::class, $alteId);
        self::assertNotNull($neu);
        self::assertNotNull($alt);
        self::assertSame([['London', 51.5074, -0.1278]], array_map(static fn (StellenOrt $o): array => [$o->getLabel(), $o->getLat(), $o->getLon()], $neu->getOrte()));
        self::assertSame(['München'], array_map(static fn (StellenOrt $o): string => $o->getLabel(), $alt->getOrte()));
    }

    /**
     * Wie im Lauf: normalisieren, weltweit geocodieren, zuordnen.
     *
     * @param array<mixed> $eintrag
     */
    private function einsammeln(array $eintrag): NormalisierteAnzeige
    {
        $anzeige = ArbeitnowOrte::geocodiert($this->geocoder, new ArbeitnowNormalisierung()->normalisieren($eintrag));
        self::assertNotNull($anzeige);
        $this->zuordnen($anzeige);

        return $anzeige;
    }

    private function zuordnen(NormalisierteAnzeige $anzeige): Anzeige
    {
        return self::getContainer()->get(Zuordnung::class)->zuordnen($anzeige)->anzeige;
    }

    private function neuLesen(Anzeige $anzeige): ?NormalisierteAnzeige
    {
        return self::getContainer()->get(ArbeitnowAnzeigeNeuLesen::class)->neuLesen($anzeige);
    }

    /**
     * Die Anzeige frisch aus der Datenbank, so wie Trennen sie liest.
     */
    private function gespeichert(string $slug): Anzeige
    {
        $this->em()->clear();
        $anzeige = self::getContainer()->get(AnzeigeRepository::class)->findOneBy(['quelle' => ArbeitnowNormalisierung::QUELLE, 'externeId' => $slug]);
        self::assertInstanceOf(Anzeige::class, $anzeige);

        return $anzeige;
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    /**
     * @return array<mixed>
     */
    private static function ausSeite(string $slug): array
    {
        foreach (ArbeitnowFixturesTest::seite('seite-1.json')['data'] as $eintrag) {
            if (\is_array($eintrag) && ($eintrag['slug'] ?? null) === $slug) {
                return $eintrag;
            }
        }
        self::fail('Nicht in den Fixtures: '.$slug);
    }
}
