<?php

declare(strict_types=1);

namespace App\Service\Status;

use App\Entity\QuellenLauf;

/**
 * Was die Statusseite zeigt.
 */
final readonly class Status
{
    /**
     * @param list<QuellenLauf> $quellenlaeufe neueste zuerst
     */
    public function __construct(
        public array $quellenlaeufe,
        public int $fehlgeschlageneMessages,
        public ?\DateTimeImmutable $letzterHeartbeat,
        public bool $heartbeatUeberfaellig,
    ) {
    }
}
