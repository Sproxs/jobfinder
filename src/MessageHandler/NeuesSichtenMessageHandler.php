<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Entity\Jobsuchender;
use App\Message\NeuesSichten;
use App\Service\Sichtung\Sichten;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Neues Sichten für einen Jobsuchenden: alle noch ausgeschriebenen Stellen plus alle seine Treffer ab
 * „Interessant“, nach den Regeln beim neuen Sichten (Konzept § 4.5).
 */
#[AsMessageHandler]
final readonly class NeuesSichtenMessageHandler
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private Sichten $sichten,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(NeuesSichten $nachricht): void
    {
        $jobsuchender = $this->entityManager->find(Jobsuchender::class, $nachricht->jobsuchenderId);
        if (null === $jobsuchender) {
            $this->logger->info('Neues Sichten übersprungen: Jobsuchender {id} gibt es nicht mehr.', ['id' => $nachricht->jobsuchenderId]);

            return;
        }

        if ($jobsuchender->istInLoeschfrist()) {
            $this->logger->info('Neues Sichten übersprungen: Das Konto von Jobsuchendem {id} ist in der Löschfrist.', ['id' => $nachricht->jobsuchenderId]);

            return;
        }

        if ($jobsuchender->istWartend()) {
            $this->logger->info('Neues Sichten übersprungen: Das Konto von Jobsuchendem {id} wartet auf die Zulassung.', ['id' => $nachricht->jobsuchenderId]);

            return;
        }

        $bilanz = $this->sichten->alleSichten($jobsuchender);

        $this->logger->info('Neu gesichtet für Jobsuchenden {id}: {sichtungen} Sichtungen, {neueTreffer} neue Treffer, {zurueckgefallen} zurückgefallen.', [
            'id' => $nachricht->jobsuchenderId,
            'sichtungen' => $bilanz->sichtungen,
            'neueTreffer' => $bilanz->neueTreffer,
            'zurueckgefallen' => $bilanz->zurueckgefallen,
        ]);
    }
}
