<?php

declare(strict_types=1);

namespace App\Service\Zuordnung;

use App\Entity\Anzeige;
use App\Entity\Stelle;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Markiert Anzeigen, die ihre Quelle nicht mehr liefert, als verschwunden. Hat eine Stelle danach
 * keine aktive Anzeige mehr, ist sie nicht mehr ausgeschrieben (Konzept § 4.4 Punkt 4).
 * Wann eine Anzeige als verschwunden gilt, entscheidet der Aufrufer (bei der BA der Voll-Abgleich).
 */
final readonly class VerschwundeneAnzeigen
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ClockInterface $uhr,
    ) {
    }

    /**
     * @param iterable<Anzeige> $anzeigen
     */
    public function markieren(iterable $anzeigen): void
    {
        $jetzt = $this->uhr->now();

        /** @var array<int, Stelle> $stellen */
        $stellen = [];
        foreach ($anzeigen as $anzeige) {
            $anzeige->alsVerschwundenMarkieren($jetzt);
            $stelle = $anzeige->getStelle();
            $stellen[spl_object_id($stelle)] = $stelle;
        }

        foreach ($stellen as $stelle) {
            if (!$stelle->hatAktiveAnzeige()) {
                $stelle->alsNichtMehrAusgeschriebenMarkieren($jetzt);
            }
        }

        $this->entityManager->flush();
    }
}
