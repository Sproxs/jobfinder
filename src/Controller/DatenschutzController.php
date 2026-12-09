<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\Datenschutzkontakt;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Datenschutzerklärung, ohne Anmeldung erreichbar (Konzept § 4.1). Google verlangt den Link
 * für den Zustimmungsbildschirm des OAuth-Clients der Drive-Backups (§ 4.9).
 */
final class DatenschutzController extends AbstractController
{
    public function __construct(private readonly Datenschutzkontakt $kontakt)
    {
    }

    #[Route('/datenschutz', name: 'datenschutz', methods: ['GET'])]
    public function anzeigen(): Response
    {
        return $this->render('datenschutz/anzeigen.html.twig', [
            'kontakt' => $this->kontakt,
        ]);
    }
}
