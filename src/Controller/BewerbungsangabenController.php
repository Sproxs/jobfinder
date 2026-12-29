<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Jobsuchender;
use App\Service\AutomatischeBewerbung\Bewerbungsangaben;
use App\Service\Llm\ServerSchluesselFehlt;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Gehaltswunsch und Startdatum in den Einstellungen speichern (Konzept § 4.12, #302). Angezeigt wird der Abschnitt im
 * EinstellungenController. Nur für Konten, für die ein Admin das automatische Bewerben freigegeben hat, sonst 404.
 */
final class BewerbungsangabenController extends AbstractController
{
    public function __construct(private readonly Bewerbungsangaben $angaben)
    {
    }

    #[Route('/einstellungen/bewerbungsangaben', name: 'bewerbungsangaben_speichern', methods: ['POST'])]
    public function speichern(Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        if (!$jobsuchender->istAutomatischBewerbenFreigegeben()) {
            throw $this->createNotFoundException();
        }
        if (!$this->isCsrfTokenValid('bewerbungsangaben', $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Ungültiges CSRF-Token.');
        }

        $gehaltswunsch = $request->request->getString('gehaltswunsch');
        $startdatum = $request->request->getString('startdatum');
        if (mb_strlen(trim($gehaltswunsch)) > Bewerbungsangaben::HOECHSTLAENGE || mb_strlen(trim($startdatum)) > Bewerbungsangaben::HOECHSTLAENGE) {
            $this->addFlash('fehler', \sprintf('Jede Angabe darf höchstens %d Zeichen haben. Nichts wurde gespeichert.', Bewerbungsangaben::HOECHSTLAENGE));
        } else {
            try {
                $this->angaben->speichern($jobsuchender, $gehaltswunsch, $startdatum);
                $this->addFlash('erfolg', 'Die Angaben für Bewerbungen sind gespeichert, nur verschlüsselt.');
            } catch (ServerSchluesselFehlt) {
                $this->addFlash('fehler', 'Auf diesem Server fehlt LLM_KEY_SCHLUESSEL, deshalb lassen sich keine Angaben speichern.');
            }
        }

        return $this->redirectToRoute('einstellungen', ['_fragment' => 'bewerbungsangaben'], Response::HTTP_SEE_OTHER);
    }
}
