<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\QuellenLauf;
use App\Entity\QuellenLaufArt;
use App\Repository\QuellenLaufRepository;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Laufzeit eines ganzen BA-Laufs für die Auslastung (#136): Alle Abfragen eines Laufs tragen denselben Start.
 */
final class QuellenLaufRepositoryTest extends KernelTestCase
{
    use TestzustandZuruecksetzen;

    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
    }

    private function repository(): QuellenLaufRepository
    {
        return self::getContainer()->get(QuellenLaufRepository::class);
    }

    private function abfrageAnlegen(string $gestartet, ?string $beendet, QuellenLaufArt $art = QuellenLaufArt::Regulaer, string $quelle = 'ba'): void
    {
        $lauf = new QuellenLauf($quelle, $art, 'was=PHP', new \DateTimeImmutable($gestartet), 'schluessel');
        if (null !== $beendet) {
            $lauf->beenden(new \DateTimeImmutable($beendet), abgerufen: 1, neu: 0, aktualisiert: 1, vollstaendig: true);
        }
        $this->em->persist($lauf);
        $this->em->flush();
    }

    /**
     * Die Statusseite zeigt Läufe über das Alert-Postfach nur mit abgerufenen Mails oder Fehler (#250). Abgerufen zählt
     * jede Mail des Laufs, auch die ungelesen gelöschten (übersprungen); ein Lauf nur mit solchen Mails steht also dort.
     */
    public function testLetzteOhneLeereLaeufeUeberDasAlertPostfach(): void
    {
        $laeufe = [];
        foreach ([
            ['ba', 1, 0, null, true],
            ['alert-postfach', 0, 0, null, true],
            ['alert-postfach', 2, 0, null, true],
            ['alert-postfach', 0, 0, 'Postfach nicht erreichbar', true],
            ['alert-postfach', 0, 0, null, false],
            ['alert-postfach', 3, 3, null, true],
        ] as $i => [$quelle, $abgerufen, $uebersprungen, $fehler, $beendet]) {
            $lauf = new QuellenLauf($quelle, QuellenLaufArt::Regulaer, null, new \DateTimeImmutable('2026-12-25 10:0'.$i));
            if ($beendet) {
                $lauf->beenden(new \DateTimeImmutable('2026-12-25 10:0'.$i.':30'), $abgerufen, 0, 0, true, $fehler, uebersprungen: $uebersprungen);
            }
            $this->em->persist($lauf);
            $laeufe[] = $lauf;
        }
        $this->em->flush();

        $ids = array_map(static fn (QuellenLauf $lauf): ?int => $lauf->getId(), $this->repository()->letzte(10));

        self::assertSame([$laeufe[5]->getId(), $laeufe[4]->getId(), $laeufe[3]->getId(), $laeufe[2]->getId(), $laeufe[0]->getId()], $ids);
    }

    public function testOhneLaeufeGibtEsKeinenLauf(): void
    {
        self::assertNull($this->repository()->letzterLauf('ba', QuellenLaufArt::Regulaer));
        self::assertNull($this->repository()->letzterAbgeschlossenerLauf('ba', QuellenLaufArt::Regulaer));
    }

    public function testLaufzeitVomStartDerErstenBisZumEndeDerLetztenAbfrage(): void
    {
        $this->abfrageAnlegen('2026-11-25 04:30:00', '2026-11-25 04:31:10');
        $this->abfrageAnlegen('2026-11-25 04:30:00', '2026-11-25 04:42:30');
        $this->abfrageAnlegen('2026-11-25 04:30:00', '2026-11-25 04:35:00');
        // der Lauf davor
        $this->abfrageAnlegen('2026-11-25 00:30:00', '2026-11-25 01:30:00');

        $lauf = $this->repository()->letzterLauf('ba', QuellenLaufArt::Regulaer);

        self::assertNotNull($lauf);
        self::assertSame('2026-11-25 04:30:00', $lauf->gestartet->format('Y-m-d H:i:s'));
        self::assertSame(3, $lauf->abfragen);
        self::assertSame(3, $lauf->beendeteAbfragen);
        self::assertTrue($lauf->istAbgeschlossen());
        self::assertNotNull($lauf->beendet);
        self::assertSame('2026-11-25 04:42:30', $lauf->beendet->format('Y-m-d H:i:s'));
        self::assertSame(750, $lauf->sekunden(new \DateTimeImmutable('2026-11-25 10:00:00')));
    }

    public function testEinLaufMitOffenerAbfrageIstNichtAbgeschlossenUndZaehltBisJetzt(): void
    {
        $this->abfrageAnlegen('2026-11-25 00:30:00', '2026-11-25 00:40:00');
        $this->abfrageAnlegen('2026-11-25 04:30:00', '2026-11-25 04:31:00');
        $this->abfrageAnlegen('2026-11-25 04:30:00', null);

        $neuester = $this->repository()->letzterLauf('ba', QuellenLaufArt::Regulaer);
        $abgeschlossen = $this->repository()->letzterAbgeschlossenerLauf('ba', QuellenLaufArt::Regulaer);

        self::assertNotNull($neuester);
        self::assertFalse($neuester->istAbgeschlossen());
        self::assertSame(2, $neuester->abfragen);
        self::assertSame(1, $neuester->beendeteAbfragen);
        self::assertSame(1800, $neuester->sekunden(new \DateTimeImmutable('2026-11-25 05:00:00')));
        self::assertNotNull($abgeschlossen);
        self::assertSame('2026-11-25 00:30:00', $abgeschlossen->gestartet->format('Y-m-d H:i:s'));
        self::assertSame(600, $abgeschlossen->sekunden(new \DateTimeImmutable('2026-11-25 05:00:00')));
    }

    public function testArtenUndQuellenBleibenGetrennt(): void
    {
        $this->abfrageAnlegen('2026-11-21 03:00:00', '2026-11-21 03:50:00', QuellenLaufArt::VollAbgleich);
        $this->abfrageAnlegen('2026-11-25 04:30:00', '2026-11-25 04:31:00');
        $this->abfrageAnlegen('2026-11-25 09:00:00', '2026-11-25 09:00:05', quelle: 'arbeitnow');

        $regulaer = $this->repository()->letzterLauf('ba', QuellenLaufArt::Regulaer);
        $vollAbgleich = $this->repository()->letzterLauf('ba', QuellenLaufArt::VollAbgleich);

        self::assertNotNull($regulaer);
        self::assertSame('2026-11-25 04:30:00', $regulaer->gestartet->format('Y-m-d H:i:s'));
        self::assertSame(1, $regulaer->abfragen);
        self::assertNotNull($vollAbgleich);
        self::assertSame(3000, $vollAbgleich->sekunden(new \DateTimeImmutable('2026-11-25 10:00:00')));
    }
}
