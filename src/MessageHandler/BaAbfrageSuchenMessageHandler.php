<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\BaAbfrageSuchen;
use App\Service\Ba\BaLauf;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Schritt 2 des regulären BA-Laufs: eine Abfrage durchblättern und die Einträge zum Zuordnen weiterreichen.
 */
#[AsMessageHandler]
final readonly class BaAbfrageSuchenMessageHandler
{
    public function __construct(
        private BaLauf $baLauf,
        private MessageBusInterface $bus,
    ) {
    }

    public function __invoke(BaAbfrageSuchen $nachricht): void
    {
        $folge = $this->baLauf->suchen($nachricht);
        if (null !== $folge) {
            $this->bus->dispatch($folge);
        }
    }
}
