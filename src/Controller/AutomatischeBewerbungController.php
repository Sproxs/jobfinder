<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Bewerbungsstand;
use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Repository\SichtungRepository;
use App\Service\AutomatischeBewerbung\Bewerbungsvorbereitung;
use App\Service\Sichtung\Bewerbungsstandwechsel;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Automatische Bewerbung in der Detailansicht eines Treffers (Konzept § 4.12, #302): „Bewerbung vorbereiten“ stößt
 * Schreiben und Prüfen im Worker an; der Abschnitt lässt sich allein abrufen, damit die Seite während „wird
 * vorbereitet“ nachlädt. Verschickt wird hier nichts (AutomatischeBewerbungVersand, #303); „Verwerfen“ setzt den Treffer auf
 * „Verworfen“.
 *
 * Nur für Konten, für die ein Admin das automatische Bewerben freigegeben hat, und nur an eigenen Treffern; sonst 404.
 * Gilt ein Sperrgrund (Bewerbungsvorbereitung::sperrgrund()), schickt ein POST am Knopf vorbei nichts an den Worker.
 */
final class AutomatischeBewerbungController extends AbstractController
{
    /** Wie das Feld „Verwerfgrund“ der Detailansicht */
    private const int VERWERFGRUND_HOECHSTLAENGE = 500;

    public function __construct(
        private readonly SichtungRepository $sichtungen,
        private readonly Bewerbungsvorbereitung $vorbereitung,
        private readonly Bewerbungsstandwechsel $wechsel,
    ) {
    }

    #[Route('/treffer/{id}/bewerbung', name: 'automatische_bewerbung_abschnitt', requirements: ['id' => Requirement::DIGITS], methods: ['GET'])]
    public function abschnitt(int $id, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $sichtung = $this->eigenerTreffer($id, $jobsuchender);

        return $this->render('automatische_bewerbung/abschnitt.html.twig', [
            'sichtung' => $sichtung,
            'automatische_bewerbung' => $this->vorbereitung->ansicht($sichtung),
        ]);
    }

    #[Route('/treffer/{id}/bewerbung/vorbereiten', name: 'automatische_bewerbung_vorbereiten', requirements: ['id' => Requirement::DIGITS], methods: ['POST'])]
    public function vorbereiten(int $id, Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $sichtung = $this->eigenerTreffer($id, $jobsuchender);
        if (!$this->isCsrfTokenValid('automatische-bewerbung-'.$id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Ungültiges CSRF-Token.');
        }

        $sperrgrund = $this->vorbereitung->sperrgrund($sichtung);
        if (null !== $sperrgrund) {
            $this->addFlash('fehler', $sperrgrund);

            return $this->zurueck($sichtung);
        }
        $this->vorbereitung->anstossen($sichtung);
        $this->addFlash('erfolg', 'Die Bewerbung wird vorbereitet: Die KI schreibt den Mailtext, eine zweite KI prüft ihn. Das Ergebnis erscheint hier.');

        return $this->zurueck($sichtung);
    }

    /**
     * „Verwerfen“ an einer versandfertigen, wartenden oder im Probelauf verschickten Bewerbung (#303): setzt den Treffer
     * auf „Verworfen“, mit optionalem Verwerfgrund und im Verlauf; ein Verwerfen nur der Bewerbung gibt es nicht. Danach
     * geht sie nicht mehr raus (letzte Prüfung vor dem Versand), auch nicht nach dem Umschalten auf „Echt“.
     */
    #[Route('/treffer/{id}/bewerbung/verwerfen', name: 'automatische_bewerbung_verwerfen', requirements: ['id' => Requirement::DIGITS], methods: ['POST'])]
    public function verwerfen(int $id, Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $sichtung = $this->eigenerTreffer($id, $jobsuchender);
        if (!$this->isCsrfTokenValid('automatische-bewerbung-verwerfen-'.$id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Ungültiges CSRF-Token.');
        }
        $verwerfgrund = mb_substr(trim($request->request->getString('verwerfgrund')), 0, self::VERWERFGRUND_HOECHSTLAENGE);
        $this->wechsel->wechseln($sichtung, Bewerbungsstand::Verworfen, $verwerfgrund);
        $this->addFlash('erfolg', 'Der Treffer steht auf „Verworfen“; diese Bewerbung geht nicht mehr raus.');

        return $this->zurueck($sichtung);
    }

    private function zurueck(Sichtung $sichtung): RedirectResponse
    {
        return $this->redirect($this->generateUrl('treffer_detail', ['id' => $sichtung->getId()]).'#automatische-bewerbung', Response::HTTP_SEE_OTHER);
    }

    private function eigenerTreffer(int $id, Jobsuchender $jobsuchender): Sichtung
    {
        if (!$jobsuchender->istAutomatischBewerbenFreigegeben()) {
            throw $this->createNotFoundException();
        }

        return $this->sichtungen->trefferDes($id, $jobsuchender)
            ?? throw $this->createNotFoundException('Treffer nicht gefunden.');
    }
}
