<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\BaAnzeigenZuordnen;
use App\Service\Ba\BaLauf;
use App\Service\Ba\BaVollAbgleichAbschluss;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Schritt 3 eines BA-Laufs: Details holen, normalisieren, zuordnen, im Voll-Abgleich fehlende Anzeigen
 * verschwinden lassen, Quellenlauf abschließen. Die angelegten oder geänderten Stellen gehen als StellenSichten
 * an den Worker, bevor der Abschluss des Voll-Abgleichs läuft. War es die letzte Abfrage eines vollständigen
 * Voll-Abgleichs, verschwinden danach die Anzeigen, deren Abfragen alle nicht mehr laufen
 * (BaVollAbgleichAbschluss).
 */
#[AsMessageHandler]
final readonly class BaAnzeigenZuordnenMessageHandler
{
    public function __construct(
        private BaLauf $baLauf,
        private BaVollAbgleichAbschluss $vollAbgleichAbschluss,
        private MessageBusInterface $bus,
    ) {
    }

    public function __invoke(BaAnzeigenZuordnen $nachricht): void
    {
        $folge = $this->baLauf->zuordnen($nachricht);
        // Erst verschicken, dann abschließen: Der Lauf ist jetzt beendet, eine erneut zugestellte Message
        // ordnet nichts mehr zu. Scheiterte der Abschluss vor dem Verschicken, würden die Stellen nie gesichtet.
        if (null !== $folge) {
            $this->bus->dispatch($folge);
        }
        // Auch bei einer erneut zugestellten Message: Der Abschluss ist wiederholbar.
        $this->vollAbgleichAbschluss->nachLauf($nachricht->quellenLaufId);
    }
}
