<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\FaelligeKontenLoeschen;
use App\Service\Konto\Kontoloeschung;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class FaelligeKontenLoeschenMessageHandler
{
    public function __construct(
        private Kontoloeschung $loeschung,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(FaelligeKontenLoeschen $loeschen): void
    {
        $geloescht = $this->loeschung->faelligeLoeschen();

        // Nur die Zahl: Wer gelöscht ist, steht danach in keinem Log.
        $this->logger->info('Konten nach Ablauf der Löschfrist endgültig gelöscht: {anzahl}', ['anzahl' => $geloescht]);
    }
}
