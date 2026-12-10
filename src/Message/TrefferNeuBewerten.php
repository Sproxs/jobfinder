<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Einen Treffer neu bewerten (Konzept § 4.6 „Neu bewerten nur per Button“): geht an den Worker, wenn der
 * Jobsuchende in der Detailansicht „Neu bewerten“ oder in der Trefferliste „alle offenen neu bewerten“ wählt.
 *
 * Der Handler legt eine zusätzliche Bewertung an, aber nur, wenn seit dem Wunsch noch keine entstanden ist; so
 * erzeugt eine wiederholte Zustellung keine zweite. Am Tageslimit wartet die Message bis zum nächsten Tag.
 */
final readonly class TrefferNeuBewerten
{
    /** Zeitpunkt des Wunsches, auf ganze Sekunden gekürzt wie die gespeicherten Zeitpunkte der Bewertungen */
    public \DateTimeImmutable $angefordertAm;

    public function __construct(
        public int $sichtungId,
        \DateTimeImmutable $angefordertAm,
    ) {
        $this->angefordertAm = $angefordertAm->setTime(
            (int) $angefordertAm->format('G'),
            (int) $angefordertAm->format('i'),
            (int) $angefordertAm->format('s'),
        );
    }
}
