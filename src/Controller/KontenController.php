<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\Konto\KontenlisteAbfrage;
use App\Service\Status\LlmVerbrauchsabfrage;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Kontenliste, nur für Admins wie die Statusseite (#195, Konzept § 4.7, ADR 0007 E4): bestätigte Konten außerhalb der
 * Löschfrist mit Zustand des API-Keys, LLM-Calls und „zuletzt aktiv“. Nur ansehen, nichts ändern.
 */
#[IsGranted('ROLE_ADMIN')]
final class KontenController extends AbstractController
{
    public function __construct(private readonly KontenlisteAbfrage $kontenliste)
    {
    }

    #[Route('/konten', name: 'konten', methods: ['GET'])]
    public function liste(): Response
    {
        return $this->render('konten/liste.html.twig', [
            'konten' => $this->kontenliste->abfragen(),
            'llm_tage' => LlmVerbrauchsabfrage::TAGE,
        ]);
    }
}
