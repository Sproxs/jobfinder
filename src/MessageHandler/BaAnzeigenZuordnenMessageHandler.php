<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\BaAnzeigenZuordnen;
use App\Service\Ba\BaLauf;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Schritt 3 eines BA-Laufs: Details holen, normalisieren, zuordnen, im Voll-Abgleich fehlende Anzeigen
 * verschwinden lassen, Quellenlauf abschließen. Die angelegten oder geänderten Stellen gehen als StellenSichten
 * an den Worker.
 */
#[AsMessageHandler]
final readonly class BaAnzeigenZuordnenMessageHandler
{
    public function __construct(
        private BaLauf $baLauf,
        private MessageBusInterface $bus,
    ) {
    }

    public function __invoke(BaAnzeigenZuordnen $nachricht): void
    {
        $folge = $this->baLauf->zuordnen($nachricht);
        if (null !== $folge) {
            $this->bus->dispatch($folge);
        }
    }
}
