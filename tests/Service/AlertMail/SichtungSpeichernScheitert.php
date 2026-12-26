<?php

declare(strict_types=1);

namespace App\Tests\Service\AlertMail;

use App\Entity\Sichtung;
use Doctrine\ORM\Event\OnFlushEventArgs;

/**
 * Lässt das Speichern einer Sichtung scheitern, ab dem genannten Flush mit einer geänderten Sichtung. Simuliert einen
 * Datenbankfehler beim Neu-Sichten.
 */
final class SichtungSpeichernScheitert
{
    private int $flushesMitSichtung = 0;

    public function __construct(
        private readonly int $abDemWievieltenMal,
    ) {
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        $unitOfWork = $args->getObjectManager()->getUnitOfWork();
        $sichtungen = array_filter(
            [...$unitOfWork->getScheduledEntityInsertions(), ...$unitOfWork->getScheduledEntityUpdates()],
            static fn (object $entitaet): bool => $entitaet instanceof Sichtung,
        );
        if ([] === $sichtungen) {
            return;
        }
        if (++$this->flushesMitSichtung >= $this->abDemWievieltenMal) {
            throw new \RuntimeException('Speichern der Sichtung gescheitert');
        }
    }
}
