<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\WebseiteAbrufen;
use App\Service\Bewerbungsadresse\Webseitensuchen;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Ruft die Webseite der Firma ab und lässt die KI unter den Adressen wählen (#327); wartet der Abruf nicht mehr seit
 * demselben Zeitpunkt, endet die Message ohne Abruf.
 */
#[AsMessageHandler]
final readonly class WebseiteAbrufenMessageHandler
{
    public function __construct(
        private Webseitensuchen $suchen,
    ) {
    }

    public function __invoke(WebseiteAbrufen $nachricht): void
    {
        $this->suchen->abrufen($nachricht->anzeigeId, $nachricht->seit);
    }
}
