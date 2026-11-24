<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\Registrierung;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Einstellungen. Bisher nur der Admin-Schalter „Registrierung offen/zu“;
 * Tagesmail- und Funkstille-Einstellungen folgen in M6.
 */
final class EinstellungenController extends AbstractController
{
    public function __construct(private readonly Registrierung $registrierung)
    {
    }

    #[Route('/einstellungen', name: 'einstellungen', methods: ['GET'])]
    public function anzeigen(): Response
    {
        return $this->render('einstellungen/anzeigen.html.twig', [
            'registrierung_offen' => $this->registrierung->istOffen(),
        ]);
    }

    #[Route('/einstellungen/registrierung', name: 'einstellungen_registrierung', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function registrierungSchalten(Request $request): Response
    {
        // Bewusst nicht per #[IsCsrfTokenValid]: Das Attribut läuft vor #[IsGranted] und
        // leitet bei ungültigem Token auf die Anmeldung um, statt mit 403 abzulehnen.
        if (!$this->isCsrfTokenValid('registrierung-schalten', $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Ungültiges CSRF-Token.');
        }

        if ('1' === $request->request->get('offen')) {
            $this->registrierung->oeffnen();
            $this->addFlash('erfolg', 'Die Registrierung ist jetzt offen.');
        } else {
            $this->registrierung->schliessen();
            $this->addFlash('erfolg', 'Die Registrierung ist jetzt zu.');
        }

        return $this->redirectToRoute('einstellungen', status: Response::HTTP_SEE_OTHER);
    }
}
