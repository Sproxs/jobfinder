<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\Jobsuchender;
use App\Entity\RemoteModus;
use App\Entity\Suchprofil;
use App\Service\Suchprofil\SuchprofilAngaben;
use PHPUnit\Framework\TestCase;

final class SuchprofilTest extends TestCase
{
    public function testUebernimmtDenUmkreis(): void
    {
        $suchprofil = self::suchprofil(RemoteModus::Egal, 30);

        self::assertSame(30, $suchprofil->getUmkreisKm());
        self::assertSame(RemoteModus::Egal, $suchprofil->getRemoteModus());
    }

    public function testNurRemoteSpeichertKeinenUmkreis(): void
    {
        $suchprofil = self::suchprofil(RemoteModus::NurRemote, 30);

        self::assertNull($suchprofil->getUmkreisKm());
        self::assertSame(RemoteModus::NurRemote, $suchprofil->getRemoteModus());
    }

    private static function suchprofil(RemoteModus $modus, ?int $umkreisKm): Suchprofil
    {
        $am = new \DateTimeImmutable('2026-11-28 10:00:00');
        $angaben = new SuchprofilAngaben();
        $angaben->name = 'Test';
        $angaben->keywords = ['PHP'];
        $angaben->remoteModus = $modus;
        $angaben->umkreisKm = $umkreisKm;

        $suchprofil = new Suchprofil(new Jobsuchender('a@example.org', $am), $am);
        $suchprofil->aendern($angaben, $am);

        return $suchprofil;
    }
}
