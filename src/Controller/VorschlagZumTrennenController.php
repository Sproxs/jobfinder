<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Anzeige;
use App\Entity\Jobsuchender;
use App\Entity\Vorschlagsergebnis;
use App\Repository\AnzeigeRepository;
use App\Repository\SichtungRepository;
use App\Service\Zuordnung\TrennenNichtMoeglich;
use App\Service\Zuordnung\VorschlaegeZumTrennen;
use App\Service\Zuordnung\VorschlagNichtMoeglich;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Vorschläge zum Trennen (Konzept § 4.4 Punkt 3, § 4.7, #234): Ein Jobsuchender ohne Admin-Rolle schlägt in der
 * Detailansicht seines Treffers „Ist eigene Stelle?“ vor; ein Admin trennt oder lehnt auf der Statusseite ab.
 * Admins schlagen nicht vor, sie trennen direkt (TrennenController).
 */
final class VorschlagZumTrennenController extends AbstractController
{
    public function __construct(
        private readonly SichtungRepository $sichtungen,
        private readonly AnzeigeRepository $anzeigen,
        private readonly VorschlaegeZumTrennen $vorschlaege,
    ) {
    }

    #[Route('/treffer/{id}/anzeige/{anzeigeId}/vorschlagen', name: 'anzeige_vorschlagen', requirements: ['id' => Requirement::DIGITS, 'anzeigeId' => Requirement::DIGITS], methods: ['POST'])]
    public function vorschlagen(int $id, int $anzeigeId, Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        if ($this->isGranted('ROLE_ADMIN')) {
            throw $this->createAccessDeniedException('Admins schlagen nicht vor, sie trennen.');
        }
        $sichtung = $this->sichtungen->trefferDes($id, $jobsuchender) ?? throw $this->createNotFoundException();
        // Nur eine Anzeige, die der Jobsuchende an diesem Treffer sieht
        $anzeige = array_find(
            $sichtung->getStellenansicht()->getAnzeigen(),
            static fn (Anzeige $anzeige): bool => $anzeige->getId() === $anzeigeId,
        ) ?? throw $this->createNotFoundException();
        if (!$this->isCsrfTokenValid('anzeige-vorschlagen-'.$anzeigeId, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Ungültiges CSRF-Token.');
        }

        try {
            if ($this->vorschlaege->vorschlagen($anzeige, $jobsuchender)) {
                $this->addFlash('erfolg', 'Danke, dein Vorschlag ist beim Admin. Bis er trennt oder ablehnt, bleibt alles, wie es ist.');
            } else {
                $bisher = $this->vorschlaege->vonJobsuchendemZu($jobsuchender, $anzeige);
                $this->addFlash('fehler', match ($bisher?->getErgebnis()) {
                    Vorschlagsergebnis::Abgelehnt => 'Dein Vorschlag zu dieser Anzeige wurde abgelehnt; du kannst ihn nicht erneut stellen.',
                    Vorschlagsergebnis::Getrennt => 'Diese Anzeige hat ein Admin auf deinen Vorschlag hin schon abgetrennt.',
                    null => 'Du hast diese Anzeige schon vorgeschlagen.',
                });
            }
        } catch (VorschlagNichtMoeglich $fehler) {
            $this->addFlash('fehler', $fehler->getMessage());
        }

        return $this->redirectToRoute('treffer_detail', ['id' => $sichtung->getId(), '_fragment' => 'anzeigen'], Response::HTTP_SEE_OTHER);
    }

    #[IsGranted('ROLE_ADMIN')]
    #[Route('/status/vorschlaege/{anzeigeId}/trennen', name: 'vorschlag_trennen', requirements: ['anzeigeId' => Requirement::DIGITS], methods: ['POST'])]
    public function trennen(int $anzeigeId, Request $request, #[CurrentUser] Jobsuchender $admin): Response
    {
        $anzeige = $this->anzeigeMitToken($anzeigeId, 'vorschlag-trennen-', $request);

        try {
            $this->vorschlaege->trennen($anzeige, $admin);
            $this->addFlash('erfolg', 'Die Anzeige ist jetzt eine eigene Stelle. Bestehende Treffer bleiben an der bisherigen Stelle; beide Stellen werden neu gesichtet.');
        } catch (TrennenNichtMoeglich $fehler) {
            $this->addFlash('fehler', $fehler->getMessage());
        }

        return $this->zurStatusseite();
    }

    #[IsGranted('ROLE_ADMIN')]
    #[Route('/status/vorschlaege/{anzeigeId}/ablehnen', name: 'vorschlag_ablehnen', requirements: ['anzeigeId' => Requirement::DIGITS], methods: ['POST'])]
    public function ablehnen(int $anzeigeId, Request $request): Response
    {
        $anzeige = $this->anzeigeMitToken($anzeigeId, 'vorschlag-ablehnen-', $request);

        $anzahl = $this->vorschlaege->ablehnen($anzeige);
        $this->addFlash('erfolg', 1 === $anzahl ? 'Vorschlag abgelehnt. Die Anzeige bleibt an ihrer Stelle.' : \sprintf('%d Vorschläge abgelehnt. Die Anzeige bleibt an ihrer Stelle.', $anzahl));

        return $this->zurStatusseite();
    }

    /**
     * Private Anzeigen anderer (manuell oder aus Mails) gibt es für den Admin nicht (ADR 0007, E6); Vorschläge zu ihnen lassen sich ohnehin
     * nicht stellen.
     */
    private function anzeigeMitToken(int $anzeigeId, string $tokenPraefix, Request $request): Anzeige
    {
        $anzeige = $this->anzeigen->find($anzeigeId);
        if (null === $anzeige || $anzeige->istPrivat()) {
            throw $this->createNotFoundException();
        }
        if (!$this->isCsrfTokenValid($tokenPraefix.$anzeigeId, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Ungültiges CSRF-Token.');
        }

        return $anzeige;
    }

    private function zurStatusseite(): Response
    {
        return $this->redirectToRoute('status', ['_fragment' => 'vorschlaege-trennen'], Response::HTTP_SEE_OTHER);
    }
}
