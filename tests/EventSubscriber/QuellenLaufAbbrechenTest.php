<?php

declare(strict_types=1);

namespace App\Tests\EventSubscriber;

use App\Entity\QuellenLauf;
use App\Entity\QuellenLaufArt;
use App\EventSubscriber\QuellenLaufAbbrechen;
use App\Message\ArbeitnowAnzeigenAbrufen;
use App\Repository\QuellenLaufRepository;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;

/**
 * Scheitert das Abrufen eines Arbeitnow-Laufs im Worker endgültig, schließt QuellenLaufAbbrechen den Lauf mit Fehler
 * ab und behält alle Zähler seines letzten Zwischenstands, auch die übersprungenen Anzeigen (#231).
 */
final class QuellenLaufAbbrechenTest extends KernelTestCase
{
    use TestzustandZuruecksetzen;

    public function testEinArbeitnowLaufBehaeltSeinenZwischenstand(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $lauf = new QuellenLauf('arbeitnow', QuellenLaufArt::Regulaer, null, new \DateTimeImmutable('2026-12-19 07:00:00'));
        $lauf->zwischenstand(abgerufen: 5, neu: 2, aktualisiert: 1, uebersprungen: 1);
        $em->persist($lauf);
        $em->flush();
        $em->clear();

        $abbrechen = self::getContainer()->get(QuellenLaufAbbrechen::class);
        $abbrechen(new WorkerMessageFailedEvent(new Envelope(new ArbeitnowAnzeigenAbrufen((int) $lauf->getId())), 'async', new \RuntimeException('Zuordnung kaputt')));

        $em->clear();
        $beendet = self::getContainer()->get(QuellenLaufRepository::class)->find($lauf->getId());
        self::assertInstanceOf(QuellenLauf::class, $beendet);
        self::assertTrue($beendet->istBeendet());
        self::assertSame('Abgebrochen: Zuordnung kaputt', $beendet->getFehler());
        self::assertSame(5, $beendet->getAbgerufen());
        self::assertSame(2, $beendet->getNeu());
        self::assertSame(1, $beendet->getAktualisiert());
        self::assertSame(1, $beendet->getUebersprungen());
        self::assertSame(1, $beendet->getNichtPassend());
    }
}
