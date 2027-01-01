<?php

declare(strict_types=1);

namespace App\Tests\Service\Sichtung;

use App\Entity\Bewerbungsstand;
use App\Entity\Sichtung;
use App\Entity\StandVerlauf;
use App\Entity\Stelle;
use App\Repository\AutomatischeBewerbungRepository;
use App\Service\Sichtung\Bewerbungsstandwechsel;
use App\Service\Sichtung\Sichtungsergebnis;
use App\Tests\JobsuchendeAnlegen;
use App\Tests\TestzustandZuruecksetzen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

final class BewerbungsstandwechselTest extends KernelTestCase
{
    use JobsuchendeAnlegen;
    use TestzustandZuruecksetzen;

    private const string ANFANG = '2026-11-28 10:00:00';
    private const string JETZT = '2026-11-29 12:30:00';

    public function testSpeichertDenWechselImVerlauf(): void
    {
        $sichtung = $this->trefferAnlegen();

        $this->wechsel()->wechseln($sichtung, Bewerbungsstand::Interessant);

        $gespeichert = $this->neuGeladen($sichtung);
        self::assertSame(Bewerbungsstand::Interessant, $gespeichert->getBewerbungsstand());
        self::assertEquals(new \DateTimeImmutable(self::JETZT), $gespeichert->getStandGeaendertAm());
        self::assertSame(
            [[null, 'neu', self::ANFANG], ['neu', 'interessant', self::JETZT]],
            self::verlauf($gespeichert),
        );
    }

    public function testJederWechselKommtInDenVerlauf(): void
    {
        $sichtung = $this->trefferAnlegen();

        $this->wechsel()->wechseln($sichtung, Bewerbungsstand::Beworben);
        $this->wechsel()->wechseln($sichtung, Bewerbungsstand::Gespraech);
        $this->wechsel()->wechseln($sichtung, Bewerbungsstand::Gespraech);
        $this->wechsel()->wechseln($sichtung, Bewerbungsstand::Absage);

        self::assertSame(
            [[null, 'neu'], ['neu', 'beworben'], ['beworben', 'gespraech'], ['gespraech', 'absage']],
            array_map(static fn (array $eintrag): array => [$eintrag[0], $eintrag[1]], self::verlauf($this->neuGeladen($sichtung))),
        );
    }

    public function testVerwerfenSpeichertDenVerwerfgrund(): void
    {
        $sichtung = $this->trefferAnlegen();

        $this->wechsel()->wechseln($sichtung, Bewerbungsstand::Verworfen, 'Zu weit weg');

        $gespeichert = $this->neuGeladen($sichtung);
        self::assertSame(Bewerbungsstand::Verworfen, $gespeichert->getBewerbungsstand());
        self::assertSame('Zu weit weg', $gespeichert->getVerwerfgrund());
        self::assertSame(['neu', 'verworfen', self::JETZT], self::verlauf($gespeichert)[1]);
    }

    public function testVerwerfenOhneVerwerfgrund(): void
    {
        $sichtung = $this->trefferAnlegen();

        $this->wechsel()->wechseln($sichtung, Bewerbungsstand::Verworfen);

        $gespeichert = $this->neuGeladen($sichtung);
        self::assertSame(Bewerbungsstand::Verworfen, $gespeichert->getBewerbungsstand());
        self::assertNull($gespeichert->getVerwerfgrund());
    }

    public function testVerwerfgrundBeiAnderemStandWirdAbgelehntUndNichtsGespeichert(): void
    {
        $sichtung = $this->trefferAnlegen();

        try {
            $this->wechsel()->wechseln($sichtung, Bewerbungsstand::Beworben, 'Zu weit weg');
            self::fail('Ein Verwerfgrund bei „Beworben“ wurde angenommen.');
        } catch (\InvalidArgumentException) {
        }

        $gespeichert = $this->neuGeladen($sichtung);
        self::assertSame(Bewerbungsstand::Neu, $gespeichert->getBewerbungsstand());
        self::assertNull($gespeichert->getVerwerfgrund());
        self::assertCount(1, $gespeichert->getVerlauf());
    }

    public function testWechselWegVonVerworfenEntferntDenVerwerfgrund(): void
    {
        $sichtung = $this->trefferAnlegen();
        $this->wechsel()->wechseln($sichtung, Bewerbungsstand::Verworfen, 'Zu weit weg');

        $this->wechsel()->wechseln($sichtung, Bewerbungsstand::Interessant);

        $gespeichert = $this->neuGeladen($sichtung);
        self::assertNull($gespeichert->getVerwerfgrund());
        self::assertCount(3, $gespeichert->getVerlauf());
    }

    public function testNurTrefferHabenEinenBewerbungsstand(): void
    {
        $sichtung = $this->sichtungAnlegen(new Sichtungsergebnis([], []));

        $this->expectException(\LogicException::class);
        $this->wechsel()->wechseln($sichtung, Bewerbungsstand::Interessant);
    }

    private function wechsel(): Bewerbungsstandwechsel
    {
        return new Bewerbungsstandwechsel(self::getContainer()->get(EntityManagerInterface::class), new MockClock(self::JETZT), self::getContainer()->get(AutomatischeBewerbungRepository::class));
    }

    private function trefferAnlegen(): Sichtung
    {
        return $this->sichtungAnlegen(new Sichtungsergebnis([1], []));
    }

    private function sichtungAnlegen(Sichtungsergebnis $ergebnis): Sichtung
    {
        $jobsuchender = $this->jobsuchendenAnlegen('a@example.org');
        $anfang = new \DateTimeImmutable(self::ANFANG);
        $stelle = new Stelle('Beispiel GmbH', 'PHP-Entwickler', $anfang);
        $sichtung = new Sichtung($jobsuchender, $stelle, $anfang);
        $sichtung->ergebnisUebernehmen($ergebnis, $anfang);

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($stelle);
        $entityManager->persist($sichtung);
        $entityManager->flush();

        return $sichtung;
    }

    private function neuGeladen(Sichtung $sichtung): Sichtung
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();

        $geladen = $entityManager->find(Sichtung::class, $sichtung->getId());
        self::assertInstanceOf(Sichtung::class, $geladen);

        return $geladen;
    }

    /**
     * @return list<array{?string, string, string}>
     */
    private static function verlauf(Sichtung $sichtung): array
    {
        return array_map(
            static fn (StandVerlauf $eintrag): array => [$eintrag->getVon()?->value, $eintrag->getNach()->value, $eintrag->getAm()->format('Y-m-d H:i:s')],
            $sichtung->getVerlauf(),
        );
    }
}
