<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Message eines Pipeline-Schritts, der zu einem Quellenlauf gehört. Scheitert sie endgültig
 * (nach allen Wiederholungen), wird der Lauf mit Fehler abgeschlossen (App\EventSubscriber\QuellenLaufAbbrechen).
 */
interface QuellenLaufNachricht
{
    public function quellenLaufId(): int;
}
