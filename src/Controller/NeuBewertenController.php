<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Jobsuchender;
use App\Repository\SichtungRepository;
use App\Service\Bewertung\NeuBewerten;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Neu bewerten nur per Button (Konzept § 4.6, § 4.7): „Neu bewerten“ in der Detailansicht und „alle offenen neu
 * bewerten“ aus der Trefferliste mit Rückfrage zu Anzahl und restlichem Tageslimit. Beide schicken Messages an den
 * Worker, der jeweils eine zusätzliche Bewertung anlegt.
 *
 * Ohne Kandidatenprofil und ohne gültigen eigenen API-Key (ADR 0006) sind beide Buttons aus. Fremde Treffer gibt es für den
 * Jobsuchenden nicht (404).
 */
final class NeuBewertenController extends AbstractController
{
    public function __construct(
        private readonly NeuBewerten $neuBewerten,
        private readonly SichtungRepository $sichtungen,
    ) {
    }

    #[Route('/treffer/{id}/neu-bewerten', name: 'treffer_neu_bewerten', requirements: ['id' => Requirement::DIGITS], methods: ['POST'])]
    public function treffer(int $id, Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $sichtung = $this->sichtungen->trefferDes($id, $jobsuchender)
            ?? throw $this->createNotFoundException('Treffer nicht gefunden.');
        $this->csrfPruefen('treffer-neu-bewerten-'.$id, $request);

        $sperrgrund = $this->neuBewerten->sperrgrundFuer($sichtung);
        if (null !== $sperrgrund) {
            $this->addFlash('fehler', $sperrgrund);
        } else {
            $this->neuBewerten->treffer($sichtung);
            $this->addFlash('erfolg', $this->neuBewerten->rueckfrage($jobsuchender)->restHeute > 0
                ? 'Neue Bewertung angefordert. Sie erscheint hier, sobald sie fertig ist; die bisherigen bleiben erhalten.'
                : 'Neue Bewertung angefordert. Das Tageslimit für LLM-Calls ist heute erreicht, sie entsteht am nächsten Tag.');
        }

        return $this->redirectToRoute('treffer_detail', ['id' => $id], Response::HTTP_SEE_OTHER);
    }

    #[Route('/treffer/neu-bewerten', name: 'treffer_alle_neu_bewerten', methods: ['GET'])]
    public function rueckfrage(#[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        return $this->render('neu_bewerten/rueckfrage.html.twig', [
            'rueckfrage' => $this->neuBewerten->rueckfrage($jobsuchender),
            'sperrgrund' => $this->neuBewerten->sperrgrund($jobsuchender),
        ]);
    }

    #[Route('/treffer/neu-bewerten', name: 'treffer_alle_neu_bewerten_starten', methods: ['POST'])]
    public function alleOffenen(Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $this->csrfPruefen('alle-offenen-neu-bewerten', $request);

        $sperrgrund = $this->neuBewerten->sperrgrund($jobsuchender);
        if (null !== $sperrgrund) {
            $this->addFlash('fehler', $sperrgrund);

            return $this->redirectToRoute('treffer_alle_neu_bewerten', status: Response::HTTP_SEE_OTHER);
        }

        $anzahl = $this->neuBewerten->alleOffenen($jobsuchender);
        $this->addFlash('erfolg', match ($anzahl) {
            0 => 'Es gibt keine offenen Treffer zum Neubewerten.',
            1 => '1 offener Treffer wird neu bewertet.',
            default => \sprintf('%s offene Treffer werden neu bewertet.', number_format($anzahl, 0, ',', '.')),
        });

        return $this->redirectToRoute('startseite', status: Response::HTTP_SEE_OTHER);
    }

    private function csrfPruefen(string $id, Request $request): void
    {
        if (!$this->isCsrfTokenValid($id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Ungültiges CSRF-Token.');
        }
    }
}
