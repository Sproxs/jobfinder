<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\RemoteModus;
use PHPUnit\Framework\TestCase;

final class RemoteModusTest extends TestCase
{
    public function testKenntGenauDreiModiOhneVorOrtOkay(): void
    {
        self::assertSame(
            ['egal' => 'egal', 'nur_remote' => 'nur remote', 'remote_oder_hybrid' => 'remote oder hybrid'],
            array_combine(
                array_map(static fn (RemoteModus $modus): string => $modus->value, RemoteModus::cases()),
                array_map(static fn (RemoteModus $modus): string => $modus->bezeichnung(), RemoteModus::cases()),
            ),
        );
    }

    public function testNurNurRemoteHatKeinenUmkreis(): void
    {
        self::assertFalse(RemoteModus::NurRemote->hatUmkreis());
        self::assertTrue(RemoteModus::Egal->hatUmkreis());
        self::assertTrue(RemoteModus::RemoteOderHybrid->hatUmkreis());
    }
}
