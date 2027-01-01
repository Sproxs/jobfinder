<?php

declare(strict_types=1);

namespace App\Service\Sichtung;

use App\Entity\AutomatischeBewerbungZustand;
use App\Entity\Bewerbungsstand;
use App\Entity\Sichtung;
use App\Repository\AutomatischeBewerbungRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Wechselt den Bewerbungsstand eines Treffers und speichert ihn (Konzept § 4.5): Der Jobsuchende kann frei
 * zwischen allen Ständen wechseln, jeder Wechsel kommt in den Verlauf. Einen Verwerfgrund gibt es nur beim
 * Wechsel auf „Verworfen“, er ist optional. Ob der Treffer dem Jobsuchenden gehört, prüft der Aufrufer.
 *
 * „Merken“ (der Wechsel auf „Gemerkt“, gespeichert `interessant`) stößt selbst nichts an (#344); eine Bewerbung startet
 * „Bewerben“ (Bewerben). „Verwerfen“ stoppt eine noch nicht verschickte automatische Bewerbung wie „Stoppen“: Die
 * Automatik fasst den Treffer danach nicht mehr an, bis der Jobsuchende „Bewerben“ tippt.
 */
final class Bewerbungsstandwechsel
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
        private readonly AutomatischeBewerbungRepository $bewerbungen,
    ) {
    }

    /**
     * @throws \LogicException           wenn die Sichtung kein Treffer ist
     * @throws \InvalidArgumentException wenn ein Verwerfgrund für einen anderen Stand als „Verworfen“ kommt
     */
    public function wechseln(Sichtung $sichtung, Bewerbungsstand $nach, ?string $verwerfgrund = null): void
    {
        $jetzt = $this->clock->now();
        $wunschVorher = $sichtung->istBewerbenGewuenscht();
        $sichtung->standWechseln($nach, $jetzt, $verwerfgrund);
        if (Bewerbungsstand::Verworfen === $nach && ($wunschVorher || $this->hatOffeneBewerbung($sichtung))) {
            $sichtung->bewerbungStoppen($jetzt);
        }
        $this->entityManager->flush();
    }

    /**
     * Ob der Treffer eine automatische Bewerbung hat, die noch nicht an die Firma verschickt ist.
     */
    private function hatOffeneBewerbung(Sichtung $sichtung): bool
    {
        $bewerbung = $this->bewerbungen->vonSichtung($sichtung);

        return null !== $bewerbung && AutomatischeBewerbungZustand::Verschickt !== $bewerbung->getZustand();
    }
}
