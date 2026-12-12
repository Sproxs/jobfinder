<?php

declare(strict_types=1);

namespace App\Tests\Service\StelleHinzufuegen;

use App\Entity\Anzeige;
use App\Entity\Bewerbungsstand;
use App\Entity\Jobsuchender;
use App\Entity\RemoteModus;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Entity\Stellenansicht;
use App\Entity\StellenOrt;
use App\Entity\Suchprofil;
use App\Message\StellenSichten;
use App\Repository\StelleRepository;
use App\Service\Geocoding\Geocodierung;
use App\Service\Sichtung\ManuellAufnehmen;
use App\Service\Sichtung\Sichten;
use App\Service\Sichtung\Testlauf;
use App\Service\Sichtung\TestlaufStelle;
use App\Service\StelleHinzufuegen\StelleHinzufuegen;
use App\Service\StelleHinzufuegen\StellenAngaben;
use App\Service\Suchprofil\SuchprofilAngaben;
use App\Service\Zuordnung\NormalisierteAnzeige;
use App\Service\Zuordnung\NormalisierterOrt;
use App\Service\Zuordnung\VerschwundeneAnzeigen;
use App\Service\Zuordnung\Zuordnung;
use App\Service\Zuordnung\ZuordnungsArt;
use App\Service\Zuordnung\Zuordnungsergebnis;
use App\Tests\AsyncNachrichten;
use App\Tests\GeocoderAttrappe;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Manuelle Anzeigen sind privat (ADR 0007, E6; Konzept § 4.3–§ 4.5, B1, B2, B4): Nur wer sie hinzugefügt hat, sieht
 * sie und ihre Angaben. Andere sichten die Stelle nur über aktive Anzeigen anderer Quellen und nur mit deren Angaben.
 */
final class ManuelleAnzeigenPrivatTest extends KernelTestCase
{
    use AsyncNachrichten;
    use ClockSensitiveTrait;
    use JobsuchendeAnlegen;
    use TestzustandZuruecksetzen;

    private const string JETZT = '2026-12-12 09:00:00';

    protected function setUp(): void
    {
        self::mockTime(new \DateTimeImmutable(self::JETZT, new \DateTimeZone('Europe/Berlin')));
    }

    public function testDieAnzeigeGehoertDemDerSieHinzugefuegtHat(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');

        $sichtung = $this->hinzufuegen($anna, $this->angaben());

        $this->em()->clear();
        $anzeigen = $this->em()->getRepository(Anzeige::class)->findAll();
        self::assertCount(1, $anzeigen);
        self::assertTrue($anzeigen[0]->istManuell());
        self::assertSame($anna->getId(), $anzeigen[0]->getHinzugefuegtVon()?->getId());
        self::assertSame(
            ['Muster GmbH', 'PHP-Entwickler (m/w/d)', 'Wir suchen dich für Symfony.'],
            [$anzeigen[0]->getFirma(), $anzeigen[0]->getTitel(), $anzeigen[0]->getBeschreibung()],
        );
        $stelle = $this->stelle((int) $sichtung->getStelle()->getId());
        self::assertNotNull($stelle->getNichtMehrAusgeschriebenSeit(), 'für alle anderen nicht ausgeschrieben');
        self::assertSame([], $stelle->getAnzeigen(), 'für alle sichtbar ist keine Anzeige');
        self::assertSame([], $stelle->getOrte(), 'und kein Ort');
        self::assertNull($stelle->getBeschreibung());
    }

    public function testDerErstellerSiehtSeineManuelleAnzeigeWieBisher(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');

        $sichtung = $this->hinzufuegen($anna, $this->angaben(url: 'https://example.org/stelle'));

        $this->em()->clear();
        $sichtung = $this->sichtung((int) $sichtung->getId());
        self::assertTrue($sichtung->istTreffer());
        self::assertTrue($sichtung->istManuellAufgenommen());
        $ansicht = $sichtung->getStellenansicht();
        self::assertSame('Muster GmbH', $ansicht->getFirma());
        self::assertSame('PHP-Entwickler (m/w/d)', $ansicht->getTitel());
        self::assertSame('Wir suchen dich für Symfony.', $ansicht->getBeschreibung());
        self::assertSame(['München'], self::orte($ansicht));
        self::assertSame(['manuell'], self::quellen($ansicht));
        self::assertSame(['https://example.org/stelle'], array_map(static fn (Anzeige $a): ?string => $a->getUrl(), $ansicht->anzeigenZumVerlinken()));
        self::assertNull($ansicht->getNichtMehrAusgeschriebenSeit(), 'für sie ausgeschrieben');
        self::assertTrue($ansicht->istAusgeschrieben());
    }

    public function testAndereSichtenEineStelleNurMitManuellenAnzeigenAndererNicht(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $ben = $this->jobsuchendenAnlegen('ben@example.org');
        $this->suchprofilAnlegen($ben, 'PHP');

        $sichtung = $this->hinzufuegen($anna, $this->angaben());
        $stelleId = (int) $sichtung->getStelle()->getId();

        // Sichten nach dem Zuordnen (Worker) und neues Sichten
        $this->sichten()->stellenSichten([$stelleId]);
        $this->sichten()->alleSichten($this->jobsuchender($ben));

        $this->em()->clear();
        self::assertNull($this->sichtungVon($ben, $stelleId), 'keine Sichtung für Ben');
        self::assertNotNull($this->sichtungVon($anna, $stelleId));
        self::assertSame([], $this->stellen()->idsNochAusgeschrieben($this->jobsuchender($ben)));
        self::assertSame([$stelleId], $this->stellen()->idsNochAusgeschrieben($this->jobsuchender($anna)));
    }

    public function testNeuesSichtenDesErstellersNimmtSeineStelleMit(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $sichtung = $this->hinzufuegen($anna, $this->angaben());
        $this->suchprofilAnlegen($anna, 'Symfony');

        $this->sichten()->alleSichten($this->jobsuchender($anna));

        $this->em()->clear();
        $sichtung = $this->sichtung((int) $sichtung->getId());
        self::assertCount(1, $sichtung->getBestandeneSuchprofile(), 'das Keyword steht nur in der Beschreibung ihrer Anzeige');
    }

    public function testKommtDieStelleUeberDieBaGiltSieFuerAlleAberNurMitDenAngabenDerBa(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $ben = $this->jobsuchendenAnlegen('ben@example.org');
        $this->suchprofilAnlegen($ben, 'PHP');
        $this->suchprofilAnlegen($ben, 'Symfony');
        $annasSichtung = $this->hinzufuegen($anna, new StellenAngaben('Muster', 'PHP-Entwickler', ['München'], 'Wir suchen dich für Symfony.', 'https://example.org/privat'));
        $stelleId = (int) $annasSichtung->getStelle()->getId();

        $ergebnis = $this->baAnzeigeZuordnen();

        self::assertSame($stelleId, $ergebnis->stelle()->getId(), 'dieselbe Stelle über den Fingerprint');
        self::assertTrue($ergebnis->stelleGeaendert);
        $this->sichten()->stellenSichten([$stelleId]);

        $this->em()->clear();
        $stelle = $this->stelle($stelleId);
        self::assertNull($stelle->getNichtMehrAusgeschriebenSeit(), 'jetzt für alle ausgeschrieben');

        $vonBen = $this->sichtungVon($ben, $stelleId);
        self::assertNotNull($vonBen, 'Ben sichtet die Stelle');
        self::assertTrue($vonBen->istTreffer());
        self::assertCount(1, $vonBen->getBestandeneSuchprofile(), '„Symfony“ steht nur in Annas Anzeige');
        $fuerBen = $vonBen->getStellenansicht();
        self::assertSame('Muster GmbH', $fuerBen->getFirma(), 'Firma und Titel der ersten Anzeige einer anderen Quelle');
        self::assertSame('PHP-Entwickler (m/w/d)', $fuerBen->getTitel());
        self::assertSame('Beschreibung der BA', $fuerBen->getBeschreibung());
        self::assertSame(['Penzberg'], self::orte($fuerBen));
        self::assertSame(['ba'], self::quellen($fuerBen));
        self::assertSame(
            ['https://www.arbeitsagentur.de/jobsuche/jobdetail/10001-1000000001-S'],
            array_map(static fn (Anzeige $a): ?string => $a->getUrl(), $fuerBen->anzeigenZumVerlinken()),
        );

        $fuerAnna = $this->sichtung((int) $annasSichtung->getId())->getStellenansicht();
        self::assertSame('Muster', $fuerAnna->getFirma(), 'ihre Anzeige war die erste, die sie sieht');
        self::assertSame('PHP-Entwickler', $fuerAnna->getTitel());
        self::assertSame('Wir suchen dich für Symfony.', $fuerAnna->getBeschreibung());
        self::assertSame(['München', 'Penzberg'], self::orte($fuerAnna));
        self::assertSame(['manuell', 'ba'], self::quellen($fuerAnna));
    }

    public function testEineManuelleAnzeigeAnEinerBaStelleAendertFuerAndereNichts(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $ben = $this->jobsuchendenAnlegen('ben@example.org');
        $this->suchprofilAnlegen($ben, 'PHP');
        $stelleId = (int) $this->baAnzeigeZuordnen(beschreibung: null)->stelle()->getId();
        $this->sichten()->stellenSichten([$stelleId]);

        $this->hinzufuegen($anna, new StellenAngaben('Muster', 'PHP-Entwickler', ['München', 'penzberg'], 'Text nur für Anna', 'https://example.org/privat'));
        $this->sichten()->stellenSichten([$stelleId]);

        $this->em()->clear();
        $stelle = $this->stelle($stelleId);
        self::assertNull($stelle->getBeschreibung(), 'die Beschreibung der manuellen Anzeige gilt nicht für alle');
        $fuerBen = $this->sichtungVon($ben, $stelleId)?->getStellenansicht();
        self::assertNotNull($fuerBen);
        self::assertNull($fuerBen->getBeschreibung());
        self::assertSame(['Penzberg'], self::orte($fuerBen));
        self::assertSame(['ba'], self::quellen($fuerBen));

        $fuerAnna = $this->sichtungVon($anna, $stelleId)?->getStellenansicht();
        self::assertNotNull($fuerAnna);
        self::assertSame('Muster GmbH', $fuerAnna->getFirma(), 'die BA-Anzeige war zuerst da');
        self::assertSame('Text nur für Anna', $fuerAnna->getBeschreibung(), 'unbekannte Angaben füllt ihre Anzeige für sie');
        self::assertSame(['Penzberg', 'München'], self::orte($fuerAnna), 'ein Ort, den die Stelle schon hat, kommt nicht doppelt');
        self::assertSame(['ba', 'manuell'], self::quellen($fuerAnna));
    }

    public function testEinSpaeterOeffentlichGelieferterOrtStehtFuerDenErstellerNichtDoppelt(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $sichtung = $this->hinzufuegen($anna, $this->angaben(orte: ['Penzberg']));

        $this->baAnzeigeZuordnen();

        $this->em()->clear();
        $sichtung = $this->sichtung((int) $sichtung->getId());
        self::assertSame(['Penzberg'], self::orte($sichtung->getStellenansicht()));
        self::assertSame(['Penzberg'], array_map(static fn (StellenOrt $o): string => $o->getLabel(), $sichtung->getStelle()->getOrte()));
    }

    public function testVerschwindetDieLetzteAnzeigeEinerAnderenQuelleIstDieStelleNurNochFuerDenErstellerAusgeschrieben(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $ben = $this->jobsuchendenAnlegen('ben@example.org');
        $carl = $this->jobsuchendenAnlegen('carl@example.org');
        $dora = $this->jobsuchendenAnlegen('dora@example.org');
        $this->suchprofilAnlegen($ben, 'PHP');
        $this->suchprofilAnlegen($carl, 'PHP');
        $ergebnis = $this->baAnzeigeZuordnen();
        $stelleId = (int) $ergebnis->stelle()->getId();
        $this->sichten()->stellenSichten([$stelleId]);
        // Carls Treffer steht auf „Interessant“, Bens bleibt bei „Neu“
        $vonCarl = $this->sichtungVon($carl, $stelleId);
        self::assertNotNull($vonCarl);
        $vonCarl->standWechseln(Bewerbungsstand::Interessant, new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();
        $annasSichtung = $this->hinzufuegen($anna, $this->angaben());

        $this->baAnzeigeVerschwindet($stelleId);

        $this->em()->clear();
        $stelle = $this->stelle($stelleId);
        self::assertNotNull($stelle->getNichtMehrAusgeschriebenSeit(), 'die manuelle Anzeige hält die Stelle für andere nicht ausgeschrieben');
        self::assertTrue($this->sichtung((int) $annasSichtung->getId())->getStellenansicht()->istAusgeschrieben());
        self::assertFalse($this->sichtungVon($ben, $stelleId)?->getStellenansicht()->istAusgeschrieben());
        self::assertSame([$stelleId], $this->stellen()->idsZumNeuenSichten($this->jobsuchender($anna)));
        self::assertSame([], $this->stellen()->idsZumNeuenSichten($this->jobsuchender($ben)));
        self::assertSame([$stelleId], $this->stellen()->idsZumNeuenSichten($this->jobsuchender($carl)), 'Treffer ab „Interessant“ werden neu berechnet');

        // Ben, Carl und Dora ändern ihre Suchprofile so, dass die Stelle nicht mehr durchkäme, und sichten neu
        foreach ([$ben, $carl] as $jobsuchender) {
            foreach ($this->em()->getRepository(Suchprofil::class)->findBy(['jobsuchender' => $jobsuchender->getId()]) as $suchprofil) {
                $this->em()->remove($suchprofil);
            }
        }
        $this->em()->flush();
        foreach ([$ben, $carl, $dora] as $jobsuchender) {
            $this->suchprofilAnlegen($this->jobsuchender($jobsuchender), 'Java');
        }
        $this->sichten()->stellenSichten([$stelleId]);
        foreach ([$ben, $carl, $dora] as $jobsuchender) {
            $this->sichten()->alleSichten($this->jobsuchender($jobsuchender));
        }

        $this->em()->clear();
        $vonBen = $this->sichtungVon($ben, $stelleId);
        self::assertNotNull($vonBen, 'die bestehende Sichtung bleibt');
        self::assertTrue($vonBen->istTreffer(), 'der Treffer bei „Neu“ bleibt, wie an jeder nicht mehr ausgeschriebenen Stelle');
        self::assertCount(1, $vonBen->getBestandeneSuchprofile(), 'und wird nicht neu berechnet');
        $vonCarl = $this->sichtungVon($carl, $stelleId);
        self::assertNotNull($vonCarl);
        self::assertTrue($vonCarl->istTreffer(), 'ab „Interessant“ bleibt der Treffer');
        self::assertSame([], $vonCarl->getBestandeneSuchprofile(), 'ist aber neu berechnet');
        self::assertNull($this->sichtungVon($dora, $stelleId), 'keine neue Sichtung');
    }

    public function testEineManuelleAnzeigeMachtEineStelleNurFuerDenErstellerWiederAusgeschrieben(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $ben = $this->jobsuchendenAnlegen('ben@example.org');
        $this->suchprofilAnlegen($ben, 'PHP');
        $ergebnis = $this->baAnzeigeZuordnen();
        $stelleId = (int) $ergebnis->stelle()->getId();
        $this->baAnzeigeVerschwindet($stelleId);
        $seit = $this->stelle($stelleId)->getNichtMehrAusgeschriebenSeit()?->format('Y-m-d H:i:s');
        self::assertSame('2026-12-12 09:00:00', $seit);

        self::mockTime(new \DateTimeImmutable('2026-12-13 09:00:00', new \DateTimeZone('Europe/Berlin')));
        $annasSichtung = $this->hinzufuegen($anna, $this->angaben());
        $this->sichten()->stellenSichten([$stelleId]);

        $this->em()->clear();
        self::assertSame($seit, $this->stelle($stelleId)->getNichtMehrAusgeschriebenSeit()?->format('Y-m-d H:i:s'), 'für andere bleibt die Markierung samt Zeitpunkt');
        self::assertTrue($this->sichtung((int) $annasSichtung->getId())->getStellenansicht()->istAusgeschrieben());
        self::assertNull($this->sichtungVon($ben, $stelleId), 'keine neue Sichtung für Ben');
    }

    public function testZweiJobsuchendeMitManuellenAnzeigenAnDerselbenStelleSehenNurIhreEigene(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $ben = $this->jobsuchendenAnlegen('ben@example.org');

        $vonAnna = $this->hinzufuegen($anna, new StellenAngaben('Muster GmbH', 'PHP-Entwickler (m/w/d)', ['München'], 'Annas Text', 'https://example.org/anna'));
        $vonBen = $this->hinzufuegen($ben, new StellenAngaben('Muster', 'PHP-Entwickler', ['Penzberg'], 'Bens Text', 'https://example.org/ben'));

        self::assertSame($vonAnna->getStelle()->getId(), $vonBen->getStelle()->getId(), 'Zuordnen über den Fingerprint bleibt');
        $this->em()->clear();
        $fuerAnna = $this->sichtung((int) $vonAnna->getId())->getStellenansicht();
        $fuerBen = $this->sichtung((int) $vonBen->getId())->getStellenansicht();
        self::assertSame(['Muster GmbH', 'Annas Text', ['München'], ['https://example.org/anna']], self::kurz($fuerAnna));
        self::assertSame(['Muster', 'Bens Text', ['Penzberg'], ['https://example.org/ben']], self::kurz($fuerBen));
    }

    public function testEineSpaetereBeschreibungDerBaErsetztFuerDenErstellerSeineBekannteNicht(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $ben = $this->jobsuchendenAnlegen('ben@example.org');
        $stelleId = (int) $this->baAnzeigeZuordnen(beschreibung: null)->stelle()->getId();
        self::mockTime('+1 day');
        $annasSichtung = $this->hinzufuegen($anna, new StellenAngaben('Muster', 'PHP-Entwickler', ['München'], 'Text nur für Anna', null));
        self::assertSame($stelleId, $annasSichtung->getStelle()->getId());

        // Eine weitere BA-Anzeige derselben Stelle bringt später eine Beschreibung mit.
        self::mockTime('+1 day');
        $ergebnis = $this->baAnzeigeZuordnen('10001-1000000002-S', beschreibung: 'Beschreibung der BA');
        self::assertSame($stelleId, $ergebnis->stelle()->getId());

        $this->em()->clear();
        $stelle = $this->stelle($stelleId);
        self::assertSame('Beschreibung der BA', $stelle->getBeschreibung());
        self::assertSame('Beschreibung der BA', $stelle->fuer($this->jobsuchender($ben))->getBeschreibung(), 'für alle anderen die der BA');
        self::assertSame('Text nur für Anna', $stelle->fuer($this->jobsuchender($anna))->getBeschreibung(), 'ihre bekannte bleibt (§ 4.4)');
    }

    public function testEineManuelleAnzeigeVerlaengertDieNeunzigTageFuerAndereNicht(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $ben = $this->jobsuchendenAnlegen('ben@example.org');
        $this->suchprofilAnlegen($ben, 'PHP');
        $stelleId = (int) $this->baAnzeigeZuordnen()->stelle()->getId();
        $this->sichten()->stellenSichten([$stelleId]);
        $zuletztGesehen = $this->stelle($stelleId)->getZuletztGesehen();

        // Tag 80: Anna fügt dieselbe Stelle von Hand hinzu. Sie hängt an der bekannten Stelle.
        self::mockTime('+80 days');
        $annasSichtung = $this->hinzufuegen($anna, new StellenAngaben('Muster', 'PHP-Entwickler', ['München'], 'Text nur für Anna', null));
        self::assertSame($stelleId, $annasSichtung->getStelle()->getId());
        $this->em()->clear();
        self::assertEquals($zuletztGesehen, $this->stelle($stelleId)->getZuletztGesehen(), 'zuletzt gesehen zählt nur für Anzeigen anderer Quellen');

        // Tag 120: Die BA veröffentlicht die Stelle wieder, mehr als 90 Tage nach ihrer letzten Anzeige.
        self::mockTime('+40 days');
        $ergebnis = $this->baAnzeigeZuordnen('10001-1000000002-S');

        self::assertSame(ZuordnungsArt::NeueStelle, $ergebnis->art, 'Annas private Anzeige hält die Stelle für andere nicht frisch');
        self::assertNotSame($stelleId, $ergebnis->stelle()->getId());
    }

    public function testFuerDenErstellerZaehlenSeineEigenenManuellenAnzeigenInsNeunzigTageFenster(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $ben = $this->jobsuchendenAnlegen('ben@example.org');
        $stelleId = (int) $this->baAnzeigeZuordnen()->stelle()->getId();
        self::mockTime('+80 days');
        $erste = $this->hinzufuegen($anna, new StellenAngaben('Muster', 'PHP-Entwickler', ['München'], '', null));
        self::assertSame($stelleId, $erste->getStelle()->getId());

        // Tag 100: Für Anna wurde die Stelle vor 20 Tagen zuletzt gesehen (ihre Anzeige), für Ben vor 100.
        self::mockTime('+20 days');
        $zweite = $this->hinzufuegen($anna, new StellenAngaben('Muster', 'PHP-Entwickler', ['Penzberg'], '', null));
        $vonBen = $this->hinzufuegen($ben, new StellenAngaben('Muster', 'PHP-Entwickler', ['Penzberg'], '', null));

        self::assertSame($stelleId, $zweite->getStelle()->getId(), 'Annas eigene Anzeige zählt für sie');
        self::assertNotSame($stelleId, $vonBen->getStelle()->getId(), 'Annas Anzeige zählt für Ben nicht');
    }

    public function testTestlaufPrueftNurStellenDieDerJobsuchendeSehenDarfMitSeinenAngaben(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $ben = $this->jobsuchendenAnlegen('ben@example.org');
        // Nur Annas manuelle Anzeige
        $nurManuell = (int) $this->hinzufuegen($anna, new StellenAngaben('Privat AG', 'Symfony-Entwickler', [], 'Symfony', null))->getStelle()->getId();
        // BA-Stelle, an der Annas manuelle Anzeige „Symfony“ ergänzt
        $gemischt = (int) $this->baAnzeigeZuordnen(beschreibung: null)->stelle()->getId();
        $this->hinzufuegen($anna, new StellenAngaben('Muster', 'PHP-Entwickler', [], 'Symfony', null));
        // BA-Stelle, die verschwunden ist und nur noch Annas manuelle Anzeige hat
        $verschwunden = $this->baAnzeigeZuordnen('10001-1000000002-S', 'Java-Entwickler', null);
        $this->hinzufuegen($anna, new StellenAngaben('Muster GmbH', 'Java-Entwickler', [], 'Symfony', null));
        $this->baAnzeigeVerschwindet((int) $verschwunden->stelle()->getId());
        $this->em()->clear();

        $angaben = new SuchprofilAngaben();
        $angaben->name = 'Symfony';
        $angaben->keywords = ['Symfony'];
        $angaben->remoteModus = RemoteModus::Egal;
        $testlauf = self::getContainer()->get(Testlauf::class);

        $fuerAnna = iterator_to_array($testlauf->stellenPruefen($this->jobsuchender($anna), $angaben), false);
        $fuerBen = iterator_to_array($testlauf->stellenPruefen($this->jobsuchender($ben), $angaben), false);

        self::assertSame(
            [$nurManuell => true, $gemischt => true, (int) $verschwunden->stelle()->getId() => true],
            self::durchgekommen($fuerAnna),
            'Anna: alle drei sind für sie ausgeschrieben, „Symfony“ steht in ihren Anzeigen',
        );
        self::assertSame([$gemischt => false], self::durchgekommen($fuerBen), 'Ben: nur die BA-Stelle, ohne Annas Beschreibung');
        self::assertSame('Muster GmbH', $fuerBen[0]->firma);
    }

    public function testDasSichtenNachDemZuordnenGehtWeiterAnDenWorker(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');

        $sichtung = $this->hinzufuegen($anna, $this->angaben());

        $nachrichten = $this->asyncNachrichten(StellenSichten::class);
        self::assertCount(1, $nachrichten);
        self::assertSame([$sichtung->getStelle()->getId()], $nachrichten[0]->stellenIds);
    }

    /**
     * @param list<TestlaufStelle> $stellen
     *
     * @return array<int, bool>
     */
    private static function durchgekommen(array $stellen): array
    {
        $nachId = [];
        foreach ($stellen as $stelle) {
            $nachId[$stelle->stelleId] = $stelle->istDurchgekommen();
        }

        return $nachId;
    }

    /**
     * @return array{string, ?string, list<string>, list<?string>}
     */
    private static function kurz(Stellenansicht $ansicht): array
    {
        return [
            $ansicht->getFirma(),
            $ansicht->getBeschreibung(),
            self::orte($ansicht),
            array_map(static fn (Anzeige $a): ?string => $a->getUrl(), $ansicht->getAnzeigen()),
        ];
    }

    /**
     * @return list<string>
     */
    private static function orte(Stellenansicht $ansicht): array
    {
        return array_map(static fn (StellenOrt $ort): string => $ort->getLabel(), $ansicht->getOrte());
    }

    /**
     * @return list<string>
     */
    private static function quellen(Stellenansicht $ansicht): array
    {
        return array_map(static fn (Anzeige $anzeige): string => $anzeige->getQuelle(), $ansicht->getAnzeigen());
    }

    private function hinzufuegen(Jobsuchender $jobsuchender, StellenAngaben $angaben): Sichtung
    {
        $container = self::getContainer();

        return (new StelleHinzufuegen(
            new GeocoderAttrappe(Geocodierung::gefunden(47.7529, 11.3766)),
            $container->get(Zuordnung::class),
            $container->get(Sichten::class),
            $container->get(ManuellAufnehmen::class),
            $container->get(MessageBusInterface::class),
        ))->hinzufuegen($this->jobsuchender($jobsuchender), $angaben);
    }

    /**
     * @param list<string> $orte
     */
    private function angaben(array $orte = ['München'], ?string $url = null): StellenAngaben
    {
        return new StellenAngaben('Muster GmbH', 'PHP-Entwickler (m/w/d)', $orte, 'Wir suchen dich für Symfony.', $url);
    }

    private function baAnzeigeZuordnen(string $externeId = '10001-1000000001-S', string $titel = 'PHP-Entwickler (m/w/d)', ?string $beschreibung = 'Beschreibung der BA'): Zuordnungsergebnis
    {
        return self::getContainer()->get(Zuordnung::class)->zuordnen(new NormalisierteAnzeige(
            quelle: 'ba',
            externeId: $externeId,
            firma: 'Muster GmbH',
            titel: $titel,
            orte: [new NormalisierterOrt('Penzberg', '82377', 47.7529, 11.3766)],
            url: 'https://www.arbeitsagentur.de/jobsuche/jobdetail/'.$externeId,
            beschreibung: $beschreibung,
        ));
    }

    /**
     * Der Voll-Abgleich findet die BA-Anzeige der Stelle nicht mehr.
     */
    private function baAnzeigeVerschwindet(int $stelleId): void
    {
        $anzeigen = $this->em()->getRepository(Anzeige::class)->findBy(['stelle' => $stelleId, 'quelle' => 'ba']);
        self::assertCount(1, $anzeigen);
        self::getContainer()->get(VerschwundeneAnzeigen::class)->markieren($anzeigen);
    }

    private function suchprofilAnlegen(Jobsuchender $jobsuchender, string $keyword): void
    {
        $angaben = new SuchprofilAngaben();
        $angaben->name = 'Nur '.$keyword;
        $angaben->keywords = [$keyword];
        $angaben->remoteModus = RemoteModus::Egal;
        $suchprofil = new Suchprofil($this->jobsuchender($jobsuchender), new \DateTimeImmutable());
        $suchprofil->aendern($angaben, new \DateTimeImmutable());
        $this->em()->persist($suchprofil);
        $this->em()->flush();
    }

    /**
     * Der Jobsuchende, wie ihn der EntityManager gerade verwaltet (nach clear() neu geladen).
     */
    private function jobsuchender(Jobsuchender $jobsuchender): Jobsuchender
    {
        return $this->em()->find(Jobsuchender::class, $jobsuchender->getId()) ?? throw new \LogicException('Jobsuchender fehlt.');
    }

    private function stelle(int $id): Stelle
    {
        return $this->em()->find(Stelle::class, $id) ?? throw new \LogicException('Stelle fehlt.');
    }

    private function sichtung(int $id): Sichtung
    {
        return $this->em()->find(Sichtung::class, $id) ?? throw new \LogicException('Sichtung fehlt.');
    }

    private function sichtungVon(Jobsuchender $jobsuchender, int $stelleId): ?Sichtung
    {
        return $this->em()->getRepository(Sichtung::class)->findOneBy(['jobsuchender' => $jobsuchender->getId(), 'stelle' => $stelleId]);
    }

    private function sichten(): Sichten
    {
        return self::getContainer()->get(Sichten::class);
    }

    private function stellen(): StelleRepository
    {
        return self::getContainer()->get(StelleRepository::class);
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
