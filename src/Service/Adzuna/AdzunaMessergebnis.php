<?php

declare(strict_types=1);

namespace App\Service\Adzuna;

/**
 * Ergebnis des Messbefehls: je gestellter Abfrage eine Zeile, dazu die Summen. Gesamt zählt jede Anzeige (Adzuna-ID)
 * nur einmal, auch wenn mehrere Abfragen sie liefern; die Trefferzahl laut Adzuna ist dagegen die Summe der Abfragen.
 */
final readonly class AdzunaMessergebnis
{
    /**
     * @param list<AdzunaMesszeile> $zeilen
     */
    public function __construct(
        public array $zeilen,
        /** alle Abfragen der aktiven Suchprofile, auch die wegen des Limits nicht gestellten */
        public int $abfragenGesamt,
        public int $calls,
        public int $trefferzahlSumme,
        public int $gelesen,
        public int $vorhanden,
        public int $neu,
        public int $gehaltGeschaetzt,
        /** Adzuna hat den Zugang abgelehnt; die übrigen Abfragen wurden nicht gestellt */
        public bool $abgebrochen,
    ) {
    }

    public function nichtGestellt(): int
    {
        return $this->abfragenGesamt - $this->calls;
    }

    public function hatFehler(): bool
    {
        foreach ($this->zeilen as $zeile) {
            if (null !== $zeile->fehler) {
                return true;
            }
        }

        return false;
    }
}
