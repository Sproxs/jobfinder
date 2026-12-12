<?php

declare(strict_types=1);

namespace App\Tests\Service\Sichtung;

use App\Entity\Bewerbungsstand;
use App\Entity\Bewertung;
use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Entity\StandVerlauf;
use App\Entity\Stelle;
use App\Entity\Suchprofil;
use App\Message\TrefferBewerten;
use App\Repository\SichtungRepository;
use App\Repository\StelleRepository;
use App\Repository\SuchprofilRepository;
use App\Service\Bewertung\BewertungAnstossen;
use App\Service\Bewertung\Bewertungsantwort;
use App\Service\Sichtung\Sichten;
use App\Service\Sichtung\Suchprofilpruefung;
use App\Service\Suchprofil\SuchprofilAngaben;
use App\Tests\AsyncNachrichten;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

final class SichtenTest extends KernelTestCase
{
    use AsyncNachrichten;
    use JobsuchendeAnlegen;
    use TestzustandZuruecksetzen;

    private const string JETZT = '2026-11-28 10:00:00';

    private MockClock $uhr;

    protected function setUp(): void
    {
        $this->uhr = new MockClock(self::JETZT);
    }

    public function testSpeichertBestandeneSuchprofileUndFiltergruendeProGescheitertemSuchprofil(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('a@example.org');
        $php = $this->suchprofilAnlegen($jobsuchender, 'PHP', ['PHP']);
        $java = $this->suchprofilAnlegen($jobsuchender, 'Java', ['Java']);
        $ohneSenior = $this->suchprofilAnlegen($jobsuchender, 'PHP ohne Senior', ['PHP'], ['Senior']);
        $this->suchprofilAnlegen($jobsuchender, 'Inaktiv', ['Go'], [], aktiv: false);
        $stelle = $this->stelleAnlegen('Senior PHP Developer');

        $bilanz = $this->sichten()->alleSichten($jobsuchender);

        self::assertSame([1, 1, 0], [$bilanz->sichtungen, $bilanz->neueTreffer, $bilanz->zurueckgefallen]);
        $sichtung = $this->sichtungVon($jobsuchender, $stelle);
        self::assertTrue($sichtung->istTreffer());
        self::assertSame([$php->getId()], $sichtung->getBestandeneSuchprofile());
        self::assertSame(
            [
                ['suchprofil_id' => $java->getId(), 'suchprofil' => 'Java', 'gruende' => ['Kein Keyword in Titel oder Beschreibung']],
                ['suchprofil_id' => $ohneSenior->getId(), 'suchprofil' => 'PHP ohne Senior', 'gruende' => ['Ausschluss-Keyword „Senior“ im Titel']],
            ],
            $sichtung->getFiltergruende(),
        );
        self::assertSame(Bewerbungsstand::Neu, $sichtung->getBewerbungsstand());
        self::assertEquals(new \DateTimeImmutable(self::JETZT), $sichtung->getTrefferSeit());
        self::assertEquals(new \DateTimeImmutable(self::JETZT), $sichtung->getGesichtetAm());
        self::assertCount(1, $sichtung->getVerlauf());
        self::assertNull($sichtung->getVerlauf()[0]->getVon());
        self::assertSame(Bewerbungsstand::Neu, $sichtung->getVerlauf()[0]->getNach());
    }

    public function testOhneBestandenesAktivesSuchprofilKeinTreffer(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('a@example.org');
        $this->suchprofilAnlegen($jobsuchender, 'Java', ['Java']);
        $this->suchprofilAnlegen($jobsuchender, 'Inaktiv', ['PHP'], [], aktiv: false);
        $stelle = $this->stelleAnlegen('PHP-Entwickler');

        $bilanz = $this->sichten()->alleSichten($jobsuchender);

        self::assertSame([1, 0, 0], [$bilanz->sichtungen, $bilanz->neueTreffer, $bilanz->zurueckgefallen]);
        $sichtung = $this->sichtungVon($jobsuchender, $stelle);
        self::assertFalse($sichtung->istTreffer());
        self::assertSame([], $sichtung->getBestandeneSuchprofile());
        self::assertCount(1, $sichtung->getFiltergruende());
        self::assertNull($sichtung->getBewerbungsstand());
        self::assertSame([], $sichtung->getVerlauf());
    }

    public function testJobsuchenderOhneAktiveSuchprofileBekommtSichtungenOhneTreffer(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('a@example.org');
        $stelle = $this->stelleAnlegen('PHP-Entwickler');

        $bilanz = $this->sichten()->alleSichten($jobsuchender);

        self::assertSame([1, 0, 0], [$bilanz->sichtungen, $bilanz->neueTreffer, $bilanz->zurueckgefallen]);
        $sichtung = $this->sichtungVon($jobsuchender, $stelle);
        self::assertFalse($sichtung->istTreffer());
        self::assertSame([], $sichtung->getFiltergruende());
    }

    public function testSichtetJedenJobsuchendenGetrenntUndNurMitEigenenSuchprofilen(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $bert = $this->jobsuchendenAnlegen('bert@example.org');
        $this->suchprofilAnlegen($anna, 'PHP', ['PHP']);
        $this->suchprofilAnlegen($bert, 'Java', ['Java']);
        $stelle = $this->stelleAnlegen('PHP-Entwickler');

        $this->sichten()->alleSichten($anna);
        $this->sichten()->alleSichten($bert);

        self::assertTrue($this->sichtungVon($anna, $stelle)->istTreffer());
        self::assertFalse($this->sichtungVon($bert, $stelle)->istTreffer());
        self::assertCount(2, $this->em()->getRepository(Sichtung::class)->findAll());
    }

    public function testNeuesSichtenAendertDieVorhandeneSichtungStattEineZweiteAnzulegen(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('a@example.org');
        $suchprofil = $this->suchprofilAnlegen($jobsuchender, 'PHP', ['PHP']);
        $stelle = $this->stelleAnlegen('PHP-Entwickler');
        $this->sichten()->alleSichten($jobsuchender);

        $this->keywordsAendern($suchprofil, ['Java']);
        $this->uhr->modify('+1 day');
        $bilanz = $this->sichten()->alleSichten($jobsuchender);

        self::assertSame([1, 0, 1], [$bilanz->sichtungen, $bilanz->neueTreffer, $bilanz->zurueckgefallen]);
        self::assertCount(1, $this->em()->getRepository(Sichtung::class)->findAll());
        $sichtung = $this->sichtungVon($jobsuchender, $stelle);
        self::assertFalse($sichtung->istTreffer());
        self::assertSame(Bewerbungsstand::Neu, $sichtung->getBewerbungsstand());
        self::assertCount(1, $sichtung->getVerlauf());
        self::assertEquals(new \DateTimeImmutable('2026-11-29 10:00:00'), $sichtung->getGesichtetAm());

        $this->keywordsAendern($suchprofil, ['PHP']);
        $bilanz = $this->sichten()->alleSichten($jobsuchender);

        self::assertSame([1, 1, 0], [$bilanz->sichtungen, $bilanz->neueTreffer, $bilanz->zurueckgefallen]);
        self::assertTrue($this->sichtungVon($jobsuchender, $stelle)->istTreffer());
    }

    public function testSichtetNichtMehrAusgeschriebeneStellenNurAlsTrefferAbInteressant(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('a@example.org');
        $suchprofil = $this->suchprofilAnlegen($jobsuchender, 'PHP', ['PHP']);
        $ausgeschrieben = $this->stelleAnlegen('PHP-Entwickler');
        $wegNeu = $this->stelleAnlegen('PHP-Entwickler Neu');
        $wegInteressant = $this->stelleAnlegen('PHP-Entwickler Interessant');
        $wegNieGesichtet = $this->stelleAnlegen('PHP-Entwickler nie gesichtet', ausgeschrieben: false);
        $this->sichten()->alleSichten($jobsuchender);
        $this->sichtungVon($jobsuchender, $wegInteressant)->standWechseln(Bewerbungsstand::Interessant, new \DateTimeImmutable(self::JETZT));
        foreach ([$wegNeu, $wegInteressant] as $stelle) {
            $this->em()->find(Stelle::class, $stelle->getId())?->alsNichtMehrAusgeschriebenMarkieren(new \DateTimeImmutable(self::JETZT));
        }
        $this->em()->flush();

        $this->keywordsAendern($suchprofil, ['Java']);
        $this->uhr->modify('+1 day');
        $bilanz = $this->sichten()->alleSichten($jobsuchender);

        // Gesichtet: die ausgeschriebene Stelle (fällt zurück) und der Treffer ab „Interessant“ (bleibt)
        self::assertSame([2, 0, 1], [$bilanz->sichtungen, $bilanz->neueTreffer, $bilanz->zurueckgefallen]);
        self::assertFalse($this->sichtungVon($jobsuchender, $ausgeschrieben)->istTreffer());
        $interessant = $this->sichtungVon($jobsuchender, $wegInteressant);
        self::assertTrue($interessant->istTreffer());
        self::assertFalse($interessant->erfuelltSuchprofile());
        self::assertEquals(new \DateTimeImmutable('2026-11-29 10:00:00'), $interessant->getGesichtetAm());
        // Nicht gesichtet: der Treffer bei „Neu“ einer nicht mehr ausgeschriebenen Stelle bleibt, wie er war
        $neu = $this->sichtungVon($jobsuchender, $wegNeu);
        self::assertTrue($neu->istTreffer());
        self::assertEquals(new \DateTimeImmutable(self::JETZT), $neu->getGesichtetAm());
        self::assertNull($this->em()->getRepository(Sichtung::class)->findOneBy(['stelle' => $wegNieGesichtet->getId()]));
    }

    public function testVieleStellenInMehrerenPortionen(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('a@example.org');
        $this->suchprofilAnlegen($jobsuchender, 'PHP', ['PHP']);
        for ($i = 1; $i <= 250; ++$i) {
            $stelle = new Stelle('Firma '.$i, 0 === $i % 2 ? 'PHP-Entwickler' : 'Java-Entwickler', new \DateTimeImmutable(self::JETZT));
            $this->em()->persist($stelle);
        }
        $this->em()->flush();

        $bilanz = $this->sichten()->alleSichten($jobsuchender);

        self::assertSame([250, 125, 0], [$bilanz->sichtungen, $bilanz->neueTreffer, $bilanz->zurueckgefallen]);
        self::assertSame(250, $this->em()->getRepository(Sichtung::class)->count([]));
        self::assertSame(125, $this->em()->getRepository(Sichtung::class)->count(['istTreffer' => true]));
    }

    public function testEineSichtungProJobsuchendemUndStelle(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('a@example.org');
        $stelle = $this->stelleAnlegen('PHP-Entwickler');
        $am = new \DateTimeImmutable(self::JETZT);
        $this->em()->persist(new Sichtung($jobsuchender, $stelle, $am));
        $this->em()->persist(new Sichtung($jobsuchender, $stelle, $am));

        $this->expectException(UniqueConstraintViolationException::class);
        $this->em()->flush();
    }

    public function testVerlaufWirdMitGespeichertUndGeladen(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('a@example.org');
        $this->suchprofilAnlegen($jobsuchender, 'PHP', ['PHP']);
        $stelle = $this->stelleAnlegen('PHP-Entwickler');
        $this->sichten()->alleSichten($jobsuchender);
        $this->sichtungVon($jobsuchender, $stelle)->standWechseln(Bewerbungsstand::Gespraech, new \DateTimeImmutable('2026-11-29 08:00:00'));
        $this->em()->flush();
        $this->em()->clear();

        $sichtung = $this->sichtungVon($jobsuchender, $stelle);

        self::assertSame(Bewerbungsstand::Gespraech, $sichtung->getBewerbungsstand());
        self::assertEquals(new \DateTimeImmutable('2026-11-29 08:00:00'), $sichtung->getStandGeaendertAm());
        self::assertSame(
            [[null, Bewerbungsstand::Neu], [Bewerbungsstand::Neu, Bewerbungsstand::Gespraech]],
            array_map(static fn ($e): array => [$e->getVon(), $e->getNach()], $sichtung->getVerlauf()),
        );
    }

    public function testSpeichertEntfernungUndOrtsgrund(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('a@example.org');
        $this->wohnortSetzen($jobsuchender, 'Augsburg', 48.3705449, 10.8979522);
        $nah = $this->suchprofilAnlegen($jobsuchender, 'Nah', ['PHP']);
        $stelle = $this->stelleAnlegen('PHP-Entwickler');
        $stelle->ortHinzufuegen('München', '81673', 48.132639, 11.615427);
        $this->em()->flush();

        $this->sichten()->alleSichten($jobsuchender);
        $this->em()->clear();

        $sichtung = $this->sichtungVon($jobsuchender, $stelle);
        self::assertFalse($sichtung->istTreffer());
        self::assertSame(59, $sichtung->getEntfernungKm());
        self::assertFalse($sichtung->istOrtOhneKoordinaten());
        self::assertSame(
            [['suchprofil_id' => $nah->getId(), 'suchprofil' => 'Nah', 'gruende' => ['59 km entfernt (Umkreis 30 km), Arbeitsmodell unbekannt']]],
            $sichtung->getFiltergruende(),
        );
    }

    public function testPrueftGehaltVermittlerFirmenUndBranchenMitDenTextmusternAusDerKonfiguration(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('a@example.org');
        $streng = $this->suchprofilAnlegen($jobsuchender, 'Streng', ['PHP']);
        $angaben = SuchprofilAngaben::aus($streng);
        $angaben->mindestgehalt = 50_000;
        $angaben->vermittlerAusschliessen = true;
        $angaben->ausgeschlosseneFirmen = ['Beispiel'];
        $angaben->ausgeschlosseneBranchen = ['personaldienstleistungen'];
        $streng->aendern($angaben, new \DateTimeImmutable(self::JETZT));
        $locker = $this->suchprofilAnlegen($jobsuchender, 'Locker', ['PHP']);
        $stelle = $this->stelleAnlegen('PHP-Entwickler');
        $stelle->setBeschreibung('Für unseren Kunden in Augsburg suchen wir dich.');
        $stelle->setBranche('Personaldienstleistungen');
        $stelle->setGehalt(38_000, 38_000);
        $this->em()->flush();

        $this->sichten()->alleSichten($jobsuchender);
        $this->em()->clear();

        $sichtung = $this->sichtungVon($jobsuchender, $stelle);
        self::assertTrue($sichtung->istTreffer());
        self::assertSame([$locker->getId()], $sichtung->getBestandeneSuchprofile());
        self::assertSame(
            [[
                'suchprofil_id' => $streng->getId(),
                'suchprofil' => 'Streng',
                'gruende' => [
                    'Gehalt 38.000 € unter Minimum 50.000 €',
                    'Vermittlerstelle (Textmuster „für unseren Kunden“)',
                    'Firma „Beispiel“ ausgeschlossen',
                    'Branche „personaldienstleistungen“ ausgeschlossen',
                ],
            ]],
            $sichtung->getFiltergruende(),
        );
    }

    public function testStelleOhneKoordinatenGiltAlsImUmkreis(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('a@example.org');
        $this->wohnortSetzen($jobsuchender, 'Augsburg', 48.3705449, 10.8979522);
        $this->suchprofilAnlegen($jobsuchender, 'Nah', ['PHP']);
        $stelle = $this->stelleAnlegen('PHP-Entwickler');
        $stelle->ortHinzufuegen('Hamburg', null, null, null);
        $this->em()->flush();

        $this->sichten()->alleSichten($jobsuchender);
        $this->em()->clear();

        $sichtung = $this->sichtungVon($jobsuchender, $stelle);
        self::assertTrue($sichtung->istTreffer());
        self::assertNull($sichtung->getEntfernungKm());
        self::assertTrue($sichtung->istOrtOhneKoordinaten());
    }

    public function testNeuerTrefferGehtZumBewertenAnDenWorker(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('a@example.org');
        $this->suchprofilAnlegen($jobsuchender, 'PHP', ['PHP']);
        $php = $this->stelleAnlegen('PHP-Entwickler');
        $this->stelleAnlegen('Java-Entwickler');

        $this->sichten()->alleSichten($jobsuchender);

        self::assertSame([$this->sichtungVon($jobsuchender, $php)->getId()], $this->zuBewerten());
    }

    public function testBleibtEinTrefferTrefferGehtKeineWeitereMessage(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('a@example.org');
        $this->suchprofilAnlegen($jobsuchender, 'PHP', ['PHP']);
        $php = $this->stelleAnlegen('PHP-Entwickler');
        $this->sichten()->alleSichten($jobsuchender);

        $this->sichten()->alleSichten($jobsuchender);

        self::assertSame([$this->sichtungVon($jobsuchender, $php)->getId()], $this->zuBewerten(), 'nur die vom ersten Sichten');
    }

    public function testWiederTrefferOhneBewertungGehtErneutZumBewerten(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('a@example.org');
        $suchprofil = $this->suchprofilAnlegen($jobsuchender, 'PHP', ['PHP']);
        $stelle = $this->stelleAnlegen('PHP-Entwickler');
        $this->sichten()->alleSichten($jobsuchender);
        $this->keywordsAendern($suchprofil, ['Java']);
        $this->sichten()->alleSichten($jobsuchender);

        $this->keywordsAendern($suchprofil, ['PHP']);
        $this->sichten()->alleSichten($jobsuchender);

        $id = $this->sichtungVon($jobsuchender, $stelle)->getId();
        self::assertSame([$id, $id], $this->zuBewerten(), 'beim ersten Mal und wieder als Treffer, weil noch keine Bewertung da ist');
    }

    public function testWiederTrefferMitBewertungWirdNichtErneutBewertet(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('a@example.org');
        $suchprofil = $this->suchprofilAnlegen($jobsuchender, 'PHP', ['PHP']);
        $stelle = $this->stelleAnlegen('PHP-Entwickler');
        $this->sichten()->alleSichten($jobsuchender);
        $this->bewertungAnlegen($this->sichtungVon($jobsuchender, $stelle));
        $this->keywordsAendern($suchprofil, ['Java']);
        $this->sichten()->alleSichten($jobsuchender);

        $this->keywordsAendern($suchprofil, ['PHP']);
        $bilanz = $this->sichten()->alleSichten($jobsuchender);

        self::assertSame(1, $bilanz->neueTreffer, 'wieder Treffer');
        self::assertSame([$this->sichtungVon($jobsuchender, $stelle)->getId()], $this->zuBewerten(), 'nur die vom ersten Sichten');
    }

    public function testStellenSichtenSchicktNeueTrefferAllerJobsuchendenZumBewerten(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $bert = $this->jobsuchendenAnlegen('bert@example.org');
        $this->suchprofilAnlegen($anna, 'PHP', ['PHP']);
        $this->suchprofilAnlegen($bert, 'PHP', ['PHP']);
        $php = $this->stelleAnlegen('PHP-Entwickler');
        $java = $this->stelleAnlegen('Java-Entwickler');

        $this->sichten()->stellenSichten([(int) $php->getId(), (int) $java->getId()]);

        self::assertSame([$this->sichtungVon($anna, $php)->getId(), $this->sichtungVon($bert, $php)->getId()], $this->zuBewerten());
    }

    public function testStellenSichtenInPortionenSchicktJedenNeuenTrefferGenauEinmal(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('a@example.org');
        $this->suchprofilAnlegen($jobsuchender, 'PHP', ['PHP']);
        $ids = [];
        for ($i = 1; $i <= 250; ++$i) {
            $stelle = new Stelle('Firma '.$i, 0 === $i % 2 ? 'PHP-Entwickler' : 'Java-Entwickler', new \DateTimeImmutable(self::JETZT));
            $this->em()->persist($stelle);
            $this->em()->flush();
            $ids[] = (int) $stelle->getId();
        }

        $this->sichten()->stellenSichten($ids);

        $treffer = array_map(
            static fn (Sichtung $sichtung): int => (int) $sichtung->getId(),
            $this->em()->getRepository(Sichtung::class)->findBy(['istTreffer' => true], ['id' => 'ASC']),
        );
        self::assertCount(125, $treffer);
        self::assertSame($treffer, $this->zuBewerten());
    }

    public function testStellenSichtenSichtetNurDieseStellenFuerJobsuchendeMitAktivemSuchprofil(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $bert = $this->jobsuchendenAnlegen('bert@example.org');
        $this->jobsuchendenAnlegen('carla@example.org');
        $this->suchprofilAnlegen($anna, 'PHP', ['PHP']);
        $this->suchprofilAnlegen($bert, 'Inaktiv', ['PHP'], aktiv: false);
        $php = $this->stelleAnlegen('PHP-Entwickler');
        $java = $this->stelleAnlegen('Java-Entwickler');
        $nichtGeaendert = $this->stelleAnlegen('PHP-Entwickler Backend');

        $bilanz = $this->sichten()->stellenSichten([(int) $php->getId(), (int) $java->getId()]);

        self::assertSame([2, 1, 0], [$bilanz->sichtungen, $bilanz->neueTreffer, $bilanz->zurueckgefallen]);
        self::assertTrue($this->sichtungVon($anna, $php)->istTreffer());
        self::assertFalse($this->sichtungVon($anna, $java)->istTreffer());
        $repository = $this->em()->getRepository(Sichtung::class);
        self::assertSame(2, $repository->count([]));
        self::assertNull($repository->findOneBy(['stelle' => $nichtGeaendert->getId()]));
    }

    public function testStellenSichtenFolgtDenRegelnBeimNeuenSichten(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('a@example.org');
        $suchprofil = $this->suchprofilAnlegen($jobsuchender, 'PHP', ['PHP']);
        $neu = $this->stelleAnlegen('PHP-Entwickler');
        $interessant = $this->stelleAnlegen('PHP-Entwicklerin');
        $ids = [(int) $neu->getId(), (int) $interessant->getId()];
        $this->sichten()->stellenSichten($ids);
        $this->sichtungVon($jobsuchender, $interessant)->standWechseln(Bewerbungsstand::Interessant, new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();

        $this->keywordsAendern($suchprofil, ['Java']);
        $this->uhr->modify('+1 day');
        $bilanz = $this->sichten()->stellenSichten($ids);

        self::assertSame([2, 0, 1], [$bilanz->sichtungen, $bilanz->neueTreffer, $bilanz->zurueckgefallen]);
        $zurueckgefallen = $this->sichtungVon($jobsuchender, $neu);
        self::assertFalse($zurueckgefallen->istTreffer());
        self::assertSame(Bewerbungsstand::Neu, $zurueckgefallen->getBewerbungsstand());
        $geblieben = $this->sichtungVon($jobsuchender, $interessant);
        self::assertTrue($geblieben->istTreffer());
        self::assertFalse($geblieben->erfuelltSuchprofile());
        self::assertEquals(new \DateTimeImmutable('2026-11-29 10:00:00'), $geblieben->getGesichtetAm());
    }

    public function testStellenSichtenZweimalErgibtKeineDoppeltenSichtungenUndVerlaufseintraege(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('a@example.org');
        $this->suchprofilAnlegen($jobsuchender, 'PHP', ['PHP']);
        $stelle = $this->stelleAnlegen('PHP-Entwickler');

        $this->sichten()->stellenSichten([(int) $stelle->getId()]);
        $bilanz = $this->sichten()->stellenSichten([(int) $stelle->getId(), (int) $stelle->getId()]);

        self::assertSame([1, 0, 0], [$bilanz->sichtungen, $bilanz->neueTreffer, $bilanz->zurueckgefallen]);
        self::assertSame(1, $this->em()->getRepository(Sichtung::class)->count([]));
        self::assertSame(1, $this->em()->getRepository(StandVerlauf::class)->count([]));
        self::assertEquals(new \DateTimeImmutable(self::JETZT), $this->sichtungVon($jobsuchender, $stelle)->getTrefferSeit());
    }

    public function testStellenSichtenUeberspringtUnbekannteStellen(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('a@example.org');
        $this->suchprofilAnlegen($jobsuchender, 'PHP', ['PHP']);
        $stelle = $this->stelleAnlegen('PHP-Entwickler');

        $bilanz = $this->sichten()->stellenSichten([(int) $stelle->getId() + 1000, (int) $stelle->getId()]);

        self::assertSame(1, $bilanz->sichtungen);
        self::assertTrue($this->sichtungVon($jobsuchender, $stelle)->istTreffer());
    }

    public function testStellenSichtenOhneJobsuchendeMitAktivemSuchprofilSichtetNichts(): void
    {
        $this->jobsuchendenAnlegen('a@example.org');
        $stelle = $this->stelleAnlegen('PHP-Entwickler');

        $bilanz = $this->sichten()->stellenSichten([(int) $stelle->getId()]);

        self::assertSame(0, $bilanz->sichtungen);
        self::assertSame(0, $this->em()->getRepository(Sichtung::class)->count([]));
    }

    public function testStellenSichtenInMehrerenPortionen(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('a@example.org');
        $this->suchprofilAnlegen($jobsuchender, 'PHP', ['PHP']);
        $ids = [];
        for ($i = 1; $i <= 250; ++$i) {
            $stelle = new Stelle('Firma '.$i, 0 === $i % 2 ? 'PHP-Entwickler' : 'Java-Entwickler', new \DateTimeImmutable(self::JETZT));
            $this->em()->persist($stelle);
            $this->em()->flush();
            $ids[] = (int) $stelle->getId();
        }

        $bilanz = $this->sichten()->stellenSichten($ids);

        self::assertSame([250, 125, 0], [$bilanz->sichtungen, $bilanz->neueTreffer, $bilanz->zurueckgefallen]);
        self::assertSame(250, $this->em()->getRepository(Sichtung::class)->count(['jobsuchender' => $jobsuchender->getId()]));
    }

    /**
     * Angaben „aus Text“ einer Bewertung werden nur angezeigt (Konzept § 4.6, ADR 0002): Weder Gehalt noch
     * Arbeitsmodell aus dem Text ändern das Ergebnis einer Sichtung.
     */
    public function testAngabenAusTextAendernKeineSichtung(): void
    {
        $jobsuchender = $this->jobsuchendenAnlegen('a@example.org');
        $suchprofil = $this->suchprofilAnlegen($jobsuchender, 'PHP', ['PHP']);
        $angaben = SuchprofilAngaben::aus($suchprofil);
        $angaben->mindestgehalt = 60000;
        $suchprofil->aendern($angaben, new \DateTimeImmutable(self::JETZT));
        // Gehalt der Quelle unter dem Mindestgehalt, laut Text darüber: bleibt gescheitert.
        $zuWenig = $this->stelleAnlegen('PHP-Entwickler, zu wenig');
        $zuWenig->setGehalt(40000, 45000);
        // Gehalt der Quelle unbekannt, laut Text darunter: bleibt Treffer.
        $unbekannt = $this->stelleAnlegen('PHP-Entwickler, Gehalt unbekannt');
        $this->em()->flush();
        $this->sichten()->alleSichten($jobsuchender);
        $gescheitert = $this->sichtungVon($jobsuchender, $zuWenig);
        $treffer = $this->sichtungVon($jobsuchender, $unbekannt);
        self::assertFalse($gescheitert->istTreffer());
        self::assertTrue($treffer->istTreffer());
        $vorher = [$gescheitert->getFiltergruende(), $treffer->getBestandeneSuchprofile()];

        $this->bewertungAnlegen($gescheitert, ['gehalt_min' => 90000, 'gehalt_max' => 95000, 'arbeitsmodell' => 'remote']);
        $this->bewertungAnlegen($treffer, ['gehalt_min' => 30000, 'gehalt_max' => 35000, 'arbeitsmodell' => 'vor_ort']);
        $this->uhr->modify('+1 hour');
        $this->sichten()->alleSichten($jobsuchender);
        $this->em()->clear();

        $gescheitert = $this->sichtungVon($jobsuchender, $zuWenig);
        $treffer = $this->sichtungVon($jobsuchender, $unbekannt);
        self::assertFalse($gescheitert->istTreffer());
        self::assertTrue($treffer->istTreffer());
        self::assertSame($vorher, [$gescheitert->getFiltergruende(), $treffer->getBestandeneSuchprofile()]);
    }

    private function sichten(): Sichten
    {
        $container = self::getContainer();

        return new Sichten(
            $this->em(),
            $container->get(SichtungRepository::class),
            $container->get(StelleRepository::class),
            $container->get(SuchprofilRepository::class),
            $this->uhr,
            $container->get(Suchprofilpruefung::class),
            $container->get(BewertungAnstossen::class),
        );
    }

    /**
     * @return list<int> IDs der Sichtungen aus den TrefferBewerten-Messages im Transport async, aufsteigend
     */
    private function zuBewerten(): array
    {
        $ids = array_map(static fn (TrefferBewerten $nachricht): int => $nachricht->sichtungId, $this->asyncNachrichten(TrefferBewerten::class));
        sort($ids);

        return $ids;
    }

    /**
     * @param array<string, mixed> $ausText Angaben aus dem Text wie in der Antwort des LLM
     */
    private function bewertungAnlegen(Sichtung $sichtung, array $ausText = []): void
    {
        $antwort = Bewertungsantwort::pruefen(['score' => 70, 'begruendung' => 'Passt.', 'pro' => [], 'contra' => [], 'datengrundlage' => 'gut', 'aus_text' => $ausText]);
        $this->em()->persist(new Bewertung($sichtung, $antwort, 'claude-haiku-5-5', 1, new \DateTimeImmutable(self::JETZT)));
        $this->em()->flush();
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private function sichtungVon(Jobsuchender $jobsuchender, Stelle $stelle): Sichtung
    {
        $sichtung = self::getContainer()->get(SichtungRepository::class)->findOneBy(['jobsuchender' => $jobsuchender->getId(), 'stelle' => $stelle->getId()]);
        self::assertInstanceOf(Sichtung::class, $sichtung);

        return $sichtung;
    }

    /**
     * @param list<string> $keywords
     * @param list<string> $ausschlussKeywords
     */
    private function suchprofilAnlegen(Jobsuchender $jobsuchender, string $name, array $keywords, array $ausschlussKeywords = [], bool $aktiv = true): Suchprofil
    {
        $angaben = new SuchprofilAngaben();
        $angaben->name = $name;
        $angaben->aktiv = $aktiv;
        $angaben->keywords = $keywords;
        $angaben->ausschlussKeywords = $ausschlussKeywords;
        $angaben->umkreisKm = 30;
        $suchprofil = new Suchprofil($jobsuchender, new \DateTimeImmutable(self::JETZT));
        $suchprofil->aendern($angaben, new \DateTimeImmutable(self::JETZT));
        $this->em()->persist($suchprofil);
        $this->em()->flush();

        return $suchprofil;
    }

    /**
     * @param list<string> $keywords
     */
    private function keywordsAendern(Suchprofil $suchprofil, array $keywords): void
    {
        $geladen = $this->em()->find(Suchprofil::class, $suchprofil->getId());
        self::assertInstanceOf(Suchprofil::class, $geladen);
        $angaben = SuchprofilAngaben::aus($geladen);
        $angaben->keywords = $keywords;
        $geladen->aendern($angaben, new \DateTimeImmutable(self::JETZT));
        $this->em()->flush();
    }

    private function stelleAnlegen(string $titel, bool $ausgeschrieben = true): Stelle
    {
        $stelle = new Stelle('Beispiel GmbH', $titel, new \DateTimeImmutable(self::JETZT));
        if (!$ausgeschrieben) {
            $stelle->alsNichtMehrAusgeschriebenMarkieren(new \DateTimeImmutable(self::JETZT));
        }
        $this->em()->persist($stelle);
        $this->em()->flush();

        return $stelle;
    }
}
