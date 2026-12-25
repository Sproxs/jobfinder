<?php

declare(strict_types=1);

namespace App\Tests\Service\Zuordnung;

use App\Entity\Anschreiben;
use App\Entity\Ansprechpartner;
use App\Entity\Anzeige;
use App\Entity\Arbeitsmodell;
use App\Entity\Bewerbungsstand;
use App\Entity\Jobsuchender;
use App\Entity\Mappe;
use App\Entity\MappeFormat;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Entity\Termin;
use App\Entity\TerminArt;
use App\Message\NachTrennenSichten;
use App\Repository\AnzeigeRepository;
use App\Repository\StelleRepository;
use App\Service\Ba\BaAnzeigeNeuLesen;
use App\Service\Ba\BaNormalisierung;
use App\Service\Sichtung\Sichtungsergebnis;
use App\Service\Termin\TerminAngaben;
use App\Service\Zuordnung\NormalisierteAnzeige;
use App\Service\Zuordnung\NormalisierterOrt;
use App\Service\Zuordnung\Trennen;
use App\Service\Zuordnung\TrennenNichtMoeglich;
use App\Service\Zuordnung\Zuordnung;
use App\Service\Zuordnung\ZuordnungsArt;
use App\Tests\AsyncNachrichten;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Ein Admin trennt eine Anzeige von ihrer Stelle (Konzept § 4.4 Punkt 3, #233): Die Anzeige bekommt eine eigene
 * Stelle, die alte verliert, was nur aus ihr kam; bestehende Treffer bleiben an der alten Stelle.
 */
final class TrennenTest extends KernelTestCase
{
    use AsyncNachrichten;
    use ClockSensitiveTrait;
    use JobsuchendeAnlegen;
    use TestzustandZuruecksetzen;

    private const string FIRMA = 'Muster GmbH';
    private const string TITEL = 'PHP-Entwickler (m/w/d)';

    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        self::mockTime(new \DateTimeImmutable('2026-12-01 08:00:00'));
    }

    public function testDieAnzeigeBekommtEineNeueStelleUndDieAlteVerliertWasNurAusIhrKam(): void
    {
        $admin = $this->jobsuchendenAnlegen('admin@example.org', istAdmin: true);
        $this->baZuordnen('A-1', ort: ['München', '81673', 48.13, 11.61], details: ['istArbeitnehmerUeberlassung' => false, 'istPrivateArbeitsvermittlung' => false]);
        self::mockTime(new \DateTimeImmutable('2026-12-05 08:00:00'));
        $b = $this->baZuordnen('A-2', ort: ['Augsburg', '86150', 48.37, 10.89], homeoffice: true, details: [
            'stellenangebotsBeschreibung' => 'Symfony und Vermittlung',
            'istArbeitnehmerUeberlassung' => true,
            'artDerVerguetung' => 'FESTGEHALT',
            'verguetungsangabe' => 'JAHRESGEHALT',
            'festgehalt' => 60000,
        ]);
        $alteId = $b->getStelle()->getId();
        self::assertSame(['München', 'Augsburg'], self::orte($b->getStelle()));
        self::mockTime(new \DateTimeImmutable('2026-12-06 10:00:00'));

        $neu = $this->trennen($b, $admin);
        $this->em->clear();

        $alt = $this->stelle($alteId);
        $neu = $this->stelle($neu->getId());
        self::assertNotSame($alt->getId(), $neu->getId());

        // Neue Stelle: Firma, Titel, Orte und Angaben aus der Anzeige
        self::assertSame([self::FIRMA, self::TITEL], [$neu->getFirma(), $neu->getTitel()]);
        self::assertSame($alt->getFingerprint(), $neu->getFingerprint());
        self::assertSame(['Augsburg'], self::orte($neu));
        self::assertSame('Symfony und Vermittlung', $neu->getBeschreibung());
        self::assertSame(Arbeitsmodell::HomeofficeMoeglich, $neu->getArbeitsmodell());
        self::assertSame([60000, 60000], [$neu->getGehaltMin(), $neu->getGehaltMax()]);
        self::assertTrue($neu->istVermittlerstelle());
        self::assertEquals(new \DateTimeImmutable('2026-12-05 08:00:00'), $neu->getErstmalsGesehen());
        self::assertEquals(new \DateTimeImmutable('2026-12-05 08:00:00'), $neu->getZuletztGesehen());
        self::assertNull($neu->getNichtMehrAusgeschriebenSeit());
        self::assertSame(['A-2'], self::externeIds($neu));

        $anzeige = $this->anzeige('A-2');
        self::assertTrue($anzeige->istGetrennt());
        self::assertSame($neu->getId(), $anzeige->getStelle()->getId());

        // Alte Stelle: Firma und Titel bleiben, alles nur aus der Anzeige ist weg
        self::assertSame([self::FIRMA, self::TITEL], [$alt->getFirma(), $alt->getTitel()]);
        self::assertSame(['A-1'], self::externeIds($alt));
        self::assertSame(['München'], self::orte($alt));
        self::assertNull($alt->getBeschreibung());
        self::assertSame(Arbeitsmodell::Unbekannt, $alt->getArbeitsmodell());
        self::assertSame([null, null], [$alt->getGehaltMin(), $alt->getGehaltMax()]);
        self::assertFalse($alt->istVermittlerstelle());
        self::assertEquals(new \DateTimeImmutable('2026-12-01 08:00:00'), $alt->getZuletztGesehen());
        self::assertNull($alt->getNichtMehrAusgeschriebenSeit());
        self::assertFalse($this->anzeige('A-1')->istGetrennt());

        self::assertEquals(
            [new NachTrennenSichten((int) $alteId, (int) $neu->getId())],
            $this->asyncNachrichten(NachTrennenSichten::class),
        );
    }

    public function testAngabenBeiderAnzeigenBleibenAnDerAltenStelle(): void
    {
        $admin = $this->jobsuchendenAnlegen('admin@example.org', istAdmin: true);
        $this->baZuordnen('A-1', ort: ['München', '81673', 48.13, 11.61], homeoffice: true, details: ['stellenangebotsBeschreibung' => 'Erste']);
        $b = $this->baZuordnen('A-2', ort: ['München', '81673', 48.13, 11.61], homeoffice: true, details: ['stellenangebotsBeschreibung' => 'Zweite']);
        $alteId = $b->getStelle()->getId();

        $neu = $this->trennen($b, $admin);
        $this->em->clear();

        $alt = $this->stelle($alteId);
        self::assertSame(['München'], self::orte($alt));
        self::assertSame('Erste', $alt->getBeschreibung());
        self::assertSame(Arbeitsmodell::HomeofficeMoeglich, $alt->getArbeitsmodell());
        self::assertSame('Zweite', $this->stelle($neu->getId())->getBeschreibung());
    }

    /**
     * Mängelliste M1: Was nicht aus der abgetrennten Anzeige kam, bleibt samt `beschreibung_seit`; sonst sähe Bob nach
     * dem Trennen einer fremden Anzeige plötzlich die Beschreibung der Stelle statt seiner eigenen (§ 4.4).
     */
    public function testAngabenAndererAnzeigenBleibenSamtBeschreibungSeit(): void
    {
        $admin = $this->jobsuchendenAnlegen('admin@example.org', istAdmin: true);
        $bob = $this->jobsuchendenAnlegen('bob@example.org');
        $this->baZuordnen('A-1', ort: ['München', '81673', 48.13, 11.61]);
        self::mockTime(new \DateTimeImmutable('2026-12-02 08:00:00'));
        $this->manuellZuordnen($bob, 'm-bob', 'Ulm', 'Bobs Beschreibung');
        // Erst nach Bobs Anzeige liefert A-1 eine Beschreibung und ein Gehalt
        self::mockTime(new \DateTimeImmutable('2026-12-03 08:00:00'));
        $a = $this->baZuordnen('A-1', ort: ['München', '81673', 48.13, 11.61], details: [
            'stellenangebotsBeschreibung' => 'BA-Text',
            'artDerVerguetung' => 'FESTGEHALT',
            'verguetungsangabe' => 'JAHRESGEHALT',
            'festgehalt' => 50000,
        ]);
        $alteId = $a->getStelle()->getId();
        self::mockTime(new \DateTimeImmutable('2026-12-04 08:00:00'));
        $b = $this->baZuordnen('A-2', ort: ['Augsburg', '86150', 48.37, 10.89], homeoffice: true, details: [
            'stellenangebotsBeschreibung' => 'Zweiter Text',
            'artDerVerguetung' => 'FESTGEHALT',
            'verguetungsangabe' => 'JAHRESGEHALT',
            'festgehalt' => 70000,
        ]);
        self::assertSame('Bobs Beschreibung', $b->getStelle()->fuer($bob)->getBeschreibung());
        self::mockTime(new \DateTimeImmutable('2026-12-06 10:00:00'));

        $this->trennen($b, $admin);
        $this->em->clear();

        $alt = $this->stelle($alteId);
        $bob = $this->em->find(Jobsuchender::class, $bob->getId());
        self::assertInstanceOf(Jobsuchender::class, $bob);
        self::assertSame('BA-Text', $alt->getBeschreibung());
        self::assertEquals(new \DateTimeImmutable('2026-12-03 08:00:00'), $alt->getBeschreibungSeit());
        self::assertSame([50000, 50000], [$alt->getGehaltMin(), $alt->getGehaltMax()]);
        self::assertSame(['München'], self::orte($alt));
        self::assertSame(Arbeitsmodell::Unbekannt, $alt->getArbeitsmodell());
        self::assertSame('Bobs Beschreibung', $alt->fuer($bob)->getBeschreibung());
    }

    /**
     * Liefert keine verbliebene Anzeige die Beschreibung der Stelle, bekommt die Stelle die der ersten verbliebenen
     * Anzeige, die eine hat (§ 4.4: unbekannte Angaben füllen). `beschreibung_seit` ist das Trennen, denn seitdem hat
     * die Stelle diese Beschreibung.
     */
    public function testAngabenNurAusDerAbgetrenntenAnzeigeKommenAusDenVerbliebenen(): void
    {
        $admin = $this->jobsuchendenAnlegen('admin@example.org', istAdmin: true);
        $a = $this->baZuordnen('A-1', ort: ['München', '81673', 48.13, 11.61], details: ['stellenangebotsBeschreibung' => 'Erste']);
        $alteId = $a->getStelle()->getId();
        self::mockTime(new \DateTimeImmutable('2026-12-03 08:00:00'));
        $this->baZuordnen('A-2', ort: ['München', '81673', 48.13, 11.61], details: ['stellenangebotsBeschreibung' => 'Zweite']);
        self::mockTime(new \DateTimeImmutable('2026-12-04 08:00:00'));
        $this->baZuordnen('A-3', ort: ['Augsburg', '86150', 48.37, 10.89], details: ['stellenangebotsBeschreibung' => 'Dritte']);
        self::mockTime(new \DateTimeImmutable('2026-12-06 10:00:00'));

        $this->trennen($this->anzeige('A-1'), $admin);
        $this->em->clear();

        $alt = $this->stelle($alteId);
        self::assertSame('Zweite', $alt->getBeschreibung());
        self::assertEquals(new \DateTimeImmutable('2026-12-06 10:00:00'), $alt->getBeschreibungSeit());
        // München liefert auch A-2: Der Ort bleibt
        self::assertSame(['München', 'Augsburg'], self::orte($alt));
    }

    /**
     * Mängelliste zu `a12ab1b`, Mangel 1: Die alte Stelle berechnet Orte und unbekannte Angaben aus ihren verbliebenen
     * Anzeigen neu (Entscheidung 8 des PO). Was keine verbliebene Anzeige liefert, verschwindet, auch wenn die
     * abgetrennte Anzeige es inzwischen selbst nicht mehr liefert.
     */
    public function testAngabenDieKeineVerbliebeneAnzeigeLiefertVerschwindenAuchNachEinerAenderung(): void
    {
        $admin = $this->jobsuchendenAnlegen('admin@example.org', istAdmin: true);
        $b = $this->baZuordnen('A-2', ort: ['Augsburg', '86150', 48.37, 10.89], homeoffice: true, details: [
            'stellenangebotsBeschreibung' => 'Alter Text',
            'istArbeitnehmerUeberlassung' => true,
            'artDerVerguetung' => 'FESTGEHALT',
            'verguetungsangabe' => 'JAHRESGEHALT',
            'festgehalt' => 60000,
        ]);
        $alteId = $b->getStelle()->getId();
        self::mockTime(new \DateTimeImmutable('2026-12-02 08:00:00'));
        $this->baZuordnen('A-1', ort: ['München', '81673', 48.13, 11.61], details: ['istArbeitnehmerUeberlassung' => false, 'istPrivateArbeitsvermittlung' => false]);
        // Ein späterer Lauf liefert A-2 ohne all das; die Stelle behält ihre bekannten Angaben (§ 4.4)
        self::mockTime(new \DateTimeImmutable('2026-12-03 08:00:00'));
        $this->baZuordnen('A-2', ort: ['Ulm', '89073', 48.4, 9.99], details: ['stellenangebotsBeschreibung' => 'Neuer Text', 'istArbeitnehmerUeberlassung' => false, 'istPrivateArbeitsvermittlung' => false]);
        $vorher = $this->stelle($alteId);
        self::assertSame(Arbeitsmodell::HomeofficeMoeglich, $vorher->getArbeitsmodell());
        self::assertSame('Alter Text', $vorher->getBeschreibung());
        self::assertSame([60000, 60000], [$vorher->getGehaltMin(), $vorher->getGehaltMax()]);
        self::assertTrue($vorher->istVermittlerstelle());
        self::assertSame(['Augsburg', 'München', 'Ulm'], self::orte($vorher));
        self::mockTime(new \DateTimeImmutable('2026-12-06 10:00:00'));

        $this->trennen($this->anzeige('A-2'), $admin);
        $this->em->clear();

        $alt = $this->stelle($alteId);
        self::assertSame(['A-1'], self::externeIds($alt));
        self::assertSame(['München'], self::orte($alt));
        self::assertNull($alt->getBeschreibung());
        self::assertSame(Arbeitsmodell::Unbekannt, $alt->getArbeitsmodell());
        self::assertSame([null, null], [$alt->getGehaltMin(), $alt->getGehaltMax()]);
        self::assertFalse($alt->istVermittlerstelle());
    }

    public function testOhneAktiveAnzeigeIstDieAlteStelleNichtMehrAusgeschrieben(): void
    {
        $admin = $this->jobsuchendenAnlegen('admin@example.org', istAdmin: true);
        $a = $this->baZuordnen('A-1');
        $b = $this->baZuordnen('A-2');
        $a->alsVerschwundenMarkieren(new \DateTimeImmutable('2026-12-02 08:00:00'));
        $this->em->flush();
        $alteId = $b->getStelle()->getId();
        self::mockTime(new \DateTimeImmutable('2026-12-03 08:00:00'));

        $this->trennen($b, $admin);
        $this->em->clear();

        self::assertEquals(new \DateTimeImmutable('2026-12-03 08:00:00'), $this->stelle($alteId)->getNichtMehrAusgeschriebenSeit());
    }

    public function testEineVerschwundeneAnzeigeErgibtEineNichtMehrAusgeschriebeneStelle(): void
    {
        $admin = $this->jobsuchendenAnlegen('admin@example.org', istAdmin: true);
        $this->baZuordnen('A-1');
        $b = $this->baZuordnen('A-2');
        $b->alsVerschwundenMarkieren(new \DateTimeImmutable('2026-12-02 08:00:00'));
        $this->em->flush();
        $alteId = $b->getStelle()->getId();

        $neu = $this->trennen($b, $admin);
        $this->em->clear();

        self::assertEquals(new \DateTimeImmutable('2026-12-02 08:00:00'), $this->stelle($neu->getId())->getNichtMehrAusgeschriebenSeit());
        self::assertNull($this->stelle($alteId)->getNichtMehrAusgeschriebenSeit());
    }

    public function testTrefferBleibenAnDerAltenStelleUndIhreBewertungGiltAlsVeraltet(): void
    {
        $admin = $this->jobsuchendenAnlegen('admin@example.org', istAdmin: true);
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->baZuordnen('A-1');
        $b = $this->baZuordnen('A-2');
        $alt = $b->getStelle();
        $treffer = $this->trefferAnlegen($anna, $alt, Bewerbungsstand::Beworben);
        $sichtung = $this->sichtungAnlegen($admin, $alt);
        self::mockTime(new \DateTimeImmutable('2026-12-06 10:00:00'));

        $this->trennen($b, $admin);
        $this->em->clear();

        $treffer = $this->sichtung($treffer->getId());
        self::assertSame($alt->getId(), $treffer->getStelle()->getId());
        self::assertTrue($treffer->istTreffer());
        self::assertSame(Bewerbungsstand::Beworben, $treffer->getBewerbungsstand());
        self::assertEquals(new \DateTimeImmutable('2026-12-06 10:00:00'), $treffer->getStelleGetrenntAm());
        self::assertTrue($treffer->istBewertungVeraltet(new \DateTimeImmutable('2026-12-06 09:59:59')));
        self::assertFalse($treffer->istBewertungVeraltet(new \DateTimeImmutable('2026-12-06 10:00:00')));
        self::assertEquals(new \DateTimeImmutable('2026-12-06 10:00:00'), $this->sichtung($sichtung->getId())->getStelleGetrenntAm());
    }

    public function testTermineAnsprechpartnerAnschreibenUndMappeBleibenAnDerSichtungDerAltenStelle(): void
    {
        $admin = $this->jobsuchendenAnlegen('admin@example.org', istAdmin: true);
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->baZuordnen('A-1');
        $b = $this->baZuordnen('A-2');
        $alteId = $b->getStelle()->getId();
        $treffer = $this->trefferAnlegen($anna, $b->getStelle(), Bewerbungsstand::Beworben);
        $am = new \DateTimeImmutable('2026-12-05 09:30:00');
        $angaben = TerminAngaben::neu(TerminArt::Gespraech);
        $angaben->datum = new \DateTimeImmutable('2026-12-10');
        $termin = new Termin($treffer, $angaben, $am);
        $ansprechpartner = new Ansprechpartner($treffer, 'Name', 'Rolle', null, null, $am);
        $anschreiben = new Anschreiben($treffer, $am);
        $mappe = new Mappe($treffer, MappeFormat::Pdf, [['dokument_id' => null, 'art' => 'lebenslauf', 'name' => 'Lebenslauf.pdf', 'pruefsumme' => 'abc']], $am);
        foreach ([$termin, $ansprechpartner, $anschreiben, $mappe] as $angehaengt) {
            $this->em->persist($angehaengt);
        }
        $this->em->flush();
        $ids = [$termin->getId(), $ansprechpartner->getId(), $anschreiben->getId(), $mappe->getId()];

        $neu = $this->trennen($b, $admin);
        $this->em->clear();

        $angehaengt = [
            $this->em->find(Termin::class, $ids[0]),
            $this->em->find(Ansprechpartner::class, $ids[1]),
            $this->em->find(Anschreiben::class, $ids[2]),
            $this->em->find(Mappe::class, $ids[3]),
        ];
        foreach ($angehaengt as $eines) {
            self::assertNotNull($eines);
            self::assertSame($treffer->getId(), $eines->getSichtung()->getId());
            self::assertSame($alteId, $eines->getSichtung()->getStelle()->getId());
            self::assertNotSame($neu->getId(), $eines->getSichtung()->getStelle()->getId());
        }
        self::assertInstanceOf(Termin::class, $angehaengt[0]);
        self::assertEquals(new \DateTimeImmutable('2026-12-10'), $angehaengt[0]->getDatum());
        self::assertSame(TerminArt::Gespraech, $angehaengt[0]->getArt());
        self::assertInstanceOf(Mappe::class, $angehaengt[3]);
        self::assertSame('Lebenslauf.pdf', $angehaengt[3]->getDokumente()[0]['name']);
        self::assertSame(Bewerbungsstand::Beworben, $this->sichtung($treffer->getId())->getBewerbungsstand());
    }

    public function testManuelleAnzeigenAndererBleibenUnsichtbarUndAnDerAltenStelle(): void
    {
        $admin = $this->jobsuchendenAnlegen('admin@example.org', istAdmin: true);
        $bob = $this->jobsuchendenAnlegen('bob@example.org');
        $a = $this->baZuordnen('A-1', ort: ['München', '81673', 48.13, 11.61]);
        $this->baZuordnen('A-2', ort: ['Augsburg', '86150', 48.37, 10.89]);
        $m = $this->manuellZuordnen($bob, 'm-bob', 'Ulm', 'Bobs Beschreibung');
        $alteId = $a->getStelle()->getId();
        $bobsTreffer = $this->trefferAnlegen($bob, $a->getStelle(), Bewerbungsstand::Interessant);

        $neu = $this->trennen($a, $admin);
        $this->em->clear();

        $neu = $this->stelle($neu->getId());
        $alt = $this->stelle($alteId);
        $bob = $this->em->find(Jobsuchender::class, $bob->getId());
        self::assertInstanceOf(Jobsuchender::class, $bob);

        // Die neue Stelle kennt Bobs Anzeige nicht, auch nicht deren Ort und Beschreibung
        self::assertSame(['A-1'], self::externeIdsAlle($neu));
        self::assertSame(['München'], self::alleOrte($neu));
        self::assertNull($neu->fuer($bob)->getBeschreibung());

        // An der alten Stelle bleibt sie mit ihren Angaben, nur für Bob
        self::assertSame(['A-2', 'm-bob'], self::externeIdsAlle($alt));
        self::assertEqualsCanonicalizing(['Augsburg', 'Ulm'], array_map(static fn ($o): string => $o->getLabel(), $alt->fuer($bob)->getOrte()));
        self::assertSame('Bobs Beschreibung', $alt->fuer($bob)->getBeschreibung());
        self::assertSame(['Augsburg'], self::orte($alt));
        self::assertNull($alt->getBeschreibung());
        self::assertSame($m->getId(), $this->anzeige('m-bob')->getId());
        self::assertFalse($this->anzeige('m-bob')->istGetrennt());

        // Bobs Treffer ist eine Anzeige anderer Quelle los: Seine Bewertung gilt als veraltet wie bei allen
        self::assertNotNull($this->sichtung($bobsTreffer->getId())->getStelleGetrenntAm());
    }

    public function testEigeneManuelleAnzeigeDesAdminsBekommtEineStelleNurMitIhrenAngaben(): void
    {
        $admin = $this->jobsuchendenAnlegen('admin@example.org', istAdmin: true);
        $bob = $this->jobsuchendenAnlegen('bob@example.org');
        $this->baZuordnen('A-1', ort: ['München', '81673', 48.13, 11.61], details: ['stellenangebotsBeschreibung' => 'BA-Text']);
        $eigene = $this->manuellZuordnen($admin, 'm-admin', 'Ulm', 'Text des Admins');
        $alt = $eigene->getStelle();
        $alteId = $alt->getId();
        $vorher = [$alt->getBeschreibung(), self::orte($alt), $alt->getZuletztGesehen(), $alt->getNichtMehrAusgeschriebenSeit()];
        $adminSichtung = $this->sichtungAnlegen($admin, $alt);
        $bobsTreffer = $this->trefferAnlegen($bob, $alt, Bewerbungsstand::Interessant);
        self::mockTime(new \DateTimeImmutable('2026-12-06 10:00:00'));

        $neu = $this->trennen($eigene, $admin);
        $this->em->clear();

        $neu = $this->stelle($neu->getId());
        $alt = $this->stelle($alteId);
        $admin = $this->em->find(Jobsuchender::class, $admin->getId());
        self::assertInstanceOf(Jobsuchender::class, $admin);

        // Wie eine Stelle aus einer manuellen Anzeige: Firma und Titel der Anzeige, für alle anderen nicht ausgeschrieben
        self::assertSame(['m-admin'], self::externeIdsAlle($neu));
        self::assertSame([], self::orte($neu));
        self::assertSame(['Ulm'], self::alleOrte($neu));
        self::assertNull($neu->getBeschreibung());
        self::assertSame('Text des Admins', $neu->fuer($admin)->getBeschreibung());
        self::assertNotNull($neu->getNichtMehrAusgeschriebenSeit());
        self::assertTrue($neu->fuer($admin)->istAusgeschrieben());

        // Für alle anderen ändert sich an der alten Stelle nichts, auch nicht der Hinweis auf eine veraltete Bewertung
        self::assertEquals($vorher, [$alt->getBeschreibung(), self::orte($alt), $alt->getZuletztGesehen(), $alt->getNichtMehrAusgeschriebenSeit()]);
        self::assertSame(['München'], self::alleOrte($alt));
        self::assertNull($this->sichtung($bobsTreffer->getId())->getStelleGetrenntAm());
        self::assertEquals(new \DateTimeImmutable('2026-12-06 10:00:00'), $this->sichtung($adminSichtung->getId())->getStelleGetrenntAm());
    }

    /**
     * Mängelliste zu `a12ab1b`, Mangel 2: Eine manuelle Anzeige macht die Sichtung ihres Erstellers dauerhaft zum
     * Treffer bei „Neu“ (§ 4.3, wie „trotzdem aufnehmen“). Das gilt auch an ihrer neuen Stelle, auch ohne aktives
     * Suchprofil; sein Treffer an der alten Stelle bleibt dort.
     */
    public function testEigeneManuelleAnzeigeWirdAnDerNeuenStelleZumTrefferIhresErstellers(): void
    {
        $admin = $this->jobsuchendenAnlegen('admin@example.org', istAdmin: true);
        $this->baZuordnen('A-1', ort: ['München', '81673', 48.13, 11.61]);
        $eigene = $this->manuellZuordnen($admin, 'm-admin', 'Ulm', 'Text des Admins');
        $alterTreffer = $this->trefferAnlegen($admin, $eigene->getStelle(), Bewerbungsstand::Beworben);
        self::mockTime(new \DateTimeImmutable('2026-12-06 10:00:00'));

        $neu = $this->trennen($eigene, $admin);
        $this->em->clear();

        $sichtungen = $this->em->getRepository(Sichtung::class)->findBy(['stelle' => $neu->getId()]);
        self::assertCount(1, $sichtungen);
        [$sichtung] = $sichtungen;
        self::assertSame($admin->getId(), $sichtung->getJobsuchender()->getId());
        self::assertTrue($sichtung->istTreffer());
        self::assertTrue($sichtung->istManuellAufgenommen());
        self::assertSame(Bewerbungsstand::Neu, $sichtung->getBewerbungsstand());
        self::assertEquals(new \DateTimeImmutable('2026-12-06 10:00:00'), $sichtung->getTrefferSeit());
        self::assertNull($sichtung->getStelleGetrenntAm());

        $alterTreffer = $this->sichtung($alterTreffer->getId());
        self::assertTrue($alterTreffer->istTreffer());
        self::assertSame(Bewerbungsstand::Beworben, $alterTreffer->getBewerbungsstand());
    }

    /**
     * Mängelliste zu `245153b`, Mangel 1: Eine Anzeige aus einer Mail ist privat wie eine manuelle (#251). Trennt der
     * Admin seine eigene, bekommt sie eine Stelle nur mit ihren Angaben, für andere ändert sich nichts, und sie wird für
     * ihn gesichtet wie beim Einlesen, ohne dauerhafte Aufnahme.
     */
    public function testEigeneAnzeigeAusEinerMailBekommtEineStelleNurMitIhrenAngaben(): void
    {
        $admin = $this->jobsuchendenAnlegen('admin@example.org', istAdmin: true);
        $bob = $this->jobsuchendenAnlegen('bob@example.org');
        $this->baZuordnen('A-1', ort: ['München', '81673', 48.13, 11.61], details: ['stellenangebotsBeschreibung' => 'BA-Text']);
        $externeId = $admin->getId().':4000000001';
        $ausMail = $this->zuordnen(new NormalisierteAnzeige(
            quelle: Anzeige::QUELLE_LINKEDIN,
            externeId: $externeId,
            firma: self::FIRMA,
            titel: self::TITEL,
            orte: [new NormalisierterOrt('Ulm', null, 48.4, 9.99)],
            url: 'https://www.linkedin.com/jobs/view/4000000001/',
            rohdaten: ['titel' => self::TITEL, 'firma' => self::FIRMA, 'ort' => 'Ulm', 'link' => 'https://www.linkedin.com/jobs/view/4000000001/'],
            hinzugefuegtVon: $admin,
        ))->anzeige;
        $alt = $ausMail->getStelle();
        $alteId = $alt->getId();
        $vorher = [$alt->getBeschreibung(), self::orte($alt), $alt->getZuletztGesehen(), $alt->getNichtMehrAusgeschriebenSeit()];
        $adminSichtung = $this->sichtungAnlegen($admin, $alt);
        $bobsTreffer = $this->trefferAnlegen($bob, $alt, Bewerbungsstand::Interessant);
        self::mockTime(new \DateTimeImmutable('2026-12-06 10:00:00'));

        $neu = $this->trennen($ausMail, $admin);
        $this->em->clear();

        $neu = $this->stelle($neu->getId());
        $alt = $this->stelle($alteId);
        $admin = $this->em->find(Jobsuchender::class, $admin->getId());
        self::assertInstanceOf(Jobsuchender::class, $admin);

        // Wie eine Stelle aus einer privaten Anzeige: Firma und Titel der Anzeige, für alle anderen nicht ausgeschrieben
        self::assertSame([$externeId], self::externeIdsAlle($neu));
        self::assertSame([], self::externeIds($neu));
        self::assertSame([], self::orte($neu));
        self::assertSame(['Ulm'], self::alleOrte($neu));
        self::assertNull($neu->getBeschreibung());
        self::assertNotNull($neu->getNichtMehrAusgeschriebenSeit());
        self::assertTrue($neu->fuer($admin)->istAusgeschrieben());

        // Für alle anderen ändert sich an der alten Stelle nichts, auch nicht der Hinweis auf eine veraltete Bewertung
        self::assertEquals($vorher, [$alt->getBeschreibung(), self::orte($alt), $alt->getZuletztGesehen(), $alt->getNichtMehrAusgeschriebenSeit()]);
        self::assertSame(['München'], self::alleOrte($alt));
        self::assertSame(['A-1'], self::externeIdsAlle($alt));
        self::assertNull($this->sichtung($bobsTreffer->getId())->getStelleGetrenntAm());
        self::assertEquals(new \DateTimeImmutable('2026-12-06 10:00:00'), $this->sichtung($adminSichtung->getId())->getStelleGetrenntAm());

        // Gesichtet wie beim Einlesen, ohne „trotzdem aufnehmen“: ohne Suchprofil kein Treffer
        $sichtungen = $this->em->getRepository(Sichtung::class)->findBy(['stelle' => $neu->getId()]);
        self::assertCount(1, $sichtungen);
        [$sichtung] = $sichtungen;
        self::assertSame($admin->getId(), $sichtung->getJobsuchender()->getId());
        self::assertFalse($sichtung->istManuellAufgenommen());
        self::assertFalse($sichtung->istTreffer());
        self::assertEquals(new \DateTimeImmutable('2026-12-06 10:00:00'), $sichtung->getGesichtetAm());
        self::assertCount(1, $this->asyncNachrichten(NachTrennenSichten::class));
    }

    public function testNurEinAdminTrennt(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->baZuordnen('A-1');
        $b = $this->baZuordnen('A-2');

        $this->expectException(TrennenNichtMoeglich::class);
        $this->trennen($b, $anna);
    }

    public function testEineFremdeManuelleAnzeigeTrenntDerAdminNicht(): void
    {
        $admin = $this->jobsuchendenAnlegen('admin@example.org', istAdmin: true);
        $bob = $this->jobsuchendenAnlegen('bob@example.org');
        $this->baZuordnen('A-1');
        $this->baZuordnen('A-2');
        $m = $this->manuellZuordnen($bob, 'm-bob', 'Ulm', null);

        try {
            $this->trennen($m, $admin);
            self::fail('Erwartet: TrennenNichtMoeglich');
        } catch (TrennenNichtMoeglich) {
        }
        $this->em->clear();
        self::assertCount(1, $this->stellen());
        self::assertFalse($this->anzeige('m-bob')->istGetrennt());
    }

    public function testFremdeManuelleAnzeigenZaehlenNichtFuerZweiAnzeigen(): void
    {
        $admin = $this->jobsuchendenAnlegen('admin@example.org', istAdmin: true);
        $bob = $this->jobsuchendenAnlegen('bob@example.org');
        $a = $this->baZuordnen('A-1');
        $this->manuellZuordnen($bob, 'm-bob', 'Ulm', null);

        try {
            $this->trennen($a, $admin);
            self::fail('Erwartet: TrennenNichtMoeglich');
        } catch (TrennenNichtMoeglich) {
        }
        $this->em->clear();
        self::assertCount(1, $this->stellen());
        self::assertSame([], $this->asyncNachrichten(NachTrennenSichten::class));
    }

    public function testEinSpaetererLaufAktualisiertDieAbgetrennteAnzeigeAnIhrerNeuenStelle(): void
    {
        $admin = $this->jobsuchendenAnlegen('admin@example.org', istAdmin: true);
        $this->baZuordnen('A-1', ort: ['München', '81673', 48.13, 11.61]);
        $b = $this->baZuordnen('A-2', ort: ['Augsburg', '86150', 48.37, 10.89]);
        $alteId = $b->getStelle()->getId();
        $neu = $this->trennen($b, $admin);
        $neueId = $neu->getId();
        self::mockTime(new \DateTimeImmutable('2026-12-08 08:00:00'));

        $ergebnis = $this->zuordnen($this->baAnzeige('A-2', ort: ['Ulm', '89073', 48.4, 9.99]));
        $this->em->clear();

        self::assertSame(ZuordnungsArt::AnzeigeAktualisiert, $ergebnis->art);
        self::assertSame($neueId, $ergebnis->anzeige->getStelle()->getId());
        self::assertSame(['Augsburg', 'Ulm'], self::orte($this->stelle($neueId)));
        self::assertSame(['München'], self::orte($this->stelle($alteId)));
        self::assertTrue($this->anzeige('A-2')->istGetrennt());
    }

    public function testEineNeueAnzeigeMitGleichemFingerprintGehtZurZuletztGesehenenStelle(): void
    {
        $admin = $this->jobsuchendenAnlegen('admin@example.org', istAdmin: true);
        $this->baZuordnen('A-1');
        self::mockTime(new \DateTimeImmutable('2026-12-02 08:00:00'));
        $b = $this->baZuordnen('A-2');
        $alteId = $b->getStelle()->getId();
        $neueId = $this->trennen($b, $admin)->getId();

        // Die abgetrennte Anzeige wurde zuletzt gesehen: Ihre neue Stelle bekommt die nächste Anzeige
        self::mockTime(new \DateTimeImmutable('2026-12-03 08:00:00'));
        self::assertSame($neueId, $this->zuordnen($this->baAnzeige('A-3'))->anzeige->getStelle()->getId());

        // Wird danach die Anzeige der alten Stelle wieder gesehen, ist sie die zuletzt gesehene
        self::mockTime(new \DateTimeImmutable('2026-12-04 08:00:00'));
        $this->zuordnen($this->baAnzeige('A-1'));
        self::mockTime(new \DateTimeImmutable('2026-12-05 08:00:00'));
        self::assertSame($alteId, $this->zuordnen($this->baAnzeige('A-4'))->anzeige->getStelle()->getId());
    }

    public function testEineAnzeigeOhneLesbareRohdatenLaesstSichNichtTrennen(): void
    {
        $admin = $this->jobsuchendenAnlegen('admin@example.org', istAdmin: true);
        $this->baZuordnen('A-1');
        $unbekannt = $this->zuordnen(new NormalisierteAnzeige('unbekannte-quelle', 'X-1', self::FIRMA, self::TITEL))->anzeige;

        $this->expectException(TrennenNichtMoeglich::class);
        $this->trennen($unbekannt, $admin);
    }

    /**
     * @param array<mixed> $rohdaten
     */
    #[DataProvider('unbrauchbareBaRohdaten')]
    public function testEineBaAnzeigeMitUnbrauchbarenRohdatenLaesstSichNichtTrennen(array $rohdaten): void
    {
        $this->unlesbarTrennen($rohdaten, abgetrennteIstUnlesbar: true);
    }

    /**
     * @param array<mixed> $rohdaten
     */
    #[DataProvider('unbrauchbareBaRohdaten')]
    public function testNebenEinerVerbliebenenBaAnzeigeMitUnbrauchbarenRohdatenLaesstSichNichtTrennen(array $rohdaten): void
    {
        $this->unlesbarTrennen($rohdaten, abgetrennteIstUnlesbar: false);
    }

    /**
     * Rohdaten, aus denen BaAnzeigeNeuLesen nichts liest.
     *
     * @return iterable<string, array{array<mixed>}>
     */
    public static function unbrauchbareBaRohdaten(): iterable
    {
        yield 'ohne Suche' => [['details' => ['referenznummer' => 'A-1']]];
        yield 'Details sind kein Array' => [['suche' => ['referenznummer' => 'A-1', 'firma' => self::FIRMA, 'stellenangebotsTitel' => self::TITEL], 'details' => 'kaputt']];
        yield 'ohne Firma' => [['suche' => ['referenznummer' => 'A-1', 'stellenangebotsTitel' => self::TITEL]]];
    }

    /**
     * Zwei BA-Anzeigen an einer Stelle; eine hat unbrauchbare Rohdaten. Trennen lehnt ab und ändert nichts.
     *
     * @param array<mixed> $rohdaten
     */
    private function unlesbarTrennen(array $rohdaten, bool $abgetrennteIstUnlesbar): void
    {
        $admin = $this->jobsuchendenAnlegen('admin@example.org', istAdmin: true);
        $a = $this->baZuordnen('A-1', ort: ['München', '81673', 48.13, 11.61], details: ['stellenangebotsBeschreibung' => 'Text A']);
        $b = $this->baZuordnen('A-2', ort: ['Augsburg', '86150', 48.37, 10.89]);
        $stelleId = $a->getStelle()->getId();
        self::assertSame($stelleId, $b->getStelle()->getId());
        $unlesbar = $abgetrennteIstUnlesbar ? $b : $a;
        $unlesbar->setRohdaten($rohdaten);
        $this->em->flush();
        self::assertNull(self::getContainer()->get(BaAnzeigeNeuLesen::class)->neuLesen($unlesbar));

        try {
            $this->trennen($b, $admin);
            self::fail('Erwartet: TrennenNichtMoeglich');
        } catch (TrennenNichtMoeglich) {
        }
        $this->em->clear();

        self::assertCount(1, $this->stellen());
        $stelle = $this->stelle($stelleId);
        self::assertSame(['A-1', 'A-2'], self::externeIdsAlle($stelle));
        self::assertSame(['München', 'Augsburg'], self::orte($stelle));
        self::assertSame('Text A', $stelle->getBeschreibung());
        self::assertFalse($this->anzeige('A-2')->istGetrennt());
        self::assertSame([], $this->asyncNachrichten(NachTrennenSichten::class));
    }

    public function testEigeneManuelleAnzeigeLaesstSichAuchNebenUnlesbarenAnzeigenTrennen(): void
    {
        // Die alte Stelle wird beim Abtrennen einer manuellen Anzeige nicht neu berechnet; ihre übrigen Anzeigen
        // müssen sich deshalb nicht neu lesen lassen (z. B. eine Quelle ohne eigenen Leser).
        $admin = $this->jobsuchendenAnlegen('admin@example.org', istAdmin: true);
        $unbekannt = $this->zuordnen(new NormalisierteAnzeige('unbekannte-quelle', 'X-1', self::FIRMA, self::TITEL))->anzeige;
        $eigene = $this->manuellZuordnen($admin, 'm-admin', 'Ulm', 'Text des Admins');
        $alteId = $unbekannt->getStelle()->getId();
        self::assertSame($alteId, $eigene->getStelle()->getId());

        $neu = $this->trennen($eigene, $admin);
        $this->em->clear();

        self::assertSame(['m-admin'], self::externeIdsAlle($this->stelle($neu->getId())));
        self::assertSame(['X-1'], self::externeIdsAlle($this->stelle($alteId)));
    }

    private function trennen(Anzeige $anzeige, Jobsuchender $admin): Stelle
    {
        return self::getContainer()->get(Trennen::class)->trennen($anzeige, $admin);
    }

    /**
     * @param array{string, ?string, ?float, ?float}|null $ort
     * @param array<string, mixed>                        $details
     */
    private function baZuordnen(string $referenznummer, ?array $ort = null, bool $homeoffice = false, array $details = []): Anzeige
    {
        return $this->zuordnen($this->baAnzeige($referenznummer, $ort, $homeoffice, $details))->anzeige;
    }

    /**
     * Eine BA-Anzeige wie aus der Suche (und den Details), normalisiert wie im Lauf; so lassen sich ihre Rohdaten
     * beim Trennen wieder lesen.
     *
     * @param array{string, ?string, ?float, ?float}|null $ort
     * @param array<string, mixed>                        $details
     */
    private function baAnzeige(string $referenznummer, ?array $ort = null, bool $homeoffice = false, array $details = []): NormalisierteAnzeige
    {
        $suche = [
            'referenznummer' => $referenznummer,
            'firma' => self::FIRMA,
            'stellenangebotsTitel' => self::TITEL,
            'homeofficemoeglich' => $homeoffice,
        ];
        if (null !== $ort) {
            $suche['stellenlokationen'] = [['adresse' => ['ort' => $ort[0], 'plz' => $ort[1]], 'breite' => $ort[2], 'laenge' => $ort[3]]];
        }

        return self::getContainer()->get(BaNormalisierung::class)->normalisieren($suche, [] === $details ? null : $details + ['referenznummer' => $referenznummer]);
    }

    private function manuellZuordnen(Jobsuchender $jobsuchender, string $externeId, string $ort, ?string $beschreibung): Anzeige
    {
        return $this->zuordnen(new NormalisierteAnzeige(
            quelle: Anzeige::QUELLE_MANUELL,
            externeId: $externeId,
            firma: self::FIRMA,
            titel: self::TITEL,
            orte: [new NormalisierterOrt($ort, null, 48.4, 9.99)],
            beschreibung: $beschreibung,
            hinzugefuegtVon: $jobsuchender,
        ))->anzeige;
    }

    private function zuordnen(NormalisierteAnzeige $anzeige): \App\Service\Zuordnung\Zuordnungsergebnis
    {
        return self::getContainer()->get(Zuordnung::class)->zuordnen($anzeige);
    }

    private function trefferAnlegen(Jobsuchender $jobsuchender, Stelle $stelle, Bewerbungsstand $stand): Sichtung
    {
        $sichtung = $this->sichtungAnlegen($jobsuchender, $stelle);
        $sichtung->ergebnisUebernehmen(new Sichtungsergebnis([1], [], null), new \DateTimeImmutable('2026-12-05 09:00:00'));
        if (Bewerbungsstand::Neu !== $stand) {
            $sichtung->standWechseln($stand, new \DateTimeImmutable('2026-12-05 09:00:00'));
        }
        $this->em->flush();

        return $sichtung;
    }

    private function sichtungAnlegen(Jobsuchender $jobsuchender, Stelle $stelle): Sichtung
    {
        $sichtung = new Sichtung($jobsuchender, $stelle, new \DateTimeImmutable('2026-12-05 09:00:00'));
        $this->em->persist($sichtung);
        $this->em->flush();

        return $sichtung;
    }

    private function stelle(?int $id): Stelle
    {
        $stelle = $this->em->find(Stelle::class, $id);
        self::assertInstanceOf(Stelle::class, $stelle);

        return $stelle;
    }

    private function sichtung(?int $id): Sichtung
    {
        $sichtung = $this->em->find(Sichtung::class, $id);
        self::assertInstanceOf(Sichtung::class, $sichtung);

        return $sichtung;
    }

    private function anzeige(string $externeId): Anzeige
    {
        $anzeige = self::getContainer()->get(AnzeigeRepository::class)->findOneBy(['externeId' => $externeId]);
        self::assertInstanceOf(Anzeige::class, $anzeige);

        return $anzeige;
    }

    /**
     * @return list<Stelle>
     */
    private function stellen(): array
    {
        return self::getContainer()->get(StelleRepository::class)->findBy([], ['id' => 'ASC']);
    }

    /**
     * @return list<string> die Orte, die für alle gelten
     */
    private static function orte(Stelle $stelle): array
    {
        return array_map(static fn ($ort): string => $ort->getLabel(), $stelle->getOrte());
    }

    /**
     * @return list<string> alle Orte, auch die aus manuellen Anzeigen
     */
    private static function alleOrte(Stelle $stelle): array
    {
        return array_map(static fn ($ort): string => $ort->getLabel(), $stelle->alleOrte());
    }

    /**
     * @return list<string>
     */
    private static function externeIds(Stelle $stelle): array
    {
        return array_map(static fn (Anzeige $a): string => $a->getExterneId(), $stelle->getAnzeigen());
    }

    /**
     * @return list<string>
     */
    private static function externeIdsAlle(Stelle $stelle): array
    {
        return array_map(static fn (Anzeige $a): string => $a->getExterneId(), $stelle->alleAnzeigen());
    }
}
