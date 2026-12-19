<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Anzeige;
use App\Entity\Stelle;
use App\Entity\Vorschlagsergebnis;
use App\Entity\VorschlagZumTrennen;
use App\Repository\VorschlagZumTrennenRepository;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Vorschläge zum Trennen (#234): je Jobsuchendem und Anzeige höchstens einer, auch bei gleichzeitigen Anfragen.
 */
final class VorschlagZumTrennenRepositoryTest extends KernelTestCase
{
    use JobsuchendeAnlegen;
    use TestzustandZuruecksetzen;

    public function testAnlegenLegtJeJobsuchendemUndAnzeigeHoechstensEinenAn(): void
    {
        $anna = $this->jobsuchendenAnlegen('anna@example.org');
        $bob = $this->jobsuchendenAnlegen('bob@example.org');
        $stelle = new Stelle('Muster GmbH', 'PHP-Entwickler', new \DateTimeImmutable('2026-12-01 08:00:00'));
        $anzeige = new Anzeige($stelle, 'ba', 'A-1', new \DateTimeImmutable('2026-12-01 08:00:00'));
        $this->em()->persist($stelle);
        $this->em()->persist($anzeige);
        $this->em()->flush();
        $repository = self::getContainer()->get(VorschlagZumTrennenRepository::class);

        self::assertTrue($repository->anlegen($anzeige, $anna, new \DateTimeImmutable('2026-12-02 10:15:00')));
        self::assertFalse($repository->anlegen($anzeige, $anna, new \DateTimeImmutable('2026-12-02 10:16:00')));
        self::assertTrue($repository->anlegen($anzeige, $bob, new \DateTimeImmutable('2026-12-03 09:00:00')));

        $this->em()->clear();
        $vorschlaege = $repository->findBy([], ['id' => 'ASC']);
        self::assertSame(
            [[$anna->getId(), '2026-12-02 10:15:00', $stelle->getId()], [$bob->getId(), '2026-12-03 09:00:00', $stelle->getId()]],
            array_map(static fn (VorschlagZumTrennen $v): array => [$v->getJobsuchender()?->getId(), $v->getVorgeschlagenAm()->format('Y-m-d H:i:s'), $v->getStelle()->getId()], $vorschlaege),
        );
        self::assertSame([['anzeigeId' => $anzeige->getId(), 'anzahl' => 2]], array_map(
            static fn (array $zeile): array => ['anzeigeId' => $zeile['anzeigeId'], 'anzahl' => $zeile['anzahl']],
            $repository->offeneJeAnzeige(),
        ));

        // Ein entschiedener Vorschlag sperrt einen neuen ebenso
        $vorschlaege[0]->entscheiden(Vorschlagsergebnis::Abgelehnt);
        $this->em()->flush();
        self::assertFalse($repository->anlegen($anzeige, $anna, new \DateTimeImmutable('2026-12-04 10:00:00')));
        self::assertSame(1, $repository->offeneJeAnzeige()[0]['anzahl']);
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
