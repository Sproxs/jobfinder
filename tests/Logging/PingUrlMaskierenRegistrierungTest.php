<?php

declare(strict_types=1);

namespace App\Tests\Logging;

use App\Logging\PingUrlMaskierenProcessor;
use Monolog\Logger;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class PingUrlMaskierenRegistrierungTest extends KernelTestCase
{
    /**
     * Ein Processor ohne Kanal hängt am Prototyp aller Logger, also auch an `http_client`,
     * und wirkt damit vor jedem Handler (Konsole des Workers und fingers_crossed).
     */
    public function testDerProcessorHaengtAmLogger(): void
    {
        self::bootKernel();

        $logger = self::getContainer()->get(LoggerInterface::class);

        self::assertInstanceOf(Logger::class, $logger);
        $processoren = array_filter(
            $logger->getProcessors(),
            static fn (callable $p): bool => $p instanceof PingUrlMaskierenProcessor,
        );
        self::assertCount(1, $processoren);
    }
}
