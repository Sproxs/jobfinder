<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Anzeige;
use App\Entity\Jobsuchender;
use App\Repository\SichtungRepository;
use App\Service\Zuordnung\Trennen;
use App\Service\Zuordnung\TrennenNichtMoeglich;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * „Ist eigene Stelle“ eines Admins in der Detailansicht (Konzept § 4.4 Punkt 3, § 4.7 Punkt 2, #233): trennt die
 * Anzeige sofort und für alle von ihrer Stelle. Die Rückfrage davor stellt die Seite (`data-turbo-confirm`).
 * Andere bekommen 403; eine Anzeige, die der Admin am Treffer nicht sieht, gibt es für ihn nicht (404).
 */
#[IsGranted('ROLE_ADMIN')]
final class TrennenController extends AbstractController
{
    public function __construct(
        private readonly SichtungRepository $sichtungen,
        private readonly Trennen $trennen,
    ) {
    }

    #[Route('/treffer/{id}/anzeige/{anzeigeId}/trennen', name: 'anzeige_trennen', requirements: ['id' => Requirement::DIGITS, 'anzeigeId' => Requirement::DIGITS], methods: ['POST'])]
    public function trennen(int $id, int $anzeigeId, Request $request, #[CurrentUser] Jobsuchender $admin): Response
    {
        $sichtung = $this->sichtungen->trefferDes($id, $admin) ?? throw $this->createNotFoundException();
        // Nur eine Anzeige, die der Admin an diesem Treffer sieht; manuelle Anzeigen anderer gibt es für ihn nicht
        $anzeige = array_find(
            $sichtung->getStellenansicht()->getAnzeigen(),
            static fn (Anzeige $anzeige): bool => $anzeige->getId() === $anzeigeId,
        ) ?? throw $this->createNotFoundException();
        if (!$this->isCsrfTokenValid('anzeige-trennen-'.$anzeigeId, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Ungültiges CSRF-Token.');
        }

        try {
            $this->trennen->trennen($anzeige, $admin);
            $this->addFlash('erfolg', $anzeige->istManuell()
                ? 'Deine Anzeige ist jetzt eine eigene Stelle und dort dein Treffer. Dein Treffer hier bleibt an dieser Stelle; beide Stellen werden neu gesichtet.'
                : 'Die Anzeige ist jetzt eine eigene Stelle. Dein Treffer bleibt an dieser Stelle; beide Stellen werden neu gesichtet.');
        } catch (TrennenNichtMoeglich $fehler) {
            $this->addFlash('fehler', $fehler->getMessage());
        }

        return $this->redirectToRoute('treffer_detail', ['id' => $sichtung->getId(), '_fragment' => 'anzeigen'], Response::HTTP_SEE_OTHER);
    }
}
