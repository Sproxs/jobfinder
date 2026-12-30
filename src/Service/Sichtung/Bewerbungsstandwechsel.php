<?php

declare(strict_types=1);

namespace App\Service\Sichtung;

use App\Entity\Bewerbungsstand;
use App\Entity\Sichtung;
use App\Service\AutomatischeBewerbung\Bewerbungsauswahl;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Wechselt den Bewerbungsstand eines Treffers und speichert ihn (Konzept § 4.5): Der Jobsuchende kann frei
 * zwischen allen Ständen wechseln, jeder Wechsel kommt in den Verlauf. Einen Verwerfgrund gibt es nur beim
 * Wechsel auf „Verworfen“, er ist optional. Ob der Treffer dem Jobsuchenden gehört, prüft der Aufrufer.
 *
 * Bei eingeschaltetem Versand heißt ein Wechsel auf „Interessant“ „bitte bewerben“ (Konzept § 4.12, #304): Er stößt die
 * automatische Bewerbung sofort an (Bewerbungsauswahl::nachInteressant()).
 */
final class Bewerbungsstandwechsel
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
        private readonly Bewerbungsauswahl $auswahl,
    ) {
    }

    /**
     * @throws \LogicException           wenn die Sichtung kein Treffer ist
     * @throws \InvalidArgumentException wenn ein Verwerfgrund für einen anderen Stand als „Verworfen“ kommt
     */
    public function wechseln(Sichtung $sichtung, Bewerbungsstand $nach, ?string $verwerfgrund = null): void
    {
        $vorher = $sichtung->getBewerbungsstand();
        $sichtung->standWechseln($nach, $this->clock->now(), $verwerfgrund);
        $this->entityManager->flush();
        if (Bewerbungsstand::Interessant === $nach && Bewerbungsstand::Interessant !== $vorher) {
            $this->auswahl->nachInteressant($sichtung);
        }
    }
}
