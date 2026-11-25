<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\BackupErstellen;
use App\Service\Backup\Sicherung;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Ein Fehlschlag wirft nicht (er steht im BackupLauf und auf der Statusseite). Der Messenger
 * wiederholt die Sicherung deshalb nicht sofort; die nächste kommt mit dem nächsten Termin
 * oder per `app:backup`.
 */
#[AsMessageHandler]
final readonly class BackupErstellenMessageHandler
{
    public function __construct(private Sicherung $sicherung)
    {
    }

    public function __invoke(BackupErstellen $nachricht): void
    {
        $this->sicherung->erstellen();
    }
}
