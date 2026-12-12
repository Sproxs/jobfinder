<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Entity\QuellenLaufArt;
use App\Message\BaLaufStarten;
use App\Service\Ba\BaLauf;
use App\Service\Ba\BaVollAbgleichAbschluss;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Schritt 1 eines BA-Laufs (regulär oder Voll-Abgleich): Abfragen bauen, pro Abfrage einen QuellenLauf
 * anlegen und eine eigene Message für die Suche schicken. Ein Voll-Abgleich ohne eine einzige Abfrage ist sofort
 * abgeschlossen (BaVollAbgleichAbschluss).
 */
#[AsMessageHandler]
final readonly class BaLaufStartenMessageHandler
{
    public function __construct(
        private BaLauf $baLauf,
        private BaVollAbgleichAbschluss $vollAbgleichAbschluss,
        private MessageBusInterface $bus,
    ) {
    }

    public function __invoke(BaLaufStarten $nachricht): void
    {
        $auftraege = $this->baLauf->starten($nachricht->art);
        foreach ($auftraege as $auftrag) {
            $this->bus->dispatch($auftrag);
        }
        if ([] === $auftraege && QuellenLaufArt::VollAbgleich === $nachricht->art) {
            $this->vollAbgleichAbschluss->ohneAbfragen();
        }
    }
}
