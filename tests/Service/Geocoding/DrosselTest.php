<?php

declare(strict_types=1);

namespace App\Tests\Service\Geocoding;

use App\Service\Geocoding\Drossel;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class DrosselTest extends TestCase
{
    public function testErsteAnfrageWartetNicht(): void
    {
        $uhr = new MockClock('2026-11-23 12:00:00');
        $drossel = new Drossel($uhr);

        $drossel->warteAufFreigabe();

        self::assertSame('2026-11-23 12:00:00', $uhr->now()->format('Y-m-d H:i:s'));
    }

    public function testZweiteAnfrageDirektDanachWartetEineSekunde(): void
    {
        $uhr = new MockClock('2026-11-23 12:00:00');
        $drossel = new Drossel($uhr);

        $drossel->warteAufFreigabe();
        $drossel->warteAufFreigabe();

        self::assertSame('2026-11-23 12:00:01', $uhr->now()->format('Y-m-d H:i:s'));
    }

    public function testWartetNurDieFehlendeZeit(): void
    {
        $uhr = new MockClock('2026-11-23 12:00:00');
        $drossel = new Drossel($uhr);

        $drossel->warteAufFreigabe();
        $uhr->sleep(0.3);
        $drossel->warteAufFreigabe();

        self::assertSame('2026-11-23 12:00:01', $uhr->now()->format('Y-m-d H:i:s'));
    }

    public function testNachMehrAlsEinerSekundeKeinWarten(): void
    {
        $uhr = new MockClock('2026-11-23 12:00:00');
        $drossel = new Drossel($uhr);

        $drossel->warteAufFreigabe();
        $uhr->sleep(5);
        $drossel->warteAufFreigabe();

        self::assertSame('2026-11-23 12:00:05', $uhr->now()->format('Y-m-d H:i:s'));
    }

    public function testZehnAnfragenBrauchenNeunSekunden(): void
    {
        $uhr = new MockClock('2026-11-23 12:00:00');
        $drossel = new Drossel($uhr);

        for ($i = 0; $i < 10; ++$i) {
            $drossel->warteAufFreigabe();
        }

        self::assertSame('2026-11-23 12:00:09', $uhr->now()->format('Y-m-d H:i:s'));
    }
}
