<?php

declare(strict_types=1);

namespace App\Service\Sichtung;

/**
 * Wo eine Stelle vom Wohnort eines Jobsuchenden aus liegt (Konzept § 4.5). Eine Entfernung gibt es nur,
 * wenn der Wohnort gefunden wurde und mindestens ein Ort der Stelle Koordinaten hat.
 */
final readonly class Ortslage
{
    /**
     * @param bool     $wohnortBekannt       Wohnort mit Koordinaten vorhanden
     * @param bool     $stelleHatKoordinaten mindestens ein Ort der Stelle hat Koordinaten
     * @param int|null $entfernungKm         Luftlinie zum nächstgelegenen Ort mit Koordinaten, ganze km
     */
    public function __construct(
        public bool $wohnortBekannt,
        public bool $stelleHatKoordinaten,
        public ?int $entfernungKm,
    ) {
        $messbar = $wohnortBekannt && $stelleHatKoordinaten;

        if ($messbar && null === $entfernungKm) {
            throw new \InvalidArgumentException('Mit Wohnort und Koordinaten braucht die Ortslage eine Entfernung.');
        }

        if (!$messbar && null !== $entfernungKm) {
            throw new \InvalidArgumentException('Ohne Wohnort oder Koordinaten gibt es keine Entfernung.');
        }

        if (null !== $entfernungKm && $entfernungKm < 0) {
            throw new \InvalidArgumentException('Eine Entfernung ist nie negativ.');
        }
    }

    /**
     * Wohnort bekannt, aber kein Ort der Stelle hat Koordinaten: Die Entfernung ist unbekannt, die Stelle
     * gilt als im Umkreis (ADR 0003).
     */
    public function istOrtOhneKoordinaten(): bool
    {
        return $this->wohnortBekannt && !$this->stelleHatKoordinaten;
    }
}
