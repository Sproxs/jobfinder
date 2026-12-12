<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\BestaetigungsmailSenden;
use App\Service\Konto\Bestaetigung;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class BestaetigungsmailSendenMessageHandler
{
    public function __construct(
        private Bestaetigung $bestaetigung,
    ) {
    }

    public function __invoke(BestaetigungsmailSenden $senden): void
    {
        $this->bestaetigung->mailVerschicken($senden->kontoLinkId);
    }
}
