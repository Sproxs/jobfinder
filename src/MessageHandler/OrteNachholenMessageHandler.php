<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\OrteNachholen;
use App\Service\Geocoding\Ortsnachholung;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class OrteNachholenMessageHandler
{
    public function __construct(
        private Ortsnachholung $nachholung,
    ) {
    }

    public function __invoke(OrteNachholen $nachholen): void
    {
        $this->nachholung->nachholen();
    }
}
