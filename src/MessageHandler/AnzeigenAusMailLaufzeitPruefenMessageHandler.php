<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\AnzeigenAusMailLaufzeitPruefen;
use App\Service\AlertMail\AnzeigenAusMailLaufzeit;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class AnzeigenAusMailLaufzeitPruefenMessageHandler
{
    public function __construct(
        private AnzeigenAusMailLaufzeit $laufzeit,
    ) {
    }

    public function __invoke(AnzeigenAusMailLaufzeitPruefen $pruefen): void
    {
        $this->laufzeit->pruefen();
    }
}
