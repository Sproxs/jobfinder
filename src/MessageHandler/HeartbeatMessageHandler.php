<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\Heartbeat;
use App\Repository\EinstellungRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class HeartbeatMessageHandler
{
    public function __construct(
        private EinstellungRepository $einstellungen,
        private EntityManagerInterface $entityManager,
        private ClockInterface $uhr,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(Heartbeat $heartbeat): void
    {
        $jetzt = $this->uhr->now()->format(\DATE_ATOM);

        $this->einstellungen->setzen(Heartbeat::EINSTELLUNG, $jetzt);
        $this->entityManager->flush();

        $this->logger->info('Heartbeat vom Scheduler: {zeitpunkt}', ['zeitpunkt' => $jetzt]);
    }
}
