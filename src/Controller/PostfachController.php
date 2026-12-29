<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Jobsuchender;
use App\Service\Postfach\Postfachhinterlegung;
use App\Service\Postfach\PostfachNichtGespeichert;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Aktionen zum eigenen Postfach in den Einstellungen (Konzept § 4.12, #301): „Testmail schicken und speichern“ und
 * „Postfach löschen“. Angezeigt wird der Abschnitt im EinstellungenController.
 *
 * Nur für Konten, für die ein Admin das automatische Bewerben freigegeben hat, sonst 404. Jede Aktion ist ein POST mit
 * CSRF-Token (ungültig → 403) und betrifft nur den angemeldeten Jobsuchenden.
 */
final class PostfachController extends AbstractController
{
    public function __construct(private readonly Postfachhinterlegung $hinterlegung)
    {
    }

    #[Route('/einstellungen/postfach', name: 'postfach_speichern', methods: ['POST'])]
    public function speichern(Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $this->freigegebenPruefen($jobsuchender);
        $this->csrfPruefen('postfach-speichern', $request);

        try {
            $postfach = $this->hinterlegung->hinterlegen(
                $jobsuchender,
                $request->request->getString('adresse'),
                $request->request->getString('passwort'),
                $request->request->getString('server'),
                $request->request->getString('port'),
            );
            $this->addFlash('erfolg', \sprintf('Die Testmail an %s ist raus. Das Postfach ist gespeichert, das App-Passwort nur verschlüsselt.', $postfach->getAdresse()));
        } catch (PostfachNichtGespeichert $fehler) {
            $this->addFlash('fehler', $fehler->getMessage());
        }

        return $this->redirectToRoute('einstellungen', ['_fragment' => 'postfach'], Response::HTTP_SEE_OTHER);
    }

    #[Route('/einstellungen/postfach/loeschen', name: 'postfach_loeschen', methods: ['POST'])]
    public function loeschen(Request $request, #[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        $this->freigegebenPruefen($jobsuchender);
        $this->csrfPruefen('postfach-loeschen', $request);

        $this->addFlash('erfolg', $this->hinterlegung->loeschen($jobsuchender)
            ? 'Das Postfach ist gelöscht, samt App-Passwort. Widerrufen kannst du das App-Passwort zusätzlich bei deinem Mailanbieter.'
            : 'Es war kein Postfach gespeichert.');

        return $this->redirectToRoute('einstellungen', ['_fragment' => 'postfach'], Response::HTTP_SEE_OTHER);
    }

    private function freigegebenPruefen(Jobsuchender $jobsuchender): void
    {
        if (!$jobsuchender->istAutomatischBewerbenFreigegeben()) {
            throw $this->createNotFoundException();
        }
    }

    private function csrfPruefen(string $id, Request $request): void
    {
        if (!$this->isCsrfTokenValid($id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Ungültiges CSRF-Token.');
        }
    }
}
