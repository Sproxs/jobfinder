<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\BewerbungenVerschicken;
use App\Service\AutomatischeBewerbung\AutomatischeBewerbungVersand;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Die Prüfung jede Minute, welche automatische Bewerbung jetzt rausgeht (Konzept § 4.12, #333). Scheitert eine
 * Bewerbung unerwartet, gehen die übrigen weiter (AutomatischeBewerbungVersand); eine Ausnahme außerhalb davon geht an
 * den Messenger. Nachgetragene Adressen sieht weiter der Lauf alle 15 Minuten durch (AutomatischBewerbenMessageHandler).
 */
#[AsMessageHandler]
final readonly class BewerbungenVerschickenMessageHandler
{
    public function __construct(
        private AutomatischeBewerbungVersand $versand,
    ) {
    }

    public function __invoke(BewerbungenVerschicken $nachricht): void
    {
        $this->versand->verschickenWasDranIst();
    }
}
