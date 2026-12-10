<?php

declare(strict_types=1);

namespace App\Service\Sichtung;

use App\Entity\Sichtung;
use App\Service\Bewertung\BewertungAnstossen;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * „Trotzdem aufnehmen“ (Konzept § 4.5): Eine gescheiterte Sichtung wird dauerhaft Treffer und startet bei
 * „Neu“; ein neues Sichten ändert daran nichts. Ob die Sichtung dem Jobsuchenden gehört, prüft der Aufrufer.
 * Wird sie dabei zum Treffer, geht sie zum Bewerten an den Worker, wenn sie noch keine Bewertung hat (Konzept § 3).
 */
final class ManuellAufnehmen
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
        private readonly BewertungAnstossen $bewertungAnstossen,
    ) {
    }

    public function aufnehmen(Sichtung $sichtung): void
    {
        $warTreffer = $sichtung->istTreffer();
        $sichtung->manuellAufnehmen($this->clock->now());
        $this->entityManager->flush();

        if (!$warTreffer) {
            $this->bewertungAnstossen->fuerNeueTreffer([$sichtung]);
        }
    }
}
