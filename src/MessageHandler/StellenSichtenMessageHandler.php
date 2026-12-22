<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\StellenSichten;
use App\Service\Sichtung\Sichten;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Pipeline-Schritt 4 nach dem Zuordnen: die angelegten oder geänderten Stellen für alle Jobsuchenden mit
 * aktivem Suchprofil sichten.
 */
#[AsMessageHandler]
final readonly class StellenSichtenMessageHandler
{
    public function __construct(
        private Sichten $sichten,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(StellenSichten $nachricht): void
    {
        $bilanz = $this->sichten->stellenSichten($nachricht->stellenIds, $nachricht->nurFuerJobsuchenden);
        $this->logger->info('{stellen} Stellen nach dem Zuordnen gesichtet: {sichtungen} Sichtungen, {neueTreffer} neue Treffer, {zurueckgefallen} zurückgefallen.', [
            'stellen' => \count($nachricht->stellenIds),
            'sichtungen' => $bilanz->sichtungen,
            'neueTreffer' => $bilanz->neueTreffer,
            'zurueckgefallen' => $bilanz->zurueckgefallen,
        ]);
    }
}
