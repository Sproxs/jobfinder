<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Message\QuellenLaufNachricht;
use App\Service\Ba\BaLauf;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Exception\HandlerFailedException;

/**
 * Scheitert ein Schritt eines Quellenlaufs endgültig (nach allen Wiederholungen, die Message geht in den
 * Failure-Transport), wird der Lauf mit dem Fehler abgeschlossen. Sonst bliebe er auf der Statusseite
 * „läuft oder abgebrochen“, und die übrigen Abfragen laufen ohnehin weiter.
 */
#[AsEventListener]
final readonly class QuellenLaufAbbrechen
{
    public function __construct(
        private BaLauf $baLauf,
        private ManagerRegistry $doctrine,
    ) {
    }

    public function __invoke(WorkerMessageFailedEvent $event): void
    {
        $nachricht = $event->getEnvelope()->getMessage();
        if ($event->willRetry() || !$nachricht instanceof QuellenLaufNachricht) {
            return;
        }

        // Ein Datenbankfehler im Handler schließt den EntityManager; zum Protokollieren braucht es einen neuen.
        $entityManager = $this->doctrine->getManager();
        if ($entityManager instanceof EntityManagerInterface && !$entityManager->isOpen()) {
            $this->doctrine->resetManager();
        }

        $fehler = $event->getThrowable();
        if ($fehler instanceof HandlerFailedException) {
            $fehler = $fehler->getPrevious() ?? $fehler;
        }
        $this->baLauf->abbrechen($nachricht->quellenLaufId(), $fehler->getMessage());
    }
}
