<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Repository\SichtungRepository;
use App\Service\Anschreiben\Anschreibenverwaltung;
use App\Service\Llm\ServerSchluesselFehlt;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Das Anschreiben in der Detailansicht eines Treffers (Konzept § 4.11, #215): von Hand speichern, einen KI-Entwurf
 * anfordern („Anschreiben entwerfen“, „Neu entwerfen“ mit Rückfrage) und den Abschnitt allein abrufen, damit die
 * Seite während „wird entworfen“ nachlädt.
 *
 * Fremde und unbekannte Treffer ergeben 404. Gilt ein Sperrgrund (Anschreibenverwaltung::sperrgrund()), schickt ein
 * POST am Knopf vorbei nichts an den Worker.
 */
final class AnschreibenController extends AbstractController
{
    /** Höchstlänge eines von Hand gespeicherten Textes in Zeichen */
    private const int MAX_ZEICHEN = 20000;

    public function __construct(
        private readonly SichtungRepository $sichtungen,
        private readonly Anschreibenverwaltung $verwaltung,
    ) {
    }

    #[Route('/treffer/{id}/anschreiben', name: 'anschreiben_abschnitt', requirements: ['id' => Requirement::DIGITS], methods: ['GET'])]
    public function abschnitt(int $id, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $sichtung = $this->eigenerTreffer($id, $jobsuchender);

        return $this->render('anschreiben/abschnitt.html.twig', [
            'sichtung' => $sichtung,
            'anschreiben' => $this->verwaltung->stand($sichtung),
        ]);
    }

    #[Route('/treffer/{id}/anschreiben', name: 'anschreiben_speichern', requirements: ['id' => Requirement::DIGITS], methods: ['POST'])]
    public function speichern(int $id, Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $sichtung = $this->eigenerTreffer($id, $jobsuchender);
        $this->csrfPruefen('anschreiben-speichern-'.$id, $request);

        $stand = $this->verwaltung->stand($sichtung);
        $text = $request->request->getString('text');
        if (!$stand->speicherbar) {
            $this->addFlash('fehler', $stand->entschluesselbar ? Anschreibenverwaltung::OHNE_SERVER_SCHLUESSEL : 'Das gespeicherte Anschreiben lässt sich nicht entschlüsseln; es bleibt, wie es ist.');
        } elseif ($stand->entwurfLaeuft) {
            $this->addFlash('fehler', 'Gerade wird ein Entwurf geschrieben, der den Text ersetzt. Speichere danach noch einmal.');
        } elseif (mb_strlen($text) > self::MAX_ZEICHEN) {
            $this->addFlash('fehler', \sprintf('Das Anschreiben ist länger als %s Zeichen und wurde nicht gespeichert.', number_format(self::MAX_ZEICHEN, 0, ',', '.')));
        } else {
            try {
                $this->verwaltung->speichern($sichtung, $text);
                $this->addFlash('erfolg', 'Anschreiben gespeichert.');
            } catch (ServerSchluesselFehlt) {
                $this->addFlash('fehler', Anschreibenverwaltung::OHNE_SERVER_SCHLUESSEL);
            }
        }

        return $this->zurueck($sichtung);
    }

    #[Route('/treffer/{id}/anschreiben/neu-entwerfen', name: 'anschreiben_neu_entwerfen', requirements: ['id' => Requirement::DIGITS], methods: ['GET'])]
    public function rueckfrage(int $id, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $sichtung = $this->eigenerTreffer($id, $jobsuchender);

        return $this->render('anschreiben/neu_entwerfen.html.twig', [
            'sichtung' => $sichtung,
            'anschreiben' => $this->verwaltung->stand($sichtung),
        ]);
    }

    #[Route('/treffer/{id}/anschreiben/entwerfen', name: 'anschreiben_entwerfen', requirements: ['id' => Requirement::DIGITS], methods: ['POST'])]
    public function entwerfen(int $id, Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $sichtung = $this->eigenerTreffer($id, $jobsuchender);
        $this->csrfPruefen('anschreiben-entwerfen-'.$id, $request);

        $sperrgrund = $this->verwaltung->sperrgrund($sichtung);
        if (null !== $sperrgrund) {
            $this->addFlash('fehler', $sperrgrund);

            return $this->zurueck($sichtung);
        }
        // Neu entwerfen ersetzt den bisherigen Text: nur nach der Rückfrage
        $stand = $this->verwaltung->stand($sichtung);
        if (($stand->hatText() || !$stand->entschluesselbar) && '1' !== $request->request->getString('ersetzen')) {
            return $this->redirectToRoute('anschreiben_neu_entwerfen', ['id' => $id], Response::HTTP_SEE_OTHER);
        }

        $this->verwaltung->entwurfAnfordern($sichtung);
        $this->addFlash('erfolg', 'Das Anschreiben wird entworfen. Der Entwurf erscheint hier, sobald er fertig ist.');

        return $this->zurueck($sichtung);
    }

    private function zurueck(Sichtung $sichtung): RedirectResponse
    {
        return new RedirectResponse($this->generateUrl('treffer_detail', ['id' => $sichtung->getId()]).'#anschreiben', Response::HTTP_SEE_OTHER);
    }

    private function eigenerTreffer(int $id, Jobsuchender $jobsuchender): Sichtung
    {
        return $this->sichtungen->trefferDes($id, $jobsuchender)
            ?? throw $this->createNotFoundException('Treffer nicht gefunden.');
    }

    private function csrfPruefen(string $id, Request $request): void
    {
        if (!$this->isCsrfTokenValid($id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Ungültiges CSRF-Token.');
        }
    }
}
