<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\ArbeitnowLaufStarten;
use App\Service\Arbeitnow\ArbeitnowLauf;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Schritt 1 eines Arbeitnow-Laufs: QuellenLauf anlegen und das Abrufen als eigene Message schicken.
 */
#[AsMessageHandler]
final readonly class ArbeitnowLaufStartenMessageHandler
{
    public function __construct(
        private ArbeitnowLauf $arbeitnowLauf,
        private MessageBusInterface $bus,
    ) {
    }

    public function __invoke(ArbeitnowLaufStarten $nachricht): void
    {
        $this->bus->dispatch($this->arbeitnowLauf->starten());
    }
}
