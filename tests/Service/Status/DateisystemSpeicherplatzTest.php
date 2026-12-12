<?php

declare(strict_types=1);

namespace App\Tests\Service\Status;

use App\Service\Status\DateisystemSpeicherplatz;
use PHPUnit\Framework\TestCase;

final class DateisystemSpeicherplatzTest extends TestCase
{
    public function testMisstDenFreienSpeicherplatzDesVerzeichnisses(): void
    {
        $frei = (new DateisystemSpeicherplatz(sys_get_temp_dir()))->freiAufBackupVolume();

        self::assertNotNull($frei);
        self::assertGreaterThan(0, $frei);
    }

    public function testOhneVerzeichnisNichtMessbar(): void
    {
        self::assertNull((new DateisystemSpeicherplatz(sys_get_temp_dir().'/gibt-es-nicht-'.bin2hex(random_bytes(4))))->freiAufBackupVolume());
    }
}
