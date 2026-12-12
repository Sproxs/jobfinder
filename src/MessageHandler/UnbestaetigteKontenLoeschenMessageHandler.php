<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\UnbestaetigteKontenLoeschen;
use App\Repository\JobsuchenderRepository;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class UnbestaetigteKontenLoeschenMessageHandler
{
    public function __construct(
        private JobsuchenderRepository $jobsuchende,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(UnbestaetigteKontenLoeschen $loeschen): void
    {
        $geloescht = $this->jobsuchende->loescheNieBestaetigte($this->clock->now());

        $this->logger->info('Nie bestätigte Konten gelöscht: {anzahl}', ['anzahl' => $geloescht]);
    }
}
