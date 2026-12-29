<?php

declare(strict_types=1);

namespace App\Tests\Service\Zuordnung;

use App\Entity\Anzeige;
use App\Entity\Arbeitsmodell;
use App\Entity\Jobsuchender;
use App\Entity\Stelle;
use App\Repository\AnzeigeRepository;
use App\Repository\StelleRepository;
use App\Service\Bewerbungsadresse\Bewerbungsadressenablage;
use App\Service\Zuordnung\NormalisierteAnzeige;
use App\Service\Zuordnung\NormalisierterOrt;
use App\Service\Zuordnung\Zuordnung;
use App\Service\Zuordnung\ZuordnungsArt;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

final class ZuordnungTest extends KernelTestCase
{
    use JobsuchendeAnlegen;
    use TestzustandZuruecksetzen;

    private EntityManagerInterface $em;
    private MockClock $uhr;
    private Zuordnung $zuordnung;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->uhr = new MockClock(new \DateTimeImmutable('2026-11-25 08:00:00'));
        $this->zuordnung = new Zuordnung(
            $this->em,
            self::getContainer()->get(AnzeigeRepository::class),
            self::getContainer()->get(StelleRepository::class),
            $this->uhr,
            self::getContainer()->get(Bewerbungsadressenablage::class),
        );
    }

    public function testNeuerFingerprintLegtNeueStelleMitOrtenUndAllenAngabenAn(): void
    {
        $ergebnis = $this->zuordnung->zuordnen(self::anzeige(
            externeId: '10001-1004048536-S',
            orte: [
                new NormalisierterOrt('München', '81673', 48.132639, 11.615427),
                new NormalisierterOrt('Penzberg', null, null, null),
            ],
            beschreibung: 'Wir suchen …',
            branche: 'IT',
            arbeitsmodell: Arbeitsmodell::HomeofficeMoeglich,
            gehaltMin: 37440,
            gehaltMax: 41600,
            gehaltHochgerechnet: true,
            istVermittlerstelle: false,
        ));
        $this->em->clear();

        self::assertSame(ZuordnungsArt::NeueStelle, $ergebnis->art);
        $stelle = $this->einzigeStelle();
        self::assertSame('Muster GmbH', $stelle->getFirma());
        self::assertSame('PHP-Entwickler (m/w/d)', $stelle->getTitel());
        self::assertSame('Wir suchen …', $stelle->getBeschreibung());
        self::assertSame('IT', $stelle->getBranche());
        self::assertSame(Arbeitsmodell::HomeofficeMoeglich, $stelle->getArbeitsmodell());
        self::assertSame([37440, 41600, true], [$stelle->getGehaltMin(), $stelle->getGehaltMax(), $stelle->istGehaltHochgerechnet()]);
        self::assertFalse($stelle->istVermittlerstelle());
        self::assertEquals($this->uhr->now(), $stelle->getErstmalsGesehen());
        self::assertEquals($this->uhr->now(), $stelle->getZuletztGesehen());
        self::assertNull($stelle->getNichtMehrAusgeschriebenSeit());
        self::assertSame([['München', '81673', 48.132639, 11.615427], ['Penzberg', null, null, null]], self::orte($stelle));

        $anzeige = $this->einzigeAnzeige();
        self::assertSame($stelle->getId(), $anzeige->getStelle()->getId());
        self::assertSame('ba', $anzeige->getQuelle());
        self::assertSame('10001-1004048536-S', $anzeige->getExterneId());
        self::assertSame('https://example.org/anzeige/10001-1004048536-S', $anzeige->getUrl());
        self::assertSame(['suche' => ['refnr' => '10001-1004048536-S']], $anzeige->getRohdaten());
        self::assertEquals(new \DateTimeImmutable('2026-11-20 00:00:00'), $anzeige->getVeroeffentlichtAm());
        self::assertEquals($this->uhr->now(), $anzeige->getAbgerufenAm());
        self::assertEquals($this->uhr->now(), $anzeige->getZuletztGesehen());
        self::assertNull($anzeige->getVerschwundenSeit());
    }

    public function testDoppelteOrteInEinerAnzeigeWerdenNurEinmalAngelegt(): void
    {
        $this->zuordnung->zuordnen(self::anzeige(orte: [
            new NormalisierterOrt('München', '81673', 48.13, 11.61),
            new NormalisierterOrt(' münchen ', '81673', 48.13, 11.61),
        ]));
        $this->em->clear();

        self::assertSame([['München', '81673', 48.13, 11.61]], self::orte($this->einzigeStelle()));
    }

    public function testGleicheQuelleUndExterneIdAktualisiertDieBestehendeAnzeige(): void
    {
        $this->zuordnung->zuordnen(self::anzeige(
            externeId: 'A-1',
            orte: [new NormalisierterOrt('München', '81673', 48.13, 11.61)],
            rohdaten: ['suche' => ['titel' => 'alt'], 'details' => ['beschreibung' => 'lang']],
        ));
        $this->uhr->modify('+7 days');

        // Andere Schreibweise des Titels: Die Anzeige wird trotzdem über Quelle und externe ID erkannt
        $ergebnis = $this->zuordnung->zuordnen(self::anzeige(
            externeId: 'A-1',
            titel: 'PHP Developer',
            orte: [new NormalisierterOrt('München', '81673', 48.13, 11.61), new NormalisierterOrt('Augsburg', '86150', 48.37, 10.89)],
            url: 'https://example.org/neu',
            rohdaten: ['suche' => ['titel' => 'neu']],
            veroeffentlichtAm: new \DateTimeImmutable('2026-11-27 00:00:00'),
        ));
        $this->em->clear();

        self::assertSame(ZuordnungsArt::AnzeigeAktualisiert, $ergebnis->art);
        self::assertCount(1, $this->alleStellen());
        $stelle = $this->einzigeStelle();
        self::assertSame('PHP-Entwickler (m/w/d)', $stelle->getTitel());
        self::assertEquals($this->uhr->now(), $stelle->getZuletztGesehen());
        self::assertEquals(new \DateTimeImmutable('2026-11-25 08:00:00'), $stelle->getErstmalsGesehen());
        self::assertSame([['München', '81673', 48.13, 11.61], ['Augsburg', '86150', 48.37, 10.89]], self::orte($stelle));

        $anzeige = $this->einzigeAnzeige();
        self::assertEquals($this->uhr->now(), $anzeige->getZuletztGesehen());
        self::assertEquals(new \DateTimeImmutable('2026-11-25 08:00:00'), $anzeige->getAbgerufenAm());
        self::assertSame('https://example.org/neu', $anzeige->getUrl());
        self::assertEquals(new \DateTimeImmutable('2026-11-27 00:00:00'), $anzeige->getVeroeffentlichtAm());
        // Teile der Rohdaten, die die neue Antwort nicht enthält (z. B. die Details), bleiben erhalten
        self::assertSame(['suche' => ['titel' => 'neu'], 'details' => ['beschreibung' => 'lang']], $anzeige->getRohdaten());
    }

    public function testGleicheExterneIdAusAndererQuelleIstEineAndereAnzeige(): void
    {
        $this->zuordnung->zuordnen(self::anzeige(quelle: 'ba', externeId: 'X-1'));
        $ergebnis = $this->zuordnung->zuordnen(self::anzeige(quelle: 'arbeitnow', externeId: 'X-1'));
        $this->em->clear();

        self::assertSame(ZuordnungsArt::StelleZugeordnet, $ergebnis->art);
        self::assertCount(2, $this->alleAnzeigen());
        self::assertCount(1, $this->alleStellen());
    }

    public function testGleicherFingerprintInnerhalbVon90TagenWirdZugeordnetUndOrteWerdenErgaenzt(): void
    {
        $this->zuordnung->zuordnen(self::anzeige(
            quelle: 'ba',
            externeId: 'A-1',
            firma: 'Muster GmbH',
            titel: 'PHP-Entwickler (m/w/d)',
            orte: [new NormalisierterOrt('München', '81673', 48.13, 11.61)],
        ));
        $this->uhr->modify('+90 days');

        // Andere Quelle, Firma ohne Rechtsform, Titel ohne Zusatz: dieselbe Stelle
        $ergebnis = $this->zuordnung->zuordnen(self::anzeige(
            quelle: 'arbeitnow',
            externeId: 'muster-php-entwickler-123',
            firma: 'Muster',
            titel: 'PHP-Entwickler:in',
            orte: [
                new NormalisierterOrt('MÜNCHEN', null, null, null),
                new NormalisierterOrt('Berlin', '10115', 52.53, 13.38),
            ],
        ));
        $this->em->clear();

        self::assertSame(ZuordnungsArt::StelleZugeordnet, $ergebnis->art);
        $stelle = $this->einzigeStelle();
        self::assertSame('Muster GmbH', $stelle->getFirma());
        self::assertEquals($this->uhr->now(), $stelle->getZuletztGesehen());
        // „MÜNCHEN“ ohne PLZ ist derselbe Ort wie „München 81673“
        self::assertSame([['München', '81673', 48.13, 11.61], ['Berlin', '10115', 52.53, 13.38]], self::orte($stelle));
        self::assertCount(2, $stelle->getAnzeigen());
        self::assertSame(['ba', 'arbeitnow'], array_map(static fn (Anzeige $a): string => $a->getQuelle(), $stelle->getAnzeigen()));
    }

    public function testGleicherOrtMitAndererPlzIstEinEigenerOrt(): void
    {
        $this->zuordnung->zuordnen(self::anzeige(externeId: 'A-1', orte: [new NormalisierterOrt('Frankfurt', '60311', 50.11, 8.68)]));
        $this->zuordnung->zuordnen(self::anzeige(externeId: 'A-2', orte: [new NormalisierterOrt('Frankfurt', '15230', 52.34, 14.55)]));
        $this->em->clear();

        self::assertSame([['Frankfurt', '60311', 50.11, 8.68], ['Frankfurt', '15230', 52.34, 14.55]], self::orte($this->einzigeStelle()));
    }

    public function testGleicherFingerprintVorMehrAls90TagenGesehenLegtNeueStelleAn(): void
    {
        $this->zuordnung->zuordnen(self::anzeige(externeId: 'A-1'));
        $this->uhr->modify('+90 days +1 second');

        $ergebnis = $this->zuordnung->zuordnen(self::anzeige(externeId: 'A-2'));
        $this->em->clear();

        self::assertSame(ZuordnungsArt::NeueStelle, $ergebnis->art);
        $stellen = $this->alleStellen();
        self::assertCount(2, $stellen);
        self::assertSame($stellen[0]->getFingerprint(), $stellen[1]->getFingerprint());
        self::assertSame('A-2', $stellen[1]->getAnzeigen()[0]->getExterneId());
    }

    public function testBeiMehrerenStellenMitGleichemFingerprintGewinntDieZuletztGesehene(): void
    {
        $this->zuordnung->zuordnen(self::anzeige(externeId: 'A-1'));
        $this->uhr->modify('+100 days');
        $this->zuordnung->zuordnen(self::anzeige(externeId: 'A-2'));
        $this->uhr->modify('+1 day');

        $this->zuordnung->zuordnen(self::anzeige(externeId: 'A-3'));
        $this->em->clear();

        $stellen = $this->alleStellen();
        self::assertCount(2, $stellen);
        self::assertSame(['A-1'], self::externeIds($stellen[0]));
        self::assertSame(['A-2', 'A-3'], self::externeIds($stellen[1]));
    }

    public function testZuordnungZuNichtMehrAusgeschriebenerStelleEntferntDieMarkierung(): void
    {
        $this->zuordnung->zuordnen(self::anzeige(externeId: 'A-1'));
        $this->stelleNichtMehrAusgeschrieben();
        $this->uhr->modify('+10 days');

        $ergebnis = $this->zuordnung->zuordnen(self::anzeige(quelle: 'arbeitnow', externeId: 'B-1'));
        $this->em->clear();

        self::assertSame(ZuordnungsArt::StelleZugeordnet, $ergebnis->art);
        self::assertNull($this->einzigeStelle()->getNichtMehrAusgeschriebenSeit());
    }

    public function testWiederGefundeneVerschwundeneAnzeigeIstWiederAktivUndDieStelleAusgeschrieben(): void
    {
        $this->zuordnung->zuordnen(self::anzeige(externeId: 'A-1'));
        $this->stelleNichtMehrAusgeschrieben();
        $this->uhr->modify('+10 days');

        $ergebnis = $this->zuordnung->zuordnen(self::anzeige(externeId: 'A-1'));
        $this->em->clear();

        self::assertSame(ZuordnungsArt::AnzeigeAktualisiert, $ergebnis->art);
        self::assertNull($this->einzigeAnzeige()->getVerschwundenSeit());
        self::assertNull($this->einzigeStelle()->getNichtMehrAusgeschriebenSeit());
    }

    public function testUnbekannteAngabenDerStelleWerdenErgaenztBekannteBleiben(): void
    {
        $this->zuordnung->zuordnen(self::anzeige(
            externeId: 'A-1',
            beschreibung: 'Erste Beschreibung',
            gehaltMin: 50000,
            gehaltMax: 60000,
        ));

        $this->zuordnung->zuordnen(self::anzeige(
            quelle: 'arbeitnow',
            externeId: 'B-1',
            beschreibung: 'Zweite Beschreibung',
            branche: 'Software',
            arbeitsmodell: Arbeitsmodell::Remote,
            gehaltMin: 30000,
            gehaltMax: 30000,
            istVermittlerstelle: false,
        ));
        $this->em->clear();

        $stelle = $this->einzigeStelle();
        self::assertSame('Erste Beschreibung', $stelle->getBeschreibung());
        self::assertSame([50000, 60000], [$stelle->getGehaltMin(), $stelle->getGehaltMax()]);
        self::assertSame('Software', $stelle->getBranche());
        self::assertSame(Arbeitsmodell::Remote, $stelle->getArbeitsmodell());
        self::assertFalse($stelle->istVermittlerstelle());
    }

    public function testEineAnzeigeAlsVermittlerstelleMachtDieStelleZurVermittlerstelle(): void
    {
        $this->zuordnung->zuordnen(self::anzeige(externeId: 'A-1', istVermittlerstelle: false));
        $this->zuordnung->zuordnen(self::anzeige(quelle: 'arbeitnow', externeId: 'B-1', istVermittlerstelle: true));
        $this->zuordnung->zuordnen(self::anzeige(quelle: 'mail', externeId: 'C-1', istVermittlerstelle: false));
        $this->em->clear();

        self::assertTrue($this->einzigeStelle()->istVermittlerstelle());
    }

    public function testZuordnungIstUnabhaengigVonDerQuelle(): void
    {
        foreach (['ba', 'arbeitnow', 'mail-stepstone'] as $i => $quelle) {
            $ergebnis = $this->zuordnung->zuordnen(self::anzeige(quelle: $quelle, externeId: 'id-'.$i));
            self::assertSame(0 === $i ? ZuordnungsArt::NeueStelle : ZuordnungsArt::StelleZugeordnet, $ergebnis->art);
        }
        $this->em->clear();

        self::assertCount(3, $this->einzigeStelle()->getAnzeigen());
    }

    public function testNeueStelleUndZugeordneteAnzeigeAendernDieStelle(): void
    {
        $neu = $this->zuordnung->zuordnen(self::anzeige(externeId: 'A-1'));
        $zugeordnet = $this->zuordnung->zuordnen(self::anzeige(quelle: 'arbeitnow', externeId: 'B-1'));

        self::assertSame(ZuordnungsArt::NeueStelle, $neu->art);
        self::assertTrue($neu->stelleGeaendert);
        self::assertSame(ZuordnungsArt::StelleZugeordnet, $zugeordnet->art);
        self::assertTrue($zugeordnet->stelleGeaendert);
        self::assertSame($neu->stelle()->getId(), $zugeordnet->stelle()->getId());
    }

    public function testUnveraenderteAnzeigeAendertDieStelleNicht(): void
    {
        $anzeige = self::anzeige(
            externeId: 'A-1',
            orte: [new NormalisierterOrt('München', '81673', 48.13, 11.61)],
            beschreibung: 'Wir suchen …',
            branche: 'IT',
            arbeitsmodell: Arbeitsmodell::HomeofficeMoeglich,
            gehaltMin: 50000,
            gehaltMax: 60000,
            istVermittlerstelle: false,
        );
        $this->zuordnung->zuordnen($anzeige);
        $this->uhr->modify('+1 day');

        $ergebnis = $this->zuordnung->zuordnen($anzeige);

        self::assertSame(ZuordnungsArt::AnzeigeAktualisiert, $ergebnis->art);
        self::assertFalse($ergebnis->stelleGeaendert);
    }

    public function testBekannteAnzeigeOhneNeueAngabenAendertDieStelleNicht(): void
    {
        // Wie bei der BA: Bekannte Anzeigen kommen nur aus der Suche, ohne Beschreibung und Vermittler-Flags.
        // Fehlende Angaben überschreiben die bekannten nicht, also ändert sich nichts.
        $this->zuordnung->zuordnen(self::anzeige(externeId: 'A-1', beschreibung: 'Wir suchen …', istVermittlerstelle: true));

        $ergebnis = $this->zuordnung->zuordnen(self::anzeige(externeId: 'A-1'));

        self::assertFalse($ergebnis->stelleGeaendert);
    }

    public function testErgaenzterOrtAendertDieStelle(): void
    {
        $this->zuordnung->zuordnen(self::anzeige(externeId: 'A-1', orte: [new NormalisierterOrt('München', '81673', 48.13, 11.61)]));

        $gleicherOrt = $this->zuordnung->zuordnen(self::anzeige(externeId: 'A-1', orte: [new NormalisierterOrt(' münchen ', '81673', 48.13, 11.61)]));
        $neuerOrt = $this->zuordnung->zuordnen(self::anzeige(externeId: 'A-1', orte: [new NormalisierterOrt('Augsburg', '86150', 48.37, 10.89)]));

        self::assertFalse($gleicherOrt->stelleGeaendert);
        self::assertTrue($neuerOrt->stelleGeaendert);
    }

    /**
     * @return iterable<string, array{NormalisierteAnzeige}>
     */
    public static function ergaenzteAngaben(): iterable
    {
        yield 'Beschreibung' => [self::anzeige(externeId: 'A-1', beschreibung: 'Wir suchen …')];
        yield 'Branche' => [self::anzeige(externeId: 'A-1', branche: 'IT')];
        yield 'Arbeitsmodell' => [self::anzeige(externeId: 'A-1', arbeitsmodell: Arbeitsmodell::Remote)];
        yield 'Gehalt' => [self::anzeige(externeId: 'A-1', gehaltMin: 50000, gehaltMax: 60000)];
        yield 'Vermittlerstelle: nein' => [self::anzeige(externeId: 'A-1', istVermittlerstelle: false)];
        yield 'Vermittlerstelle: ja' => [self::anzeige(externeId: 'A-1', istVermittlerstelle: true)];
    }

    #[DataProvider('ergaenzteAngaben')]
    public function testErgaenzteAngabeAendertDieStelle(NormalisierteAnzeige $anzeige): void
    {
        $this->zuordnung->zuordnen(self::anzeige(externeId: 'A-1'));

        $ergebnis = $this->zuordnung->zuordnen($anzeige);

        self::assertSame(ZuordnungsArt::AnzeigeAktualisiert, $ergebnis->art);
        self::assertTrue($ergebnis->stelleGeaendert);
    }

    public function testVermittlerstelleJaUeberNeinAendertDieStelle(): void
    {
        $this->zuordnung->zuordnen(self::anzeige(externeId: 'A-1', istVermittlerstelle: false));

        $nein = $this->zuordnung->zuordnen(self::anzeige(externeId: 'A-1', istVermittlerstelle: false));
        $ja = $this->zuordnung->zuordnen(self::anzeige(externeId: 'A-1', istVermittlerstelle: true));

        self::assertFalse($nein->stelleGeaendert);
        self::assertTrue($ja->stelleGeaendert);
    }

    public function testWiederAusgeschriebeneStelleIstGeaendert(): void
    {
        $this->zuordnung->zuordnen(self::anzeige(externeId: 'A-1'));
        $this->stelleNichtMehrAusgeschrieben();
        $this->uhr->modify('+10 days');

        $ergebnis = $this->zuordnung->zuordnen(self::anzeige(externeId: 'A-1'));

        self::assertSame(ZuordnungsArt::AnzeigeAktualisiert, $ergebnis->art);
        self::assertTrue($ergebnis->stelleGeaendert);
    }

    /**
     * @param list<NormalisierterOrt> $orte
     * @param array<mixed>            $rohdaten
     */
    private static function anzeige(
        string $quelle = 'ba',
        string $externeId = '10001-1004048536-S',
        string $firma = 'Muster GmbH',
        string $titel = 'PHP-Entwickler (m/w/d)',
        array $orte = [],
        ?string $url = null,
        ?array $rohdaten = null,
        ?\DateTimeImmutable $veroeffentlichtAm = null,
        ?string $beschreibung = null,
        ?string $branche = null,
        Arbeitsmodell $arbeitsmodell = Arbeitsmodell::Unbekannt,
        ?int $gehaltMin = null,
        ?int $gehaltMax = null,
        bool $gehaltHochgerechnet = false,
        ?bool $istVermittlerstelle = null,
    ): NormalisierteAnzeige {
        return new NormalisierteAnzeige(
            quelle: $quelle,
            externeId: $externeId,
            firma: $firma,
            titel: $titel,
            orte: $orte,
            url: $url ?? 'https://example.org/anzeige/'.$externeId,
            rohdaten: $rohdaten ?? ['suche' => ['refnr' => $externeId]],
            veroeffentlichtAm: $veroeffentlichtAm ?? new \DateTimeImmutable('2026-11-20 00:00:00'),
            beschreibung: $beschreibung,
            branche: $branche,
            arbeitsmodell: $arbeitsmodell,
            gehaltMin: $gehaltMin,
            gehaltMax: $gehaltMax,
            gehaltHochgerechnet: $gehaltHochgerechnet,
            istVermittlerstelle: $istVermittlerstelle,
        );
    }

    /**
     * Der verschlüsselte Originallink einer Anzeige aus einer Mail (#252) wird mit der Anzeige geschrieben, im selben
     * `flush`: Eine Anzeige ohne ihren Link kann nicht stehen bleiben.
     */
    public function testDerOriginallinkWirdMitDerNeuenAnzeigeImSelbenFlushGeschrieben(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $beobachter = new class {
            /** @var list<?string> Originallinks der Anzeigen, die ein flush neu einfügt */
            public array $geschrieben = [];

            public function onFlush(OnFlushEventArgs $args): void
            {
                foreach ($args->getObjectManager()->getUnitOfWork()->getScheduledEntityInsertions() as $entitaet) {
                    if ($entitaet instanceof Anzeige) {
                        $this->geschrieben[] = $entitaet->getOriginalLink();
                    }
                }
            }
        };
        $this->em->getEventManager()->addEventListener(Events::onFlush, $beobachter);

        $ergebnis = $this->zuordnung->zuordnen(new NormalisierteAnzeige(
            quelle: Anzeige::QUELLE_STEPSTONE,
            externeId: $anna->getId().':x',
            firma: 'Muster GmbH',
            titel: 'PHP-Entwickler (m/w/d)',
            hinzugefuegtVon: $anna,
            originalLinkVerschluesselt: 'verschluesselt-1',
        ));

        self::assertSame(['verschluesselt-1'], $beobachter->geschrieben);
        self::assertSame('verschluesselt-1', $ergebnis->anzeige->getOriginalLink());
    }

    public function testEineSpaetereMailErsetztDenOriginallink(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        foreach (['verschluesselt-1', 'verschluesselt-2'] as $link) {
            $this->zuordnung->zuordnen(new NormalisierteAnzeige(
                quelle: Anzeige::QUELLE_STEPSTONE,
                externeId: $anna->getId().':x',
                firma: 'Muster GmbH',
                titel: 'PHP-Entwickler (m/w/d)',
                hinzugefuegtVon: $anna,
                originalLinkVerschluesselt: $link,
            ));
        }
        $this->em->clear();

        self::assertSame('verschluesselt-2', $this->einzigeAnzeige()->getOriginalLink());
    }

    /**
     * Erkannte Bewerbungsadressen an der Anzeige (#299, Entscheidung des PO vom 29.12.2026): Eine öffentliche Anzeige
     * bekommt sie aus ihrem Text; eine bekannte BA-Anzeige ohne neue Details behält sie, ein neuer Text bestimmt sie neu.
     */
    public function testOeffentlicheAnzeigeSpeichertDieBewerbungsadressenIhresTexts(): void
    {
        $text = 'Bitte senden Sie Ihre Bewerbung an jobs@example.com.';
        $this->zuordnung->zuordnen(self::anzeige(beschreibung: $text));
        $this->em->clear();
        $gespeichert = $this->einzigeAnzeige()->getBewerbungsadressen();
        self::assertNotNull($gespeichert);
        self::assertStringNotContainsString('jobs@example.com', $gespeichert);
        self::assertSame('jobs@example.com', $this->ablage()->lesen($gespeichert, $text)?->bewerbungsadresse()?->adresse);

        $this->zuordnung->zuordnen(self::anzeige());
        $this->em->clear();
        self::assertSame($gespeichert, $this->einzigeAnzeige()->getBewerbungsadressen());

        $neu = 'Bewerbungen bitte an karriere@example.com.';
        $this->zuordnung->zuordnen(self::anzeige(beschreibung: $neu));
        $this->em->clear();
        self::assertSame('karriere@example.com', $this->ablage()->lesen((string) $this->einzigeAnzeige()->getBewerbungsadressen(), $neu)?->bewerbungsadresse()?->adresse);
    }

    /**
     * Eine private Anzeige liefert ihren Text jedes Mal: Ohne Text sind danach keine Bewerbungsadressen gespeichert.
     */
    public function testPrivateAnzeigeOhneTextVerliertDieBewerbungsadressen(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $text = 'Bewerbung bitte an anna-firma@example.com';
        foreach ([$text, null] as $beschreibung) {
            $this->zuordnung->zuordnen(new NormalisierteAnzeige(
                quelle: Anzeige::QUELLE_MANUELL,
                externeId: $anna->getId().':m',
                firma: 'Muster GmbH',
                titel: 'PHP-Entwickler (m/w/d)',
                beschreibung: $beschreibung,
                hinzugefuegtVon: $anna,
            ));
            $this->em->clear();
            $gespeichert = $this->einzigeAnzeige()->getBewerbungsadressen();
            if (null !== $beschreibung) {
                self::assertSame('anna-firma@example.com', $this->ablage()->lesen((string) $gespeichert, $beschreibung)?->bewerbungsadresse()?->adresse);
            } else {
                self::assertNull($gespeichert);
            }
            $anna = $this->em->find(Jobsuchender::class, $anna->getId()) ?? throw new \LogicException();
        }
    }

    private function ablage(): Bewerbungsadressenablage
    {
        return self::getContainer()->get(Bewerbungsadressenablage::class);
    }

    private function stelleNichtMehrAusgeschrieben(): void
    {
        $anzeige = $this->einzigeAnzeige();
        $anzeige->alsVerschwundenMarkieren($this->uhr->now());
        $anzeige->getStelle()->alsNichtMehrAusgeschriebenMarkieren($this->uhr->now());
        $this->em->flush();
        self::assertNotNull($anzeige->getStelle()->getNichtMehrAusgeschriebenSeit());
    }

    /**
     * @return list<array{string, ?string, ?float, ?float}>
     */
    private static function orte(Stelle $stelle): array
    {
        $orte = [];
        foreach ($stelle->getOrte() as $ort) {
            $orte[] = [$ort->getLabel(), $ort->getPlz(), $ort->getLat(), $ort->getLon()];
        }

        return $orte;
    }

    /**
     * @return list<string>
     */
    private static function externeIds(Stelle $stelle): array
    {
        return array_map(static fn (Anzeige $a): string => $a->getExterneId(), $stelle->getAnzeigen());
    }

    /**
     * @return list<Stelle>
     */
    private function alleStellen(): array
    {
        return self::getContainer()->get(StelleRepository::class)->findBy([], ['id' => 'ASC']);
    }

    /**
     * @return list<Anzeige>
     */
    private function alleAnzeigen(): array
    {
        return self::getContainer()->get(AnzeigeRepository::class)->findBy([], ['id' => 'ASC']);
    }

    private function einzigeStelle(): Stelle
    {
        $stellen = $this->alleStellen();
        self::assertCount(1, $stellen);

        return $stellen[0];
    }

    private function einzigeAnzeige(): Anzeige
    {
        $anzeigen = $this->alleAnzeigen();
        self::assertCount(1, $anzeigen);

        return $anzeigen[0];
    }
}
