<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\SessionsAufraeumen;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class SessionsAufraeumenMessageHandler
{
    public function __construct(
        private Connection $verbindung,
        private ClockInterface $uhr,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Löscht wie PdoSessionHandler::gc() jede Session, deren Ablaufzeitpunkt (`sess_lifetime`, Unix-Zeit) vor
     * jetzt liegt. Eine solche Session liest der Handler ohnehin nicht mehr.
     */
    public function __invoke(SessionsAufraeumen $aufraeumen): void
    {
        $geloescht = $this->verbindung->executeStatement(
            'DELETE FROM sessions WHERE sess_lifetime < :jetzt',
            ['jetzt' => $this->uhr->now()->getTimestamp()],
        );

        $this->logger->info('Abgelaufene Sessions gelöscht: {anzahl}', ['anzahl' => $geloescht]);
    }
}
