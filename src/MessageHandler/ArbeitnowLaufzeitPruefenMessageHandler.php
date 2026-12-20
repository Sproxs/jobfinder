<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\ArbeitnowLaufzeitPruefen;
use App\Service\Arbeitnow\ArbeitnowLaufzeit;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class ArbeitnowLaufzeitPruefenMessageHandler
{
    public function __construct(
        private ArbeitnowLaufzeit $laufzeit,
    ) {
    }

    public function __invoke(ArbeitnowLaufzeitPruefen $pruefen): void
    {
        $this->laufzeit->pruefen();
    }
}
