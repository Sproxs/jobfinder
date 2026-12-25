<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\AlertPostfachLesen;
use App\Service\AlertMail\AlertPostfachLauf;
use App\Service\AlertMail\NichtErkannteMails;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class AlertPostfachLesenMessageHandler
{
    public function __construct(
        private NichtErkannteMails $nichtErkannteMails,
        private AlertPostfachLauf $lauf,
    ) {
    }

    public function __invoke(AlertPostfachLesen $lesen): void
    {
        // Auch ohne eingerichtetes Postfach, damit aufgehobene Mails nicht länger als 30 Tage bleiben
        $this->nichtErkannteMails->abgelaufeneLoeschen();
        $this->lauf->lesen();
    }
}
