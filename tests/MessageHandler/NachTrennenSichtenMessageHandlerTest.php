<?php

declare(strict_types=1);

namespace App\Tests\MessageHandler;

use App\Entity\Anzeige;
use App\Entity\Bewerbungsstand;
use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Entity\Stelle;
use App\Entity\Suchprofil;
use App\Message\NachTrennenSichten;
use App\Message\TrefferBewerten;
use App\MessageHandler\NachTrennenSichtenMessageHandler;
use App\Service\Ba\BaNormalisierung;
use App\Service\Sichtung\Sichtungsergebnis;
use App\Service\Suchprofil\SuchprofilAngaben;
use App\Service\Zuordnung\NormalisierteAnzeige;
use App\Service\Zuordnung\Trennen;
use App\Service\Zuordnung\Zuordnung;
use App\Tests\AsyncNachrichten;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Sichten nach dem Trennen (Konzept § 4.4 Punkt 3, #233): die alte Stelle nach den Regeln fürs neue Sichten, die
 * neue wie eine neu angelegte.
 */
final class NachTrennenSichtenMessageHandlerTest extends KernelTestCase
{
    use AsyncNachrichten;
    use ClockSensitiveTrait;
    use JobsuchendeAnlegen;
    use TestzustandZuruecksetzen;

    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime(new \DateTimeImmutable('2026-12-01 08:00:00'));
    }

    public function testAlteStelleWirdNeuGesichtetUndDieNeueFuerAlleMitStandNeu(): void
    {
        $admin = $this->jobsuchendenAnlegen('admin@example.org', istAdmin: true);
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $bert = $this->jobsuchendenAnlegen('bert@example.org');
        $this->suchprofilAnlegen($anna, ['Symfony']);
        $this->suchprofilAnlegen($bert, ['Symfony']);
        $this->baZuordnen('A-1', null);
        $b = $this->baZuordnen('A-2', 'Wir arbeiten mit Symfony.');
        $alt = $b->getStelle();
        $annasTreffer = $this->trefferAnlegen($anna, $alt, Bewerbungsstand::Neu);
        $bertsTreffer = $this->trefferAnlegen($bert, $alt, Bewerbungsstand::Interessant);
        $neu = self::getContainer()->get(Trennen::class)->trennen($b, $admin);
        $nachricht = new NachTrennenSichten((int) $alt->getId(), (int) $neu->getId());
        self::mockTime(new \DateTimeImmutable('2026-12-02 08:00:00'));

        $this->handler()($nachricht);

        // Alte Stelle ohne „Symfony“: Annas Treffer bei „Neu“ fällt zurück, Berts ab „Interessant“ bleibt Treffer
        $annasTreffer = $this->sichtung($annasTreffer->getId());
        self::assertFalse($annasTreffer->istTreffer());
        self::assertSame(Bewerbungsstand::Neu, $annasTreffer->getBewerbungsstand());
        $bertsTreffer = $this->sichtung($bertsTreffer->getId());
        self::assertTrue($bertsTreffer->istTreffer());
        self::assertSame(Bewerbungsstand::Interessant, $bertsTreffer->getBewerbungsstand());
        self::assertFalse($bertsTreffer->erfuelltSuchprofile());
        self::assertEquals(new \DateTimeImmutable('2026-12-02 08:00:00'), $bertsTreffer->getGesichtetAm());

        // Neue Stelle: frisch gesichtet, Treffer starten bei „Neu“ und gehen zum Bewerten
        $neueTreffer = $this->em()->getRepository(Sichtung::class)->findBy(['stelle' => $neu->getId()], ['id' => 'ASC']);
        self::assertSame(
            [[$anna->getId(), true, Bewerbungsstand::Neu], [$bert->getId(), true, Bewerbungsstand::Neu]],
            array_map(static fn (Sichtung $s): array => [$s->getJobsuchender()->getId(), $s->istTreffer(), $s->getBewerbungsstand()], $neueTreffer),
        );
        self::assertEqualsCanonicalizing(
            array_map(static fn (Sichtung $s): ?int => $s->getId(), $neueTreffer),
            array_map(static fn (TrefferBewerten $t): int => $t->sichtungId, $this->asyncNachrichten(TrefferBewerten::class)),
        );

        // Eine wiederholte Message ändert nichts mehr
        $this->handler()($nachricht);
        self::assertCount(4, $this->em()->getRepository(Sichtung::class)->findAll());
    }

    public function testTrefferAbInteressantWerdenNeuBerechnetAuchWennDieAlteStelleNichtMehrAusgeschriebenIst(): void
    {
        $admin = $this->jobsuchendenAnlegen('admin@example.org', istAdmin: true);
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $bert = $this->jobsuchendenAnlegen('bert@example.org');
        $this->suchprofilAnlegen($anna, ['Symfony']);
        $this->suchprofilAnlegen($bert, ['Symfony']);
        $a = $this->baZuordnen('A-1', null);
        $b = $this->baZuordnen('A-2', 'Wir arbeiten mit Symfony.');
        $a->alsVerschwundenMarkieren(new \DateTimeImmutable('2026-12-01 09:00:00'));
        $alt = $b->getStelle();
        $annasTreffer = $this->trefferAnlegen($anna, $alt, Bewerbungsstand::Neu);
        $bertsTreffer = $this->trefferAnlegen($bert, $alt, Bewerbungsstand::Interessant);
        $neu = self::getContainer()->get(Trennen::class)->trennen($b, $admin);
        self::mockTime(new \DateTimeImmutable('2026-12-02 08:00:00'));

        $this->handler()(new NachTrennenSichten((int) $alt->getId(), (int) $neu->getId()));

        // Nicht mehr ausgeschrieben: Annas Treffer bei „Neu“ bleibt, wie er ist; Berts wird neu berechnet
        $annasTreffer = $this->sichtung($annasTreffer->getId());
        self::assertTrue($annasTreffer->istTreffer());
        self::assertEquals(new \DateTimeImmutable('2026-12-01 08:30:00'), $annasTreffer->getGesichtetAm());
        $bertsTreffer = $this->sichtung($bertsTreffer->getId());
        self::assertTrue($bertsTreffer->istTreffer());
        self::assertFalse($bertsTreffer->erfuelltSuchprofile());
        self::assertEquals(new \DateTimeImmutable('2026-12-02 08:00:00'), $bertsTreffer->getGesichtetAm());
    }

    /**
     * Mängelliste M2: Die alte Stelle wird für alle neu gesichtet, auch für Jobsuchende ohne aktives Suchprofil; nur
     * ruhende Konten (Löschfrist, wartend) bleiben unberührt.
     */
    public function testAlteStelleWirdAuchFuerJobsuchendeOhneAktivesSuchprofilNeuGesichtet(): void
    {
        $admin = $this->jobsuchendenAnlegen('admin@example.org', istAdmin: true);
        $carla = $this->jobsuchendenAnlegen('carla@example.org');
        $dora = $this->jobsuchendenAnlegen('dora@example.org');
        $this->baZuordnen('A-1', null);
        $b = $this->baZuordnen('A-2', 'Wir arbeiten mit Symfony.');
        $alt = $b->getStelle();
        $carlasTreffer = $this->trefferAnlegen($carla, $alt, Bewerbungsstand::Interessant);
        $dorasTreffer = $this->trefferAnlegen($dora, $alt, Bewerbungsstand::Interessant);
        $dora->loeschungBeantragen(new \DateTimeImmutable('2026-12-01 09:00:00'));
        $this->em()->flush();
        $neu = self::getContainer()->get(Trennen::class)->trennen($b, $admin);
        self::mockTime(new \DateTimeImmutable('2026-12-02 08:00:00'));

        $this->handler()(new NachTrennenSichten((int) $alt->getId(), (int) $neu->getId()));

        $carlasTreffer = $this->sichtung($carlasTreffer->getId());
        self::assertTrue($carlasTreffer->istTreffer());
        self::assertSame(Bewerbungsstand::Interessant, $carlasTreffer->getBewerbungsstand());
        self::assertFalse($carlasTreffer->erfuelltSuchprofile());
        self::assertEquals(new \DateTimeImmutable('2026-12-02 08:00:00'), $carlasTreffer->getGesichtetAm());
        $dorasTreffer = $this->sichtung($dorasTreffer->getId());
        self::assertTrue($dorasTreffer->erfuelltSuchprofile());
        self::assertEquals(new \DateTimeImmutable('2026-12-01 08:30:00'), $dorasTreffer->getGesichtetAm());
        // Ohne Suchprofil keine neue Sichtung der neuen Stelle
        self::assertSame([], $this->em()->getRepository(Sichtung::class)->findBy(['stelle' => $neu->getId()]));
    }

    /**
     * Mängelliste zu `a12ab1b`, Mangel 2: Die abgetrennte eigene manuelle Anzeige bleibt für ihren Ersteller ein
     * Treffer, auch wenn sein Suchprofil nicht passt; das Sichten der neuen Stelle ändert daran nichts (§ 4.3).
     */
    public function testEigeneManuelleAnzeigeBleibtNachDemSichtenTrefferIhresErstellers(): void
    {
        $admin = $this->jobsuchendenAnlegen('admin@example.org', istAdmin: true);
        $this->suchprofilAnlegen($admin, ['Kotlin']);
        $this->baZuordnen('A-1', null);
        $eigene = self::getContainer()->get(Zuordnung::class)->zuordnen(new NormalisierteAnzeige(
            quelle: Anzeige::QUELLE_MANUELL,
            externeId: 'm-admin',
            firma: 'Muster GmbH',
            titel: 'Entwickler (m/w/d)',
            beschreibung: 'Wir arbeiten mit Symfony.',
            hinzugefuegtVon: $admin,
        ))->anzeige;
        $alt = $eigene->getStelle();
        $neu = self::getContainer()->get(Trennen::class)->trennen($eigene, $admin);
        self::mockTime(new \DateTimeImmutable('2026-12-02 08:00:00'));

        $this->handler()(new NachTrennenSichten((int) $alt->getId(), (int) $neu->getId()));

        $this->em()->clear();
        $sichtungen = $this->em()->getRepository(Sichtung::class)->findBy(['stelle' => $neu->getId()]);
        self::assertCount(1, $sichtungen);
        self::assertSame($admin->getId(), $sichtungen[0]->getJobsuchender()->getId());
        self::assertTrue($sichtungen[0]->istTreffer());
        self::assertFalse($sichtungen[0]->erfuelltSuchprofile());
        self::assertSame(Bewerbungsstand::Neu, $sichtungen[0]->getBewerbungsstand());
    }

    private function baZuordnen(string $referenznummer, ?string $beschreibung): Anzeige
    {
        $normalisiert = self::getContainer()->get(BaNormalisierung::class)->normalisieren(
            ['referenznummer' => $referenznummer, 'firma' => 'Muster GmbH', 'stellenangebotsTitel' => 'Entwickler (m/w/d)'],
            null === $beschreibung ? null : ['referenznummer' => $referenznummer, 'stellenangebotsBeschreibung' => $beschreibung],
        );

        return self::getContainer()->get(Zuordnung::class)->zuordnen($normalisiert)->anzeige;
    }

    private function trefferAnlegen(Jobsuchender $jobsuchender, Stelle $stelle, Bewerbungsstand $stand): Sichtung
    {
        $am = new \DateTimeImmutable('2026-12-01 08:30:00');
        $sichtung = new Sichtung($jobsuchender, $stelle, $am);
        $sichtung->ergebnisUebernehmen(new Sichtungsergebnis([1], [], null), $am);
        if (Bewerbungsstand::Neu !== $stand) {
            $sichtung->standWechseln($stand, $am);
        }
        $this->em()->persist($sichtung);
        $this->em()->flush();

        return $sichtung;
    }

    private function sichtung(?int $id): Sichtung
    {
        $this->em()->clear();
        $sichtung = $this->em()->find(Sichtung::class, $id);
        self::assertInstanceOf(Sichtung::class, $sichtung);

        return $sichtung;
    }

    /**
     * @param list<string> $keywords
     */
    private function suchprofilAnlegen(Jobsuchender $jobsuchender, array $keywords): void
    {
        $am = new \DateTimeImmutable('2026-11-20 10:00:00');
        $angaben = new SuchprofilAngaben();
        $angaben->name = 'Profil';
        $angaben->keywords = $keywords;
        $angaben->umkreisKm = 25;
        $suchprofil = new Suchprofil($jobsuchender, $am);
        $suchprofil->aendern($angaben, $am);
        $this->em()->persist($suchprofil);
        $this->em()->flush();
    }

    private function handler(): NachTrennenSichtenMessageHandler
    {
        return self::getContainer()->get(NachTrennenSichtenMessageHandler::class);
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
