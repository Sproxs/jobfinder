<?php

declare(strict_types=1);

namespace App\Tests\Service\Geocoding;

use App\Entity\Bewerbungsstand;
use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Entity\StellenOrt;
use App\Entity\Suchprofil;
use App\Message\StellenSichten;
use App\MessageHandler\StellenSichtenMessageHandler;
use App\Repository\OrtscacheRepository;
use App\Repository\SichtungRepository;
use App\Service\Ba\BaNormalisierung;
use App\Service\Geocoding\GecachterGeocoder;
use App\Service\Geocoding\Geocodierung;
use App\Service\Geocoding\Ortsnachholergebnis;
use App\Service\Geocoding\Ortsnachholung;
use App\Service\Geocoding\Ortssuche;
use App\Service\Sichtung\Sichten;
use App\Service\Suchprofil\SuchprofilAngaben;
use App\Service\Zuordnung\NormalisierteAnzeige;
use App\Service\Zuordnung\NormalisierterOrt;
use App\Service\Zuordnung\Zuordnung;
use App\Tests\AsyncNachrichten;
use App\Tests\GeocoderAttrappe;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\PersistentCollection;
use Psr\Clock\ClockInterface;
use Psr\Log\AbstractLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Der tägliche Nachhol-Job geocodiert gespeicherte Orte ohne Koordinaten (#245, Konzept § 3, § 4.5; ADR 0003): Orte
 * von Stellen und Orte manueller Anzeigen in Deutschland nach der Suchreihenfolge aus Ortssuche, Orte, die nur
 * Arbeitnow-Anzeigen nennen, weltweit. Bekommt ein Ort Koordinaten, wird die Stelle neu gesichtet.
 */
final class OrtsnachholungTest extends KernelTestCase
{
    use AsyncNachrichten;
    use ClockSensitiveTrait;
    use JobsuchendeAnlegen;
    use TestzustandZuruecksetzen;

    private const string JETZT = '2026-12-22 03:00:00';

    private GeocoderAttrappe $geocoder;
    /** @var list<string> */
    private array $log = [];

    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime(new \DateTimeImmutable(self::JETZT));
        $this->geocoder = new GeocoderAttrappe(Geocodierung::keinTreffer());
    }

    public function testOrtEinerStelleWirdNachDerSuchreihenfolgeInDeutschlandNachgeholt(): void
    {
        $this->geocoder->nachOrt = ['82377' => Geocodierung::gefunden(47.75, 11.37)];
        $stelle = $this->baStelle('1', 'Beispiel GmbH', [['Penzberg', '82377']]);

        $ergebnis = $this->nachholung()->nachholen();

        self::assertEquals(new Ortsnachholergebnis(versucht: 1, mitKoordinaten: 1, ohneTreffer: 0, gescheitert: 0, verschoben: 0), $ergebnis);
        self::assertSame(['82377 Penzberg', '82377'], $this->geocoder->anfragen);
        self::assertSame([], $this->geocoder->weltweit);
        self::assertSame([[47.75, 11.37]], $this->koordinaten($stelle));
    }

    /** Bekommt ein Ort einer Stelle Koordinaten, zählt das als Änderung der Stelle (Ort ergänzt, § 3). */
    public function testEineStelleMitNachgeholtemOrtGehtZumSichten(): void
    {
        $this->geocoder->ergebnis = Geocodierung::gefunden(48.13, 11.57);
        $stelle = $this->baStelle('1', 'Beispiel GmbH', [['München', '80331']]);
        $ohneTreffer = $this->baStelle('2', 'Andere GmbH', [['Nirgendwo', null]]);
        $this->geocoder->nachOrt = ['Nirgendwo' => Geocodierung::keinTreffer()];

        $this->nachholung()->nachholen();

        $nachrichten = $this->asyncNachrichten(StellenSichten::class);
        self::assertCount(1, $nachrichten);
        self::assertSame([(int) $stelle->getId()], $nachrichten[0]->stellenIds);
        self::assertNull($nachrichten[0]->nurFuerJobsuchenden);
        self::assertSame([[null, null]], $this->koordinaten($ohneTreffer));
    }

    /** Ein Ort einer manuellen Anzeige wird in Deutschland gesucht; neu gesichtet wird nur für ihren Ersteller (E6). */
    public function testOrtEinerManuellenAnzeigeWirdNurFuerIhrenErstellerGesichtet(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->geocoder->ergebnis = Geocodierung::gefunden(47.75, 11.37);
        $stelle = $this->manuelleStelle($anna, 'Penzberg', '82377');

        $ergebnis = $this->nachholung()->nachholen();

        self::assertSame(1, $ergebnis->mitKoordinaten);
        self::assertSame(['82377 Penzberg'], $this->geocoder->anfragen);
        self::assertSame([], $this->geocoder->weltweit);
        $nachrichten = $this->asyncNachrichten(StellenSichten::class);
        self::assertCount(1, $nachrichten);
        self::assertSame([(int) $stelle->getId()], $nachrichten[0]->stellenIds);
        self::assertSame($anna->getId(), $nachrichten[0]->nurFuerJobsuchenden);
        $ort = $this->em()->find(StellenOrt::class, 1) ?? self::fail();
        self::assertSame([47.75, 11.37], [$ort->getLat(), $ort->getLon()]);
    }

    /**
     * Orte, die nur Arbeitnow-Anzeigen nennen, werden wie beim Arbeitnow-Abruf weltweit gesucht; nennt auch eine
     * BA-Anzeige der Stelle den Ort, in Deutschland.
     */
    public function testOrteDieNurArbeitnowAnzeigenNennenWerdenWeltweitGesucht(): void
    {
        $this->arbeitnowStelle('london-dev', 'Fern Ltd', 'London');
        // Eine Stelle aus beiden Quellen: Penzberg nennt die BA, Paris nur Arbeitnow.
        $this->baStelle('1', 'Beide GmbH', [['Penzberg', null]]);
        $this->arbeitnowStelle('beide-dev', 'Beide GmbH', 'Paris');

        $this->nachholung()->nachholen();

        self::assertEqualsCanonicalizing(['London', 'Paris'], $this->geocoder->weltweit);
        self::assertEqualsCanonicalizing(['London', 'Paris', 'Penzberg'], $this->geocoder->anfragen);
    }

    /**
     * Orte aus Mails sucht der Job in Deutschland nach; nennt die Mail nur „Deutschland“, ist der Ort unbekannt und
     * wird nie angefragt (#251), ebenso „Home Office“ (#293). Eine Anzeige aus einer Mail macht den Ort einer Arbeitnow-Stelle nicht zu einem Ort
     * in Deutschland, denn sie ist privat.
     */
    public function testOrteAusMailsInDeutschlandAberNieNurDeutschland(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->geocoder->ergebnis = Geocodierung::gefunden(48.14, 11.58);
        $this->stelleAusMail($anna, '1', 'Deutschland', 'Erste GmbH');
        // „Home Office“ aus einer Indeed-Mail ist ebenso kein Ort (#293)
        $this->stelleAusMail($anna, '4', 'Home Office', 'Vierte GmbH');
        $stelle = $this->stelleAusMail($anna, '2', '80339', 'Zweite GmbH');
        $this->arbeitnowStelle('london-dev', 'Fern Ltd', 'London');
        $this->stelleAusMail($anna, '3', 'Paris', 'Fern Ltd');

        $ergebnis = $this->nachholung()->nachholen();

        self::assertEqualsCanonicalizing(['80339', 'London', 'Paris'], $this->geocoder->anfragen);
        self::assertSame(['London'], $this->geocoder->weltweit);
        self::assertSame(3, $ergebnis->mitKoordinaten);
        $nachrichten = $this->asyncNachrichten(StellenSichten::class);
        $nurAnna = array_values(array_filter($nachrichten, static fn (StellenSichten $n): bool => null !== $n->nurFuerJobsuchenden));
        self::assertCount(1, $nurAnna);
        self::assertSame($anna->getId(), $nurAnna[0]->nurFuerJobsuchenden);
        self::assertContains((int) $stelle->getId(), $nurAnna[0]->stellenIds);
    }

    /** Findet Nominatim nichts (gecacht), wird der Ort beim nächsten Lauf nicht erneut angefragt. */
    public function testEinOrtOhneTrefferWirdBeimNaechstenLaufNichtErneutAngefragt(): void
    {
        $stelle = $this->baStelle('1', 'Beispiel GmbH', [['Nirgendwo', '99999']]);
        $erster = $this->nachholung()->nachholen();

        $zweiter = $this->nachholung()->nachholen();

        self::assertEquals(new Ortsnachholergebnis(versucht: 1, mitKoordinaten: 0, ohneTreffer: 1, gescheitert: 0, verschoben: 0), $erster);
        self::assertEquals(new Ortsnachholergebnis(versucht: 0, mitKoordinaten: 0, ohneTreffer: 0, gescheitert: 0, verschoben: 0), $zweiter);
        self::assertSame(['99999 Nirgendwo', '99999', 'Nirgendwo'], $this->geocoder->anfragen);
        self::assertSame([[null, null]], $this->koordinaten($stelle));
        self::assertSame([], $this->asyncNachrichten(StellenSichten::class));
    }

    /**
     * Damit die Last nicht mit jedem Ort ohne Treffer wächst, lädt der Lauf Anzeigen und BA-Rohdaten nur für Orte von
     * Stellen, die eine Arbeitnow- und eine Anzeige einer anderen Quelle haben (nur dort ist zu prüfen, ob allein
     * Arbeitnow den Ort nennt). Welche Quellen eine Stelle hat, kommt aus einer eigenen Abfrage.
     */
    public function testOrteVonStellenAusEinerQuelleLadenKeineAnzeigen(): void
    {
        $ba = $this->baStelle('1', 'Eins GmbH', [['Penzberg', null]]);
        $arbeitnow = $this->arbeitnowStelle('london-dev', 'Fern Ltd', 'London');
        $this->em()->clear();

        $this->nachholung()->nachholen();

        self::assertSame(['Penzberg', 'London'], $this->geocoder->anfragen);
        self::assertSame(['London'], $this->geocoder->weltweit);
        self::assertFalse($this->anzeigenGeladen($ba));
        self::assertFalse($this->anzeigenGeladen($arbeitnow));
    }

    /**
     * Beantwortet der Ortscache die Suche in Deutschland und weltweit ganz mit „kein Treffer“, liest der Lauf für einen
     * Ort einer Stelle aus BA und Arbeitnow die Anzeigen nicht erneut: Wo gesucht würde, ist dann gleich.
     */
    public function testEinOrtOhneTrefferInDeutschlandUndWeltweitLiestDieAnzeigenNichtErneut(): void
    {
        $stelle = $this->baStelle('1', 'Beide GmbH', [['Nirgendwo', null]]);
        self::assertSame($stelle, $this->arbeitnowStelle('beide-dev', 'Beide GmbH', 'Nirgendwo'));
        // Der Arbeitnow-Abruf hat den Ort schon weltweit gesucht, ohne Treffer.
        $ortscache = self::getContainer()->get(OrtscacheRepository::class);
        (new GecachterGeocoder($this->geocoder, $ortscache, self::getContainer()->get(ClockInterface::class)))->geocode('Nirgendwo', true);
        $this->em()->flush();
        $erster = $this->nachholung()->nachholen();
        $this->em()->clear();

        $zweiter = $this->nachholung()->nachholen();

        self::assertEquals(new Ortsnachholergebnis(versucht: 1, mitKoordinaten: 0, ohneTreffer: 1, gescheitert: 0, verschoben: 0), $erster);
        self::assertEquals(new Ortsnachholergebnis(versucht: 0, mitKoordinaten: 0, ohneTreffer: 0, gescheitert: 0, verschoben: 0), $zweiter);
        // Die BA nennt den Ort, gesucht wurde also in Deutschland.
        self::assertSame(['Nirgendwo', 'Nirgendwo'], $this->geocoder->anfragen);
        self::assertSame(['Nirgendwo'], $this->geocoder->weltweit);
        self::assertFalse($this->anzeigenGeladen($stelle));
    }

    /** Ein technisch gescheiterter Ort wird beim nächsten Lauf erneut versucht. */
    public function testEinTechnischGescheiterterOrtWirdBeimNaechstenLaufErneutVersucht(): void
    {
        $this->geocoder->ergebnis = Geocodierung::fehler();
        $stelle = $this->baStelle('1', 'Beispiel GmbH', [['Penzberg', '82377']]);
        $erster = $this->nachholung()->nachholen();
        $this->geocoder->ergebnis = Geocodierung::keinTreffer();
        $this->geocoder->nachOrt = ['Penzberg' => Geocodierung::gefunden(47.75, 11.37)];

        $zweiter = $this->nachholung()->nachholen();

        self::assertEquals(new Ortsnachholergebnis(versucht: 1, mitKoordinaten: 0, ohneTreffer: 0, gescheitert: 1, verschoben: 0), $erster);
        self::assertEquals(new Ortsnachholergebnis(versucht: 1, mitKoordinaten: 1, ohneTreffer: 0, gescheitert: 0, verschoben: 0), $zweiter);
        self::assertSame(['82377 Penzberg', '82377 Penzberg', '82377', 'Penzberg'], $this->geocoder->anfragen);
        self::assertSame([[47.75, 11.37]], $this->koordinaten($stelle));
    }

    /**
     * Je Lauf fragt der Job höchstens so viele Orte an wie das Limit; der Rest kommt beim nächsten Lauf. Derselbe Ort an
     * mehreren Stellen zählt einmal, und Orte, die der Ortscache schon beantwortet, zählen nicht.
     */
    public function testJeLaufHoechstensLimitOrte(): void
    {
        $this->geocoder->ergebnis = Geocodierung::gefunden(48.0, 11.0);
        $erste = $this->baStelle('1', 'Eins GmbH', [['Augsburg', null], ['Berlin', null]]);
        $zweite = $this->baStelle('2', 'Zwei GmbH', [['Augsburg', null], ['Dresden', null]]);

        $erster = $this->nachholung(limit: 2)->nachholen();
        $zweiter = $this->nachholung(limit: 2)->nachholen();

        self::assertEquals(new Ortsnachholergebnis(versucht: 2, mitKoordinaten: 2, ohneTreffer: 0, gescheitert: 0, verschoben: 1), $erster);
        self::assertEquals(new Ortsnachholergebnis(versucht: 1, mitKoordinaten: 1, ohneTreffer: 0, gescheitert: 0, verschoben: 0), $zweiter);
        self::assertSame(['Augsburg', 'Berlin', 'Dresden'], $this->geocoder->anfragen);
        self::assertSame([[48.0, 11.0], [48.0, 11.0]], $this->koordinaten($erste));
        self::assertSame([[48.0, 11.0], [48.0, 11.0]], $this->koordinaten($zweite));
    }

    public function testDasLimitLaesstSichBeimAufrufSetzen(): void
    {
        $this->baStelle('1', 'Eins GmbH', [['Augsburg', null], ['Berlin', null]]);

        $ergebnis = $this->nachholung(limit: 500)->nachholen(1);

        self::assertSame([1, 1], [$ergebnis->versucht, $ergebnis->verschoben]);
    }

    public function testOrteMitKoordinatenWerdenNichtAngefragt(): void
    {
        $this->baStelle('1', 'Beispiel GmbH', [['München', '80331', 48.13, 11.57]]);

        $ergebnis = $this->nachholung()->nachholen();

        self::assertSame([], $this->geocoder->anfragen);
        self::assertEquals(new Ortsnachholergebnis(versucht: 0, mitKoordinaten: 0, ohneTreffer: 0, gescheitert: 0, verschoben: 0), $ergebnis);
    }

    public function testDasLogZaehltVersuchteGefundeneUndOrteOhneTreffer(): void
    {
        $this->geocoder->nachOrt = ['Augsburg' => Geocodierung::gefunden(48.37, 10.89), 'Berlin' => Geocodierung::fehler()];
        $this->baStelle('1', 'Eins GmbH', [['Augsburg', null], ['Berlin', null], ['Nirgendwo', null], ['Dresden', null]]);

        $this->nachholung(limit: 3)->nachholen();

        self::assertSame(['Orte ohne Koordinaten nachgeholt: 3 versucht, 1 mit Koordinaten, 1 ohne Treffer, 1 technisch gescheitert, 1 auf den nächsten Lauf verschoben'], $this->log);
    }

    /**
     * Neu sichten nach den bestehenden Regeln (§ 4.5): Ein Treffer bei „Neu“, der nun außerhalb des Umkreises liegt,
     * ist kein Treffer mehr; ein Treffer ab „Interessant“ und ein manuell aufgenommener bleiben und erfüllen die
     * Suchprofile nicht mehr.
     */
    public function testNachDemNachholenGeltenDieRegelnFuersNeueSichten(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->wohnortSetzen($anna, 'Penzberg', 47.7529, 11.3766);
        $this->suchprofilAnlegen($anna, ['PHP']);
        $neu = $this->baStelle('1', 'Neu GmbH', [['Hamburg', '20095']]);
        $interessant = $this->baStelle('2', 'Interessant GmbH', [['Hamburg', '20095']]);
        $aufgenommen = $this->baStelle('3', 'Aufgenommen GmbH', [['Hamburg', '20095']]);
        $sichten = self::getContainer()->get(Sichten::class);
        $sichten->stellenSichten([(int) $neu->getId(), (int) $interessant->getId(), (int) $aufgenommen->getId()]);
        $sichtungen = $this->sichtungen($anna);
        self::assertTrue($sichtungen[(int) $neu->getId()]->istTreffer(), 'Ohne Koordinaten gilt die Stelle als im Umkreis.');
        $sichtungen[(int) $interessant->getId()]->standWechseln(Bewerbungsstand::Interessant, new \DateTimeImmutable(self::JETZT));
        $sichtungen[(int) $aufgenommen->getId()]->manuellAufnehmen(new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();
        $this->geocoder->ergebnis = Geocodierung::gefunden(53.55, 10.0);

        $this->nachholung()->nachholen();
        $this->sichtenVerarbeiten();

        $sichtungen = $this->sichtungen($anna);
        self::assertFalse($sichtungen[(int) $neu->getId()]->istTreffer());
        self::assertTrue($sichtungen[(int) $interessant->getId()]->istTreffer());
        self::assertFalse($sichtungen[(int) $interessant->getId()]->erfuelltSuchprofile());
        self::assertSame(Bewerbungsstand::Interessant, $sichtungen[(int) $interessant->getId()]->getBewerbungsstand());
        self::assertTrue($sichtungen[(int) $aufgenommen->getId()]->istTreffer());
        self::assertFalse($sichtungen[(int) $aufgenommen->getId()]->erfuelltSuchprofile());
    }

    /** Nach dem Ort einer manuellen Anzeige wird nur für ihren Ersteller gesichtet, nicht für andere (E6). */
    public function testNachDemOrtEinerManuellenAnzeigeSichtetNurIhrErsteller(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $bert = $this->jobsuchendenAnlegen('bert@example.org');
        foreach ([$anna, $bert] as $jobsuchender) {
            $this->wohnortSetzen($jobsuchender, 'Penzberg', 47.7529, 11.3766);
            $this->suchprofilAnlegen($jobsuchender, ['PHP']);
        }
        // Die Stelle hat auch eine BA-Anzeige, Bert sichtet sie also; der Ort der BA hat Koordinaten.
        $stelle = $this->baStelle('1', 'Beispiel GmbH', [['Penzberg', '82377', 47.75, 11.37]]);
        $this->manuelleStelle($anna, 'Hamburg', '20095', 'Beispiel GmbH');
        $this->geocoder->ergebnis = Geocodierung::gefunden(53.55, 10.0);

        $this->nachholung()->nachholen();
        $this->sichtenVerarbeiten();

        self::assertArrayHasKey((int) $stelle->getId(), $this->sichtungen($anna));
        self::assertSame([], $this->sichtungen($bert));
    }

    private function nachholung(int $limit = 500): Ortsnachholung
    {
        $container = self::getContainer();
        $ortscache = $container->get(OrtscacheRepository::class);
        $test = $this;
        $logger = new class($test) extends AbstractLogger {
            public function __construct(private readonly OrtsnachholungTest $test)
            {
            }

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $text = (string) $message;
                foreach ($context as $schluessel => $wert) {
                    if (\is_scalar($wert)) {
                        $text = str_replace('{'.$schluessel.'}', (string) $wert, $text);
                    }
                }
                $this->test->protokollieren($text);
            }
        };

        return new Ortsnachholung(
            $container->get(EntityManagerInterface::class),
            new Ortssuche(new GecachterGeocoder($this->geocoder, $ortscache, $container->get(ClockInterface::class))),
            $ortscache,
            $container->get(BaNormalisierung::class),
            $container->get(MessageBusInterface::class),
            $logger,
            $limit,
        );
    }

    public function protokollieren(string $text): void
    {
        $this->log[] = $text;
    }

    /**
     * @param list<array{0: string, 1: ?string, 2?: float, 3?: float}> $orte Label, PLZ und Koordinaten der BA
     */
    private function baStelle(string $nummer, string $firma, array $orte): Stelle
    {
        $lokationen = [];
        $normalisiert = [];
        foreach ($orte as $ort) {
            $lokation = ['adresse' => array_filter(['ort' => $ort[0], 'plz' => $ort[1]], static fn (?string $w): bool => null !== $w)];
            if (isset($ort[2], $ort[3])) {
                $lokation['breite'] = $ort[2];
                $lokation['laenge'] = $ort[3];
            }
            $lokationen[] = $lokation;
            $normalisiert[] = new NormalisierterOrt($ort[0], $ort[1], $ort[2] ?? null, $ort[3] ?? null);
        }
        $suche = ['referenznummer' => $nummer, 'firma' => $firma, 'stellenangebotsTitel' => 'PHP-Entwickler', 'stellenlokationen' => $lokationen];

        return $this->zuordnen(new NormalisierteAnzeige(
            quelle: 'ba',
            externeId: $nummer,
            firma: $firma,
            titel: 'PHP-Entwickler',
            orte: $normalisiert,
            rohdaten: ['suche' => $suche],
            beschreibung: 'PHP und Symfony',
        ));
    }

    private function arbeitnowStelle(string $slug, string $firma, string $ort): Stelle
    {
        return $this->zuordnen(new NormalisierteAnzeige(
            quelle: 'arbeitnow',
            externeId: $slug,
            firma: $firma,
            titel: 'PHP-Entwickler',
            orte: [new NormalisierterOrt($ort)],
            rohdaten: ['eintrag' => ['slug' => $slug, 'company_name' => $firma, 'title' => 'PHP-Entwickler', 'location' => $ort]],
            beschreibung: 'PHP und Symfony',
        ));
    }

    private function manuelleStelle(Jobsuchender $jobsuchender, string $ort, ?string $plz, string $firma = 'Eigene GmbH'): Stelle
    {
        return $this->zuordnen(new NormalisierteAnzeige(
            quelle: 'manuell',
            externeId: bin2hex(random_bytes(8)),
            firma: $firma,
            titel: 'PHP-Entwickler',
            orte: [new NormalisierterOrt($ort, $plz)],
            rohdaten: ['firma' => $firma, 'titel' => 'PHP-Entwickler', 'orte' => [$ort]],
            beschreibung: 'PHP und Symfony',
            hinzugefuegtVon: $jobsuchender,
        ));
    }

    private function stelleAusMail(Jobsuchender $empfaenger, string $id, string $ort, string $firma): Stelle
    {
        return $this->zuordnen(new NormalisierteAnzeige(
            quelle: 'linkedin',
            externeId: $empfaenger->getId().':'.$id,
            firma: $firma,
            titel: 'PHP-Entwickler',
            orte: [new NormalisierterOrt($ort)],
            rohdaten: ['titel' => 'PHP-Entwickler', 'firma' => $firma, 'ort' => $ort],
            hinzugefuegtVon: $empfaenger,
        ));
    }

    private function zuordnen(NormalisierteAnzeige $anzeige): Stelle
    {
        $stelle = self::getContainer()->get(Zuordnung::class)->zuordnen($anzeige)->stelle();
        $this->em()->flush();

        return $stelle;
    }

    /**
     * @param list<string> $keywords
     */
    private function suchprofilAnlegen(Jobsuchender $jobsuchender, array $keywords): void
    {
        $am = new \DateTimeImmutable(self::JETZT);
        $angaben = new SuchprofilAngaben();
        $angaben->name = implode(', ', $keywords);
        $angaben->keywords = $keywords;
        $angaben->umkreisKm = 40;
        $suchprofil = new Suchprofil($jobsuchender, $am);
        $suchprofil->aendern($angaben, $am);
        $this->em()->persist($suchprofil);
        $this->em()->flush();
    }

    private function sichtenVerarbeiten(): void
    {
        $handler = self::getContainer()->get(StellenSichtenMessageHandler::class);
        foreach ($this->asyncNachrichten(StellenSichten::class) as $nachricht) {
            $handler($nachricht);
        }
    }

    /**
     * @return array<int, Sichtung> nach Stellen-ID
     */
    private function sichtungen(Jobsuchender $jobsuchender): array
    {
        $this->em()->clear();
        $jobsuchender = $this->em()->find(Jobsuchender::class, $jobsuchender->getId()) ?? self::fail();
        $sichtungen = [];
        foreach (self::getContainer()->get(SichtungRepository::class)->findBy(['jobsuchender' => $jobsuchender]) as $sichtung) {
            $sichtungen[(int) $sichtung->getStelle()->getId()] = $sichtung;
        }

        return $sichtungen;
    }

    /**
     * Koordinaten der Orte der Stelle, die für alle gelten, frisch aus der Datenbank.
     *
     * @return list<array{?float, ?float}>
     */
    private function koordinaten(Stelle $stelle): array
    {
        $this->em()->clear();
        $stelle = $this->em()->find(Stelle::class, $stelle->getId()) ?? self::fail();

        return array_map(static fn (StellenOrt $o): array => [$o->getLat(), $o->getLon()], $stelle->getOrte());
    }

    /**
     * Ob der laufende EntityManager die Anzeigen der Stelle geladen hat (ohne sie dafür zu laden).
     */
    private function anzeigenGeladen(Stelle $stelle): bool
    {
        $geladen = $this->em()->getUnitOfWork()->tryGetById($stelle->getId(), Stelle::class);
        self::assertInstanceOf(Stelle::class, $geladen, 'Der Lauf hat die Stelle geladen.');
        $anzeigen = (new \ReflectionProperty(Stelle::class, 'anzeigen'))->getValue($geladen);
        self::assertInstanceOf(PersistentCollection::class, $anzeigen);

        return $anzeigen->isInitialized();
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
