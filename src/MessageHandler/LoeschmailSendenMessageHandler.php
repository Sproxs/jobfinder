<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\LoeschmailSenden;
use App\Service\Konto\Kontoloeschung;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class LoeschmailSendenMessageHandler
{
    public function __construct(
        private Kontoloeschung $loeschung,
    ) {
    }

    public function __invoke(LoeschmailSenden $senden): void
    {
        $this->loeschung->mailVerschicken($senden->kontoLinkId);
    }
}
