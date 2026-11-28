<?php

declare(strict_types=1);

namespace App\Service\Sichtung;

/**
 * Ergebnis der Prüfung einer Stelle gegen alle aktiven Suchprofile eines Jobsuchenden (Konzept § 4.5):
 * die bestandenen Suchprofile und die Filtergründe pro gescheitertem Suchprofil.
 *
 * @phpstan-type Filtergrund array{suchprofil_id: int, suchprofil: string, gruende: list<string>}
 */
final readonly class Sichtungsergebnis
{
    /**
     * @param list<int>         $bestandeneSuchprofile IDs der bestandenen Suchprofile
     * @param list<Filtergrund> $filtergruende         pro gescheitertem Suchprofil, mit Namen zum Zeitpunkt des Sichtens
     */
    public function __construct(
        public array $bestandeneSuchprofile,
        public array $filtergruende,
    ) {
    }

    public function istBestanden(): bool
    {
        return [] !== $this->bestandeneSuchprofile;
    }
}
