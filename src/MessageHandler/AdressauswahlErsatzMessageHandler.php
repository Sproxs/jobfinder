<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\AdressauswahlErsatz;
use App\Service\ClaudeAbo\AboAuftraege;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Wählt eine ausstehende Bewerbungsadresse über den API-Key (Korrektur zu #300); wartet die Auswahl nicht mehr seit
 * demselben Zeitpunkt, endet die Message ohne Call.
 */
#[AsMessageHandler]
final readonly class AdressauswahlErsatzMessageHandler
{
    public function __construct(
        private AboAuftraege $auftraege,
    ) {
    }

    public function __invoke(AdressauswahlErsatz $nachricht): void
    {
        $this->auftraege->adressauswahlErsetzen($nachricht->anzeigeId, $nachricht->seit);
    }
}
