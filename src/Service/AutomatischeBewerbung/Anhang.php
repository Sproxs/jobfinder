<?php

declare(strict_types=1);

namespace App\Service\AutomatischeBewerbung;

use App\Entity\Mappe;

/**
 * Der Anhang einer Bewerbung (Festlegung 7, #303): der Lebenslauf als eine PDF, Zeugnisse und Sonstiges als zweite,
 * dazu die Einträge zum Festhalten wie bei der Mappe.
 *
 * @phpstan-import-type MappenEintrag from Mappe
 */
final readonly class Anhang
{
    /**
     * @param list<Anhangdatei>   $dateien
     * @param list<MappenEintrag> $eintraege die angehängten Dokumente in Reihenfolge, Namen verschlüsselt
     */
    public function __construct(
        public array $dateien,
        public array $eintraege,
    ) {
    }

    public function groesse(): int
    {
        return array_sum(array_map(static fn (Anhangdatei $datei): int => \strlen($datei->inhalt), $this->dateien));
    }
}
