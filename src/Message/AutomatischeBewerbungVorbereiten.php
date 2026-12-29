<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Eine automatische Bewerbung vorbereiten (Konzept § 4.12, #302): Mailtext schreiben und von einer zweiten KI prüfen
 * lassen. Geht an den Worker, wenn der Jobsuchende in der Detailansicht „Bewerbung vorbereiten“ wählt oder wenn eine
 * vom Tageslimit angehaltene Vorbereitung am nächsten Tag weitergeht.
 *
 * Trägt den Zeitpunkt des Anstoßes: Der Handler arbeitet nur, solange die Bewerbung genau diesen Anstoß erwartet. So
 * löst eine wiederholte Zustellung oder ein überholter Anstoß keine zweiten Calls aus.
 */
final readonly class AutomatischeBewerbungVorbereiten
{
    public function __construct(
        public int $sichtungId,
        public \DateTimeImmutable $angestossenAm,
    ) {
    }
}
