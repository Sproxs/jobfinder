<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Jobsuchender;
use App\Service\Bewertung\AeltereTreffer;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * „ältere Treffer bewerten“ (ADR 0006, K7 und Q4; Konzept § 4.6): Rückfrage mit Anzahl und restlichem eigenem
 * Tageslimit, dann gehen alle älteren Treffer ohne Bewertung an den Worker. Ohne Kandidatenprofil und ohne gültigen
 * API-Key geht es nicht; ein POST wird dann abgelehnt und schickt nichts.
 */
final class AeltereTrefferController extends AbstractController
{
    public function __construct(
        private readonly AeltereTreffer $aeltereTreffer,
    ) {
    }

    #[Route('/treffer/aeltere-bewerten', name: 'treffer_aeltere_bewerten', methods: ['GET'])]
    public function rueckfrage(#[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        return $this->render('neu_bewerten/aeltere.html.twig', [
            'rueckfrage' => $this->aeltereTreffer->rueckfrage($jobsuchender),
            'sperrgrund' => $this->aeltereTreffer->sperrgrund($jobsuchender),
        ]);
    }

    #[Route('/treffer/aeltere-bewerten', name: 'treffer_aeltere_bewerten_starten', methods: ['POST'])]
    public function bewerten(Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        if (!$this->isCsrfTokenValid('aeltere-treffer-bewerten', $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Ungültiges CSRF-Token.');
        }

        $sperrgrund = $this->aeltereTreffer->sperrgrund($jobsuchender);
        if (null !== $sperrgrund) {
            $this->addFlash('fehler', $sperrgrund);

            return $this->redirectToRoute('treffer_aeltere_bewerten', status: Response::HTTP_SEE_OTHER);
        }

        $anzahl = $this->aeltereTreffer->bewerten($jobsuchender);
        $this->addFlash('erfolg', match ($anzahl) {
            0 => 'Es gibt keine älteren Treffer ohne Bewertung.',
            1 => '1 älterer Treffer wird bewertet.',
            default => \sprintf('%s ältere Treffer werden bewertet.', number_format($anzahl, 0, ',', '.')),
        });

        return $this->redirectToRoute('startseite', status: Response::HTTP_SEE_OTHER);
    }
}
