<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Entity\Jobsuchender;
use App\Message\AboAufgabeStarten;
use App\Service\ClaudeAbo\AboAufgabenstart;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class AboAufgabeStartenMessageHandler
{
    public function __construct(
        private AboAufgabenstart $start,
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function __invoke(AboAufgabeStarten $nachricht): void
    {
        if (null === $nachricht->jobsuchenderId) {
            $this->start->faelligeStarten();

            return;
        }
        $jobsuchender = $this->entityManager->find(Jobsuchender::class, $nachricht->jobsuchenderId);
        if (null !== $jobsuchender) {
            $this->start->starten($jobsuchender);
        }
    }
}
