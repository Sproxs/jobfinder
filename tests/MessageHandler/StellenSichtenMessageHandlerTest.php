<?php

declare(strict_types=1);

namespace App\Tests\MessageHandler;

use App\Entity\Bewerbungsstand;
use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Entity\StandVerlauf;
use App\Entity\Stelle;
use App\Entity\Suchprofil;
use App\Message\StellenSichten;
use App\Message\TrefferBewerten;
use App\MessageHandler\StellenSichtenMessageHandler;
use App\Service\Suchprofil\SuchprofilAngaben;
use App\Tests\AsyncNachrichten;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

final class StellenSichtenMessageHandlerTest extends KernelTestCase
{
    use AsyncNachrichten;
    use ClockSensitiveTrait;
    use JobsuchendeAnlegen;
    use TestzustandZuruecksetzen;

    public function testSichtetDieStellenFuerJobsuchendeMitAktivemSuchprofil(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-11-28 10:00:00'));
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->jobsuchendenAnlegen('bert@example.org');
        $this->suchprofilAnlegen($anna, ['PHP']);
        $php = $this->stelleAnlegen('PHP-Entwickler');
        $java = $this->stelleAnlegen('Java-Entwickler');

        $this->handler()(new StellenSichten([(int) $php->getId(), (int) $java->getId()]));

        $sichtungen = $this->sichtungen();
        self::assertSame(
            [[$anna->getId(), $php->getId(), true], [$anna->getId(), $java->getId(), false]],
            array_map(static fn (Sichtung $s): array => [$s->getJobsuchender()->getId(), $s->getStelle()->getId(), $s->istTreffer()], $sichtungen),
        );
        self::assertSame(Bewerbungsstand::Neu, $sichtungen[0]->getBewerbungsstand());
    }

    public function testNeueTrefferGehenZumBewertenAnDenWorker(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->suchprofilAnlegen($anna, ['PHP']);
        $php = $this->stelleAnlegen('PHP-Entwickler');
        $java = $this->stelleAnlegen('Java-Entwickler');

        $this->handler()(new StellenSichten([(int) $php->getId(), (int) $java->getId()]));

        $treffer = array_values(array_filter($this->sichtungen(), static fn (Sichtung $s): bool => $s->istTreffer()));
        self::assertCount(1, $treffer);
        self::assertSame(
            [$treffer[0]->getId()],
            array_map(static fn (TrefferBewerten $nachricht): int => $nachricht->sichtungId, $this->asyncNachrichten(TrefferBewerten::class)),
        );
    }

    public function testWiederholteMessageErgibtKeineDoppeltenSichtungenUndVerlaufseintraege(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-11-28 10:00:00'));
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $this->suchprofilAnlegen($anna, ['PHP']);
        $stelle = $this->stelleAnlegen('PHP-Entwickler');
        $nachricht = new StellenSichten([(int) $stelle->getId()]);

        $this->handler()($nachricht);
        self::mockTime(new \DateTimeImmutable('2026-11-28 10:05:00'));
        $this->handler()($nachricht);

        $sichtungen = $this->sichtungen();
        self::assertCount(1, $sichtungen);
        self::assertTrue($sichtungen[0]->istTreffer());
        self::assertEquals(new \DateTimeImmutable('2026-11-28 10:00:00'), $sichtungen[0]->getTrefferSeit());
        self::assertEquals(new \DateTimeImmutable('2026-11-28 10:05:00'), $sichtungen[0]->getGesichtetAm());
        self::assertSame(1, $this->em()->getRepository(StandVerlauf::class)->count([]));
        self::assertCount(1, $sichtungen[0]->getVerlauf());
        self::assertCount(1, $this->asyncNachrichten(TrefferBewerten::class), 'zum Bewerten nur beim ersten Mal');
    }

    private function handler(): StellenSichtenMessageHandler
    {
        return self::getContainer()->get(StellenSichtenMessageHandler::class);
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    /**
     * @return list<Sichtung>
     */
    private function sichtungen(): array
    {
        $this->em()->clear();

        return $this->em()->getRepository(Sichtung::class)->findBy([], ['id' => 'ASC']);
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

    private function stelleAnlegen(string $titel): Stelle
    {
        $stelle = new Stelle('Beispiel GmbH', $titel, new \DateTimeImmutable('2026-11-28 09:00:00'));
        $this->em()->persist($stelle);
        $this->em()->flush();

        return $stelle;
    }
}
