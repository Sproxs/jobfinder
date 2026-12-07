<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\Heartbeat;
use App\Repository\EinstellungRepository;
use App\Service\Heartbeat\HeartbeatPing;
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
        private HeartbeatPing $ping,
    ) {
    }

    public function __invoke(Heartbeat $heartbeat): void
    {
        $jetzt = $this->uhr->now()->format(\DATE_ATOM);

        $this->einstellungen->setzen(Heartbeat::EINSTELLUNG, $jetzt);
        $this->entityManager->flush();

        $this->logger->info('Heartbeat vom Scheduler: {zeitpunkt}', ['zeitpunkt' => $jetzt]);

        // Erst nach dem Speichern: healthchecks.io soll nur hören, was auch die Statusseite zeigt
        $this->ping->pingen();
    }
}
