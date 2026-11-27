<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Schritt 3 eines BA-Laufs: für die gefundenen Anzeigen einer Abfrage Details holen,
 * normalisieren, Stellen zuordnen, beim Voll-Abgleich fehlende Anzeigen verschwinden lassen
 * und den Quellenlauf abschließen.
 */
final readonly class BaAnzeigenZuordnen implements QuellenLaufNachricht
{
    /**
     * @param list<array<mixed>> $eintraege    Einträge aus `ergebnisliste` der Suche, roh
     * @param bool               $vollstaendig ob die Suche alle Treffer geliefert hat
     * @param string|null        $fehler       Fehler der Suche (HTTP-Status, Timeout, kaputte Antwort)
     * @param int                $teilabfragen in wie viele Teilabfragen der Voll-Abgleich die Abfrage zerlegt hat
     */
    public function __construct(
        public int $quellenLaufId,
        public array $eintraege,
        public bool $vollstaendig,
        public ?string $fehler,
        public int $teilabfragen = 0,
    ) {
    }

    public function quellenLaufId(): int
    {
        return $this->quellenLaufId;
    }
}
