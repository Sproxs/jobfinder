<?php

declare(strict_types=1);

namespace App\Service\Status;

/**
 * Ein ganzer Lauf gegen eine Quelle für die Auslastung (Konzept § 4.7): alle Abfragen (`QuellenLauf`) mit
 * demselben Start. Die Laufzeit reicht vom Start der ersten bis zum Ende der letzten Abfrage.
 */
final readonly class Laufzeit
{
    public function __construct(
        public \DateTimeImmutable $gestartet,
        /** Zahl der Abfragen dieses Laufs */
        public int $abfragen,
        /** Wie viele davon abgeschlossen sind, mit oder ohne Fehler */
        public int $beendeteAbfragen,
        /** Ende der zuletzt abgeschlossenen Abfrage; null, solange keine abgeschlossen ist */
        public ?\DateTimeImmutable $beendet,
    ) {
    }

    /**
     * Sind Abfragen offen, läuft der Lauf noch oder ist abgebrochen.
     */
    public function istAbgeschlossen(): bool
    {
        return $this->beendeteAbfragen >= $this->abfragen;
    }

    /**
     * Laufzeit in Sekunden; bei einem offenen Lauf die bisherige bis $jetzt.
     */
    public function sekunden(\DateTimeImmutable $jetzt): int
    {
        $ende = $this->istAbgeschlossen() && null !== $this->beendet ? $this->beendet : $jetzt;

        return max(0, $ende->getTimestamp() - $this->gestartet->getTimestamp());
    }
}
