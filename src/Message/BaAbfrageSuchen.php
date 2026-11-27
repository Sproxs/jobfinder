<?php

declare(strict_types=1);

namespace App\Message;

use App\Service\Ba\BaAbfrage;

/**
 * Schritt 2 eines BA-Laufs: eine Abfrage durchblättern. Jede Abfrage ist eine eigene Message,
 * damit eine fehlgeschlagene Abfrage die anderen nicht aufhält.
 */
final readonly class BaAbfrageSuchen implements QuellenLaufNachricht
{
    public function __construct(
        public int $quellenLaufId,
        public BaAbfrage $abfrage,
        /** Tage; null = ohne Datumsgrenze (Voll-Abgleich) */
        public ?int $veroeffentlichtseit,
    ) {
    }

    public function quellenLaufId(): int
    {
        return $this->quellenLaufId;
    }
}
