<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Entity\Sichtung;
use App\Message\AboErsatz;
use App\Repository\AnschreibenRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Führt einen KI-Schritt, der auf das Claude-Abo gewartet hat, über den API-Key aus (#306): mit denselben Handlern und
 * Prüfungen wie ein Entwurf, eine Überarbeitung oder eine Vorbereitung über den API-Key, nur ohne erneutes Warten auf
 * das Abo. Erwartet das Anschreiben oder die Bewerbung den Schritt nicht mehr, endet die Message ohne Call.
 */
#[AsMessageHandler]
final readonly class AboErsatzMessageHandler
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private AnschreibenRepository $anschreiben,
        private AnschreibenEntwerfenMessageHandler $entwerfen,
        private AnschreibenUeberarbeitenMessageHandler $ueberarbeiten,
        private AutomatischeBewerbungVorbereitenMessageHandler $vorbereiten,
    ) {
    }

    public function __invoke(AboErsatz $nachricht): void
    {
        if ($nachricht->bewerbung) {
            $this->vorbereiten->verarbeiten($nachricht->sichtungId, $nachricht->am, true);

            return;
        }
        $sichtung = $this->entityManager->find(Sichtung::class, $nachricht->sichtungId);
        $anschreiben = null === $sichtung ? null : $this->anschreiben->vonSichtung($sichtung);
        if (null !== $anschreiben?->getAnweisung()) {
            $this->ueberarbeiten->verarbeiten($nachricht->sichtungId, $nachricht->am, true);
        } else {
            $this->entwerfen->verarbeiten($nachricht->sichtungId, $nachricht->am, true);
        }
    }
}
