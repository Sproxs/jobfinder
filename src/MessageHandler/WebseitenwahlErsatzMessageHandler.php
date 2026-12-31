<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\WebseitenwahlErsatz;
use App\Service\ClaudeAbo\AboAuftraege;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Wählt die Bewerbungsadresse auf der Webseite der Firma über den API-Key, wenn die Auswahl aussteht (#327); wartet sie
 * nicht mehr seit demselben Zeitpunkt, endet die Message ohne Call.
 */
#[AsMessageHandler]
final readonly class WebseitenwahlErsatzMessageHandler
{
    public function __construct(
        private AboAuftraege $auftraege,
    ) {
    }

    public function __invoke(WebseitenwahlErsatz $nachricht): void
    {
        $this->auftraege->webseitenwahlErsetzen($nachricht->anzeigeId, $nachricht->seit);
    }
}
