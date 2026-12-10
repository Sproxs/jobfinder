<?php

declare(strict_types=1);

namespace App\Service\Bewertung;

/**
 * Was vor „alle offenen neu bewerten“ zu bestätigen ist (Konzept § 4.6): wie viele offene Treffer neu bewertet
 * werden und wie viele LLM-Calls das Tageslimit heute noch erlaubt.
 */
final readonly class Rueckfrage
{
    public function __construct(
        /** Offene Treffer (Neu, Interessant) */
        public int $anzahl,
        /** LLM-Calls, die heute noch gehen, für alle Zwecke und Jobsuchenden zusammen */
        public int $restHeute,
        public int $tageslimit,
    ) {
    }

    /**
     * Wie viele Treffer über das restliche Tageslimit gehen und erst am nächsten Tag (oder später) neu bewertet
     * werden.
     */
    public function amNaechstenTag(): int
    {
        return max(0, $this->anzahl - $this->restHeute);
    }
}
