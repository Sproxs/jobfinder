<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\TextlesungErsatz;
use App\Service\ClaudeAbo\AboAuftraege;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Lässt die KI einen Anzeigentext über den API-Key lesen, wenn das Lesen aussteht (#326); wartet es nicht mehr seit
 * demselben Zeitpunkt, endet die Message ohne Call.
 */
#[AsMessageHandler]
final readonly class TextlesungErsatzMessageHandler
{
    public function __construct(
        private AboAuftraege $auftraege,
    ) {
    }

    public function __invoke(TextlesungErsatz $nachricht): void
    {
        $this->auftraege->textlesungErsetzen($nachricht->anzeigeId, $nachricht->seit);
    }
}
