<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\NachTrennenSichten;
use App\Service\Sichtung\Sichten;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Nach dem Trennen beide Stellen für alle Jobsuchenden mit aktivem Suchprofil sichten (Konzept § 4.4 Punkt 3).
 */
#[AsMessageHandler]
final readonly class NachTrennenSichtenMessageHandler
{
    public function __construct(
        private Sichten $sichten,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(NachTrennenSichten $nachricht): void
    {
        $bilanz = $this->sichten->nachTrennenSichten($nachricht->alteStelleId, $nachricht->neueStelleId);
        $this->logger->info('Stellen {alt} und {neu} nach dem Trennen gesichtet: {sichtungen} Sichtungen, {neueTreffer} neue Treffer, {zurueckgefallen} zurückgefallen.', [
            'alt' => $nachricht->alteStelleId,
            'neu' => $nachricht->neueStelleId,
            'sichtungen' => $bilanz->sichtungen,
            'neueTreffer' => $bilanz->neueTreffer,
            'zurueckgefallen' => $bilanz->zurueckgefallen,
        ]);
    }
}
