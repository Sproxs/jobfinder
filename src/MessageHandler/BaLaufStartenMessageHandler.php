<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\BaLaufStarten;
use App\Service\Ba\BaLauf;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Schritt 1 eines BA-Laufs (regulär oder Voll-Abgleich): Abfragen bauen, pro Abfrage einen QuellenLauf
 * anlegen und eine eigene Message für die Suche schicken.
 */
#[AsMessageHandler]
final readonly class BaLaufStartenMessageHandler
{
    public function __construct(
        private BaLauf $baLauf,
        private MessageBusInterface $bus,
    ) {
    }

    public function __invoke(BaLaufStarten $nachricht): void
    {
        foreach ($this->baLauf->starten($nachricht->art) as $auftrag) {
            $this->bus->dispatch($auftrag);
        }
    }
}
