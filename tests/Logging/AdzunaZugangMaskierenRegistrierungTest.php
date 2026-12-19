<?php

declare(strict_types=1);

namespace App\Tests\Logging;

use App\Logging\AdzunaZugangMaskierenProcessor;
use Monolog\Logger;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class AdzunaZugangMaskierenRegistrierungTest extends KernelTestCase
{
    /**
     * Wie beim PingUrlMaskierenProcessor: ohne Kanal hängt er an allen Loggern, auch an `http_client`, der jede
     * Anfrage samt URL (und damit app_id und app_key) ins Log schreibt.
     */
    public function testDerProcessorHaengtAmLogger(): void
    {
        self::bootKernel();

        $logger = self::getContainer()->get(LoggerInterface::class);

        self::assertInstanceOf(Logger::class, $logger);
        self::assertCount(1, array_filter(
            $logger->getProcessors(),
            static fn (callable $p): bool => $p instanceof AdzunaZugangMaskierenProcessor,
        ));
    }
}
