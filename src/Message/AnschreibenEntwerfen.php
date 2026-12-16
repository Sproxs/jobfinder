<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Einen Anschreiben-Entwurf zu einem Treffer schreiben (Konzept § 4.11, #215): geht an den Worker, wenn der
 * Jobsuchende in der Detailansicht „Anschreiben entwerfen“ oder „Neu entwerfen“ wählt.
 *
 * Trägt den Zeitpunkt der Anforderung: Der Handler entwirft nur, solange das Anschreiben genau diesen Entwurf erwartet.
 * So schreibt eine wiederholte Zustellung oder eine überholte Anforderung keinen zweiten Entwurf.
 */
final readonly class AnschreibenEntwerfen
{
    public function __construct(
        public int $sichtungId,
        public \DateTimeImmutable $angefordertAm,
    ) {
    }
}
