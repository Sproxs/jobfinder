<?php

declare(strict_types=1);

namespace App\Service\ClaudeAbo;

use App\Entity\Jobsuchender;
use App\Message\AboAufgabeStarten;
use App\Repository\AboStartRepository;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Stößt den Start der geplanten Aufgabe an, sobald ein KI-Schritt auf das Claude-Abo zu warten beginnt (#322). Ohne
 * hinterlegtes Start-Token oder bei abgeschaltetem Starten geschieht nichts, es bleibt wie vor #322. Ob wirklich
 * gestartet wird, entscheidet der Worker (AboAufgabenstart), damit der Schritt, der wartet, nie auf Anthropic wartet.
 */
final readonly class AboAufgabeAnstossen
{
    public function __construct(
        private AboStartRepository $starts,
        private MessageBusInterface $bus,
    ) {
    }

    public function anstossen(Jobsuchender $jobsuchender): void
    {
        $start = $this->starts->von($jobsuchender);
        if (null === $start || $start->istAbgeschaltet()) {
            return;
        }
        $this->bus->dispatch(new AboAufgabeStarten((int) $jobsuchender->getId()));
    }
}
