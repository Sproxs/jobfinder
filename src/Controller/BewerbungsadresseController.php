<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Repository\SichtungRepository;
use App\Service\Bewerbungsadresse\Bewerbungsadressen;
use App\Service\Llm\ServerSchluesselFehlt;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Bewerbungsadresse an einem Treffer (#299, Konzept § 4.12): Der Jobsuchende ändert sie, entfernt sie oder nimmt
 * wieder die erkannte. Nur für Konten, die für das automatische Bewerben freigegeben sind (Entscheidung des PO vom
 * 29.12.2026), und nur an eigenen Treffern; sonst ergibt jede Aktion 404.
 */
final class BewerbungsadresseController extends AbstractController
{
    private const string OHNE_SCHLUESSEL = 'Die Bewerbungsadresse lässt sich nicht speichern: Auf dem Server fehlt der Schlüssel für die Verschlüsselung (LLM_KEY_SCHLUESSEL). Wende dich an den Admin.';

    public function __construct(
        private readonly SichtungRepository $sichtungen,
        private readonly Bewerbungsadressen $bewerbungsadressen,
    ) {
    }

    #[Route('/treffer/{id}/bewerbungsadresse', name: 'bewerbungsadresse_aendern', requirements: ['id' => Requirement::DIGITS], methods: ['POST'])]
    public function aendern(int $id, Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $sichtung = $this->eigenerTreffer($id, $jobsuchender);
        $this->csrfPruefen($id, $request);

        $adresse = Bewerbungsadressen::gueltig($request->request->getString('adresse'));
        if (null === $adresse) {
            $this->addFlash('fehler', 'Das ist keine gültige Mailadresse. Die Bewerbungsadresse ist unverändert.');

            return $this->zurueck($sichtung);
        }
        try {
            $eigene = $this->bewerbungsadressen->aendern($sichtung, $adresse);
        } catch (ServerSchluesselFehlt) {
            $this->addFlash('fehler', self::OHNE_SCHLUESSEL);

            return $this->zurueck($sichtung);
        }
        $this->addFlash('erfolg', $eigene
            ? \sprintf('Die Bewerbungsadresse ist jetzt %s. Sie geht der erkannten vor.', $adresse)
            : \sprintf('%s ist die erkannte Bewerbungsadresse; es gilt wieder die aus der Anzeige.', $adresse));

        return $this->zurueck($sichtung);
    }

    #[Route('/treffer/{id}/bewerbungsadresse/entfernen', name: 'bewerbungsadresse_entfernen', requirements: ['id' => Requirement::DIGITS], methods: ['POST'])]
    public function entfernen(int $id, Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $sichtung = $this->eigenerTreffer($id, $jobsuchender);
        $this->csrfPruefen($id, $request);

        $this->bewerbungsadressen->entfernen($sichtung);
        $this->addFlash('erfolg', 'Die Bewerbungsadresse ist entfernt. Der Treffer hat jetzt keine, auch wenn die Anzeige eine nennt.');

        return $this->zurueck($sichtung);
    }

    #[Route('/treffer/{id}/bewerbungsadresse/zuruecksetzen', name: 'bewerbungsadresse_zuruecksetzen', requirements: ['id' => Requirement::DIGITS], methods: ['POST'])]
    public function zuruecksetzen(int $id, Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $sichtung = $this->eigenerTreffer($id, $jobsuchender);
        $this->csrfPruefen($id, $request);

        $this->bewerbungsadressen->zuruecksetzen($sichtung);
        $this->addFlash('erfolg', 'Es gilt wieder die Bewerbungsadresse aus der Anzeige.');

        return $this->zurueck($sichtung);
    }

    private function zurueck(Sichtung $sichtung): RedirectResponse
    {
        return $this->redirect($this->generateUrl('treffer_detail', ['id' => $sichtung->getId()]).'#bewerbungsadresse', Response::HTTP_SEE_OTHER);
    }

    private function eigenerTreffer(int $id, Jobsuchender $jobsuchender): Sichtung
    {
        if (!$jobsuchender->istAutomatischBewerbenFreigegeben()) {
            throw $this->createNotFoundException();
        }

        return $this->sichtungen->trefferDes($id, $jobsuchender)
            ?? throw $this->createNotFoundException('Treffer nicht gefunden.');
    }

    private function csrfPruefen(int $id, Request $request): void
    {
        if (!$this->isCsrfTokenValid('bewerbungsadresse-'.$id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Ungültiges CSRF-Token.');
        }
    }
}
