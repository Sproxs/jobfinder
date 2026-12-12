<?php

declare(strict_types=1);

namespace App\Tests\Service\Geocoding;

use App\Service\Geocoding\Drossel;
use App\Tests\UnterbrocheneUhrAttrappe;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class DrosselTest extends TestCase
{
    public function testErsteAnfrageWartetNicht(): void
    {
        $uhr = new MockClock('2026-11-23 12:00:00');
        $drossel = new Drossel($uhr, new DrosselSpeicherImArbeitsspeicher());

        self::assertSame(0.0, $drossel->warteAufFreigabe());

        self::assertSame('2026-11-23 12:00:00', $uhr->now()->format('Y-m-d H:i:s'));
    }

    public function testLiefertDieGewarteteZeit(): void
    {
        $uhr = new MockClock('2026-11-23 12:00:00');
        $drossel = new Drossel($uhr, new DrosselSpeicherImArbeitsspeicher());

        $drossel->warteAufFreigabe();
        $uhr->sleep(0.25);

        self::assertSame(0.75, $drossel->warteAufFreigabe());
    }

    public function testZweiteAnfrageDirektDanachWartetEineSekunde(): void
    {
        $uhr = new MockClock('2026-11-23 12:00:00');
        $drossel = new Drossel($uhr, new DrosselSpeicherImArbeitsspeicher());

        $drossel->warteAufFreigabe();
        $drossel->warteAufFreigabe();

        self::assertSame('2026-11-23 12:00:01', $uhr->now()->format('Y-m-d H:i:s'));
    }

    public function testWartetNurDieFehlendeZeit(): void
    {
        $uhr = new MockClock('2026-11-23 12:00:00');
        $drossel = new Drossel($uhr, new DrosselSpeicherImArbeitsspeicher());

        $drossel->warteAufFreigabe();
        $uhr->sleep(0.3);
        $drossel->warteAufFreigabe();

        self::assertSame('2026-11-23 12:00:01', $uhr->now()->format('Y-m-d H:i:s'));
    }

    public function testNachMehrAlsEinerSekundeKeinWarten(): void
    {
        $uhr = new MockClock('2026-11-23 12:00:00');
        $drossel = new Drossel($uhr, new DrosselSpeicherImArbeitsspeicher());

        $drossel->warteAufFreigabe();
        $uhr->sleep(5);
        $drossel->warteAufFreigabe();

        self::assertSame('2026-11-23 12:00:05', $uhr->now()->format('Y-m-d H:i:s'));
    }

    public function testZehnAnfragenBrauchenNeunSekunden(): void
    {
        $uhr = new MockClock('2026-11-23 12:00:00');
        $drossel = new Drossel($uhr, new DrosselSpeicherImArbeitsspeicher());

        for ($i = 0; $i < 10; ++$i) {
            $drossel->warteAufFreigabe();
        }

        self::assertSame('2026-11-23 12:00:09', $uhr->now()->format('Y-m-d H:i:s'));
    }

    public function testZweiDrosselnMitGemeinsamemSpeicherHaltenZusammenEineSekundeAbstand(): void
    {
        // Zwei Prozesse (z. B. app und worker): je eine eigene Drossel, ein gemeinsamer Speicher
        $uhr = new MockClock('2026-11-23 12:00:00');
        $speicher = new DrosselSpeicherImArbeitsspeicher();
        $app = new Drossel($uhr, $speicher);
        $worker = new Drossel($uhr, $speicher);

        $app->warteAufFreigabe();
        $worker->warteAufFreigabe();
        $app->warteAufFreigabe();

        self::assertSame('2026-11-23 12:00:02', $uhr->now()->format('Y-m-d H:i:s'));
    }

    public function testOhneFreigabeInnerhalbDerHoechstwartezeitKeinWarten(): void
    {
        // Andere Prozesse haben die nächsten Freigaben schon reserviert
        $uhr = new MockClock('2026-11-23 12:00:00');
        $speicher = new DrosselSpeicherImArbeitsspeicher();
        $speicher->reserviere(self::sekunden($uhr), Drossel::HOECHSTWARTEZEIT_SEKUNDEN + 1.0, self::sekunden($uhr));
        $drossel = new Drossel($uhr, $speicher);

        self::assertNull($drossel->warteAufFreigabe());

        self::assertSame('2026-11-23 12:00:00', $uhr->now()->format('Y-m-d H:i:s'));
    }

    public function testWartetHoechstensDieHoechstwartezeit(): void
    {
        $uhr = new MockClock('2026-11-23 12:00:00');
        $speicher = new DrosselSpeicherImArbeitsspeicher();
        $speicher->reserviere(self::sekunden($uhr), Drossel::HOECHSTWARTEZEIT_SEKUNDEN, self::sekunden($uhr));
        $drossel = new Drossel($uhr, $speicher);

        self::assertSame(Drossel::HOECHSTWARTEZEIT_SEKUNDEN, $drossel->warteAufFreigabe());

        self::assertSame(
            '2026-11-23 12:00:00',
            $uhr->now()->modify(\sprintf('-%d seconds', (int) Drossel::HOECHSTWARTEZEIT_SEKUNDEN))->format('Y-m-d H:i:s'),
        );
    }

    public function testUnterbrochenesWartenWartetBisZurFreigabeWeiter(): void
    {
        // Ein Signal (z. B. SIGTERM beim Stoppen des Workers) beendet sleep() vorzeitig,
        // hier nach höchstens 0,3 s. Die Drossel wartet trotzdem die volle Sekunde (#131).
        $uhr = new UnterbrocheneUhrAttrappe('2026-11-23 12:00:00', 0.3);
        $drossel = new Drossel($uhr, new DrosselSpeicherImArbeitsspeicher());

        $drossel->warteAufFreigabe();
        self::assertSame(1.0, $drossel->warteAufFreigabe());

        self::assertSame('12:00:01.000000', $uhr->now()->format('H:i:s.u'));
        self::assertCount(4, $uhr->schlafzeiten);
    }

    public function testUnterbrochenesWartenHaeltDenAbstandAuchUeberMehrereAnfragen(): void
    {
        $uhr = new UnterbrocheneUhrAttrappe('2026-11-23 12:00:00', 0.5);
        $speicher = new DrosselSpeicherImArbeitsspeicher();
        $app = new Drossel($uhr, $speicher);
        $worker = new Drossel($uhr, $speicher);

        $app->warteAufFreigabe();
        $worker->warteAufFreigabe();
        $app->warteAufFreigabe();

        self::assertSame('12:00:02.000000', $uhr->now()->format('H:i:s.u'));
    }

    private static function sekunden(MockClock $uhr): float
    {
        return (float) $uhr->now()->format('U.u');
    }
}
