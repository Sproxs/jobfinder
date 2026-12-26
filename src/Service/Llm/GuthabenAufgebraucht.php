<?php

declare(strict_types=1);

namespace App\Service\Llm;

/**
 * Das Guthaben im Anthropic-Konto hinter dem Key ist aufgebraucht (ADR 0006, K5, #285). Über diesen Key gehen dann eine
 * Stunde lang keine Calls fürs Bewerten raus; danach wird es wieder versucht. Was der Jobsuchende selbst anstößt
 * (Anschreiben entwerfen und überarbeiten, Vorausfüllen), fragt trotzdem an.
 */
final class GuthabenAufgebraucht extends LlmPausiert
{
    /**
     * @param \DateTimeImmutable $bis            Ende der Pause: ab dann geht über den Key wieder ein Call raus
     * @param bool               $ueberBetreiber ob es der Key des Admins ist (KI-Freigabe): Dann ist das Guthaben des
     *                                           Betreibers aufgebraucht, nicht das des Jobsuchenden (#288)
     */
    public function __construct(public readonly \DateTimeImmutable $bis, public readonly bool $ueberBetreiber = false)
    {
        parent::__construct(\sprintf(
            'Guthaben im Anthropic-Konto aufgebraucht; über diesen Key wird es ab %s wieder versucht.',
            $bis->setTimezone(new \DateTimeZone(Kalendertag::ZEITZONE))->format('d.m.Y H:i'),
        ));
    }
}
