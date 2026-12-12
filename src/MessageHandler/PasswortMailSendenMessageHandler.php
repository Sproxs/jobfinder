<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\PasswortMailSenden;
use App\Service\Konto\PasswortZuruecksetzung;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class PasswortMailSendenMessageHandler
{
    public function __construct(
        private PasswortZuruecksetzung $zuruecksetzung,
    ) {
    }

    public function __invoke(PasswortMailSenden $senden): void
    {
        $this->zuruecksetzung->mailVerschicken($senden->kontoLinkId);
    }
}
