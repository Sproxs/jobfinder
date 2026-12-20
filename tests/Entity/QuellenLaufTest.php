<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\QuellenLauf;
use App\Entity\QuellenLaufArt;
use PHPUnit\Framework\TestCase;

final class QuellenLaufTest extends TestCase
{
    public function testNeuerLaufIstNochNichtBeendet(): void
    {
        $lauf = new QuellenLauf('ba', QuellenLaufArt::Regulaer, 'was=PHP wo=München', new \DateTimeImmutable('2026-11-25 08:00:00'));

        self::assertSame('ba', $lauf->getQuelle());
        self::assertSame(QuellenLaufArt::Regulaer, $lauf->getArt());
        self::assertSame('was=PHP wo=München', $lauf->getAbfrage());
        self::assertEquals(new \DateTimeImmutable('2026-11-25 08:00:00'), $lauf->getGestartet());
        self::assertNull($lauf->getBeendet());
        self::assertFalse($lauf->istBeendet());
        self::assertSame(0, $lauf->getAbgerufen());
        self::assertSame(0, $lauf->getNeu());
        self::assertSame(0, $lauf->getAktualisiert());
        self::assertFalse($lauf->istVollstaendig());
        self::assertNull($lauf->getFehler());
        self::assertSame(0, $lauf->getVerschwunden());
    }

    public function testBeendenHaeltZahlenUndVollstaendigkeitFest(): void
    {
        $lauf = new QuellenLauf('ba', QuellenLaufArt::VollAbgleich, null, new \DateTimeImmutable('2026-11-25 08:00:00'));

        $lauf->beenden(new \DateTimeImmutable('2026-11-25 08:03:00'), abgerufen: 120, neu: 7, aktualisiert: 113, vollstaendig: true);

        self::assertTrue($lauf->istBeendet());
        self::assertEquals(new \DateTimeImmutable('2026-11-25 08:03:00'), $lauf->getBeendet());
        self::assertSame(120, $lauf->getAbgerufen());
        self::assertSame(7, $lauf->getNeu());
        self::assertSame(113, $lauf->getAktualisiert());
        self::assertTrue($lauf->istVollstaendig());
        self::assertNull($lauf->getFehler());
    }

    public function testEinLaufMitFehlerIstNieVollstaendig(): void
    {
        $lauf = new QuellenLauf('ba', QuellenLaufArt::VollAbgleich, null, new \DateTimeImmutable('2026-11-25 08:00:00'));

        $lauf->beenden(new \DateTimeImmutable('2026-11-25 08:01:00'), abgerufen: 50, neu: 0, aktualisiert: 50, vollstaendig: true, fehler: 'HTTP 503 auf Seite 2');

        self::assertFalse($lauf->istVollstaendig());
        self::assertSame('HTTP 503 auf Seite 2', $lauf->getFehler());
    }

    public function testDerVollAbgleichHaeltFestWieVieleAnzeigenVerschwundenSind(): void
    {
        $lauf = new QuellenLauf('ba', QuellenLaufArt::VollAbgleich, null, new \DateTimeImmutable('2026-11-25 08:00:00'));

        $lauf->beenden(new \DateTimeImmutable('2026-11-25 08:03:00'), abgerufen: 120, neu: 0, aktualisiert: 120, vollstaendig: true, verschwunden: 4);

        self::assertSame(4, $lauf->getVerschwunden());
    }

    public function testArtHatEineBezeichnung(): void
    {
        self::assertSame('regulär', QuellenLaufArt::Regulaer->bezeichnung());
        self::assertSame('Voll-Abgleich', QuellenLaufArt::VollAbgleich->bezeichnung());
    }

    public function testAbbrechenBehaeltDenLetztenZwischenstand(): void
    {
        $lauf = new QuellenLauf('arbeitnow', QuellenLaufArt::Regulaer, null, new \DateTimeImmutable('2026-12-19 07:00:00'));
        $lauf->zwischenstand(abgerufen: 12, neu: 3, aktualisiert: 2, uebersprungen: 1);

        $lauf->abbrechen(new \DateTimeImmutable('2026-12-19 07:02:00'), 'Abgebrochen: kaputt');

        self::assertTrue($lauf->istBeendet());
        self::assertSame(12, $lauf->getAbgerufen());
        self::assertSame(3, $lauf->getNeu());
        self::assertSame(2, $lauf->getAktualisiert());
        self::assertSame(1, $lauf->getUebersprungen());
        self::assertSame(6, $lauf->getNichtPassend());
        self::assertFalse($lauf->istVollstaendig());
        self::assertSame('Abgebrochen: kaputt', $lauf->getFehler());
    }

    public function testEinBeendeterLaufHatKeinenZwischenstand(): void
    {
        $lauf = new QuellenLauf('arbeitnow', QuellenLaufArt::Regulaer, null, new \DateTimeImmutable('2026-12-19 07:00:00'));
        $lauf->beenden(new \DateTimeImmutable('2026-12-19 07:02:00'), 1, 1, 0, true);

        $this->expectException(\LogicException::class);
        $lauf->zwischenstand(2, 1, 0, 0);
    }
}
