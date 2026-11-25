<?php

declare(strict_types=1);

namespace App\Tests\Service\Backup;

use App\Service\Backup\Dateigroesse;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class DateigroesseTest extends TestCase
{
    #[TestWith([0, '0 B'])]
    #[TestWith([1023, '1023 B'])]
    #[TestWith([1024, '1,0 KB'])]
    #[TestWith([1536, '1,5 KB'])]
    #[TestWith([3 * 1024 * 1024, '3,0 MB'])]
    #[TestWith([5 * 1024 * 1024 * 1024, '5,0 GB'])]
    #[TestWith([2048 * 1024 * 1024 * 1024, '2.048,0 GB'])]
    public function testLesbar(int $bytes, string $erwartet): void
    {
        self::assertSame($erwartet, Dateigroesse::lesbar($bytes));
    }
}
