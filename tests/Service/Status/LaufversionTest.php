<?php

declare(strict_types=1);

namespace App\Tests\Service\Status;

use App\Service\Status\Laufversion;
use PHPUnit\Framework\TestCase;

final class LaufversionTest extends TestCase
{
    public function testImageTagUndCommit(): void
    {
        $version = new Laufversion('sha-abc1234', 'abc1234def5678901234567890abcdef12345678');

        self::assertSame('sha-abc1234', $version->imageTag);
        self::assertSame('abc1234def5678901234567890abcdef12345678', $version->commit);
        self::assertSame('abc1234', $version->kurzerCommit());
        self::assertSame('https://github.com/Sproxs/jobfinder/commit/abc1234def5678901234567890abcdef12345678', $version->commitUrl());
        self::assertTrue($version->istBekannt());
    }

    public function testLeereWerteGeltenAlsUnbekannt(): void
    {
        $version = new Laufversion('', ' ');

        self::assertNull($version->imageTag);
        self::assertNull($version->commit);
        self::assertNull($version->kurzerCommit());
        self::assertNull($version->commitUrl());
        self::assertFalse($version->istBekannt());
    }

    public function testOhneWerteAusDerUmgebung(): void
    {
        self::assertFalse((new Laufversion(null, null))->istBekannt());
    }

    public function testEinCommitOhneHexZeichenWirdNichtVerlinkt(): void
    {
        $version = new Laufversion('lokal', 'nicht-bekannt');

        self::assertNull($version->commit);
        self::assertNull($version->commitUrl());
        self::assertTrue($version->istBekannt());
    }
}
