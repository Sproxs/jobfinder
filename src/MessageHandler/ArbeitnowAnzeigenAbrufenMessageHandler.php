<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\ArbeitnowAnzeigenAbrufen;
use App\Service\Arbeitnow\ArbeitnowLauf;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Schritt 2 eines Arbeitnow-Laufs: Feed blättern, zuordnen, Quellenlauf abschließen. Die angelegten oder geänderten
 * Stellen gehen als StellenSichten an den Worker (Konzept § 3).
 */
#[AsMessageHandler]
final readonly class ArbeitnowAnzeigenAbrufenMessageHandler
{
    public function __construct(
        private ArbeitnowLauf $arbeitnowLauf,
        private MessageBusInterface $bus,
    ) {
    }

    public function __invoke(ArbeitnowAnzeigenAbrufen $nachricht): void
    {
        $folge = $this->arbeitnowLauf->abrufen($nachricht);
        if (null !== $folge) {
            $this->bus->dispatch($folge);
        }
    }
}
