<?php

declare(strict_types=1);

namespace App\Service\Sichtung;

use App\Entity\Sichtung;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * „Trotzdem aufnehmen“ (Konzept § 4.5): Eine gescheiterte Sichtung wird dauerhaft Treffer und startet bei
 * „Neu“; ein neues Sichten ändert daran nichts. Ob die Sichtung dem Jobsuchenden gehört, prüft der Aufrufer.
 */
final class ManuellAufnehmen
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
    ) {
    }

    public function aufnehmen(Sichtung $sichtung): void
    {
        $sichtung->manuellAufnehmen($this->clock->now());
        $this->entityManager->flush();
    }
}
