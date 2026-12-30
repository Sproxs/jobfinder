<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\AboAuftraegeErsetzen;
use App\Service\ClaudeAbo\AboAuftraege;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class AboAuftraegeErsetzenMessageHandler
{
    public function __construct(
        private AboAuftraege $auftraege,
        private ClockInterface $uhr,
    ) {
    }

    public function __invoke(AboAuftraegeErsetzen $nachricht): void
    {
        $this->auftraege->ersetzen($this->uhr->now());
    }
}
