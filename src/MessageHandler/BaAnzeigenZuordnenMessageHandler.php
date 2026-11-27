<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\BaAnzeigenZuordnen;
use App\Service\Ba\BaLauf;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Schritt 3 eines BA-Laufs: Details holen, normalisieren, zuordnen, im Voll-Abgleich fehlende Anzeigen
 * verschwinden lassen, Quellenlauf abschließen.
 */
#[AsMessageHandler]
final readonly class BaAnzeigenZuordnenMessageHandler
{
    public function __construct(private BaLauf $baLauf)
    {
    }

    public function __invoke(BaAnzeigenZuordnen $nachricht): void
    {
        $this->baLauf->zuordnen($nachricht);
    }
}
