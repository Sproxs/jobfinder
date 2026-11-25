<?php

declare(strict_types=1);

namespace App\Tests\Service\Zuordnung;

use App\Entity\Anzeige;
use App\Entity\Stelle;
use App\Repository\AnzeigeRepository;
use App\Repository\StelleRepository;
use App\Service\Zuordnung\VerschwundeneAnzeigen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

final class VerschwundeneAnzeigenTest extends KernelTestCase
{
    use TestzustandZuruecksetzen;

    private const string START = '2026-11-25 08:00:00';

    private EntityManagerInterface $em;
    private MockClock $uhr;
    private VerschwundeneAnzeigen $verschwunden;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->uhr = new MockClock(new \DateTimeImmutable(self::START));
        $this->verschwunden = new VerschwundeneAnzeigen($this->em, $this->uhr);
    }

    public function testStelleOhneAktiveAnzeigeIstNichtMehrAusgeschrieben(): void
    {
        $stelle = $this->stelleMitAnzeigen('A-1');
        $this->uhr->modify('+7 days');

        $this->verschwunden->markieren($stelle->getAnzeigen());
        $this->em->clear();

        $anzeige = $this->anzeige('A-1');
        self::assertEquals($this->uhr->now(), $anzeige->getVerschwundenSeit());
        self::assertFalse($anzeige->istAktiv());
        self::assertEquals($this->uhr->now(), $anzeige->getStelle()->getNichtMehrAusgeschriebenSeit());
    }

    public function testStelleMitNochAktiverAnzeigeBleibtAusgeschrieben(): void
    {
        $this->stelleMitAnzeigen('A-1', 'A-2');

        $this->verschwunden->markieren([$this->anzeige('A-1')]);
        $this->em->clear();

        self::assertNotNull($this->anzeige('A-1')->getVerschwundenSeit());
        self::assertNull($this->anzeige('A-2')->getVerschwundenSeit());
        self::assertNull($this->anzeige('A-2')->getStelle()->getNichtMehrAusgeschriebenSeit());
    }

    public function testVerschwindetDieLetzteAnzeigeSpaeterGiltDerenZeitpunkt(): void
    {
        $this->stelleMitAnzeigen('A-1', 'A-2');
        $this->verschwunden->markieren([$this->anzeige('A-1')]);
        $this->uhr->modify('+7 days');

        $this->verschwunden->markieren([$this->anzeige('A-2')]);
        $this->em->clear();

        self::assertEquals(new \DateTimeImmutable(self::START), $this->anzeige('A-1')->getVerschwundenSeit());
        self::assertEquals($this->uhr->now(), $this->anzeige('A-2')->getStelle()->getNichtMehrAusgeschriebenSeit());
    }

    public function testDatumBleibtBeimErstenVerschwindenStehen(): void
    {
        $this->stelleMitAnzeigen('A-1');
        $this->verschwunden->markieren([$this->anzeige('A-1')]);
        $this->uhr->modify('+7 days');

        $this->verschwunden->markieren([$this->anzeige('A-1')]);
        $this->em->clear();

        self::assertEquals(new \DateTimeImmutable(self::START), $this->anzeige('A-1')->getVerschwundenSeit());
        self::assertEquals(new \DateTimeImmutable(self::START), $this->anzeige('A-1')->getStelle()->getNichtMehrAusgeschriebenSeit());
    }

    public function testMehrereStellenAufEinmal(): void
    {
        $this->stelleMitAnzeigen('A-1');
        $this->stelleMitAnzeigen('B-1', 'B-2');

        $this->verschwunden->markieren([$this->anzeige('A-1'), $this->anzeige('B-1'), $this->anzeige('B-2')]);
        $this->em->clear();

        $stellen = self::getContainer()->get(StelleRepository::class)->findAll();
        self::assertCount(2, $stellen);
        foreach ($stellen as $stelle) {
            self::assertEquals(new \DateTimeImmutable(self::START), $stelle->getNichtMehrAusgeschriebenSeit());
        }
    }

    public function testLeereListeAendertNichts(): void
    {
        $this->stelleMitAnzeigen('A-1');

        $this->verschwunden->markieren([]);
        $this->em->clear();

        self::assertNull($this->anzeige('A-1')->getVerschwundenSeit());
        self::assertNull($this->anzeige('A-1')->getStelle()->getNichtMehrAusgeschriebenSeit());
    }

    private function stelleMitAnzeigen(string ...$externeIds): Stelle
    {
        $stelle = new Stelle('Muster GmbH', 'Entwickler '.$externeIds[0], $this->uhr->now());
        $this->em->persist($stelle);
        foreach ($externeIds as $externeId) {
            $this->em->persist(new Anzeige($stelle, 'ba', $externeId, $this->uhr->now()));
        }
        $this->em->flush();

        return $stelle;
    }

    private function anzeige(string $externeId): Anzeige
    {
        $anzeige = self::getContainer()->get(AnzeigeRepository::class)->findOneBy(['quelle' => 'ba', 'externeId' => $externeId]);
        self::assertInstanceOf(Anzeige::class, $anzeige);

        return $anzeige;
    }
}
