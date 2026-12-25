<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\FaelligeTagesmailsEinplanen;
use App\Service\Tagesmail\Tagesmailversand;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class FaelligeTagesmailsEinplanenMessageHandler
{
    public function __construct(
        private Tagesmailversand $versand,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(FaelligeTagesmailsEinplanen $einplanen): void
    {
        $this->logger->info('Tagesmail: {anzahl} Konten eingeplant', ['anzahl' => $this->versand->faelligeEinplanen()]);
    }
}
