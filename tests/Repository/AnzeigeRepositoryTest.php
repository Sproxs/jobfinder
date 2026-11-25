<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Anzeige;
use App\Entity\Stelle;
use App\Repository\AnzeigeRepository;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class AnzeigeRepositoryTest extends KernelTestCase
{
    use TestzustandZuruecksetzen;

    public function testVorhandeneExterneIdsNurDerGefragtenQuelle(): void
    {
        $this->anzeigenAnlegen('ba', ['A-1', 'A-2']);
        $this->anzeigenAnlegen('arbeitnow', ['A-3']);

        $vorhanden = $this->repository()->vorhandeneExterneIds('ba', ['A-1', 'A-3', 'A-4', 'A-1']);

        self::assertSame(['A-1'], $vorhanden);
    }

    public function testOhneIdsKeineAbfrage(): void
    {
        self::assertSame([], $this->repository()->vorhandeneExterneIds('ba', []));
    }

    public function testVieleIdsWerdenInBloeckenAbgefragt(): void
    {
        $this->anzeigenAnlegen('ba', ['N-0', 'N-999', 'N-1000', 'N-2400']);
        $ids = array_map(static fn (int $i): string => 'N-'.$i, range(0, 2499));

        $vorhanden = $this->repository()->vorhandeneExterneIds('ba', $ids);

        self::assertEqualsCanonicalizing(['N-0', 'N-999', 'N-1000', 'N-2400'], $vorhanden);
    }

    /**
     * @param list<string> $externeIds
     */
    private function anzeigenAnlegen(string $quelle, array $externeIds): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $gesehen = new \DateTimeImmutable('2026-11-25 08:00:00');
        foreach ($externeIds as $externeId) {
            $stelle = new Stelle('Muster GmbH', 'Entwickler '.$externeId, $gesehen);
            $em->persist($stelle);
            $em->persist(new Anzeige($stelle, $quelle, $externeId, $gesehen));
        }
        $em->flush();
    }

    private function repository(): AnzeigeRepository
    {
        return self::getContainer()->get(AnzeigeRepository::class);
    }
}
