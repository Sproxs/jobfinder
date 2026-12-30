<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Entity\Sichtung;
use App\Message\AutomatischeBewerbungAnstossen;
use App\Service\AutomatischeBewerbung\Bewerbungsauswahl;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Stößt nach einem Wechsel auf „Interessant“ die automatische Bewerbung eines Treffers an (Konzept § 4.12, #304), wenn er
 * dann noch in Frage kommt (Bewerbungsauswahl::einzelnAnstossen()).
 */
#[AsMessageHandler]
final readonly class AutomatischeBewerbungAnstossenMessageHandler
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private Bewerbungsauswahl $auswahl,
    ) {
    }

    public function __invoke(AutomatischeBewerbungAnstossen $nachricht): void
    {
        $sichtung = $this->entityManager->find(Sichtung::class, $nachricht->sichtungId);
        if (null !== $sichtung) {
            $this->auswahl->einzelnAnstossen($sichtung);
        }
    }
}
