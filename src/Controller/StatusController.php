<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Jobsuchender;
use App\Service\Status\LlmVerbrauchsabfrage;
use App\Service\Status\Statusabfrage;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Statusseite (Konzept § 4.7 Punkt 5): Quellenläufe, fehlgeschlagene Messages, Scheduler, Backup, Version und
 * LLM-Verbrauch. Unverarbeitete Mails kommen mit M6 dazu.
 */
final class StatusController extends AbstractController
{
    public function __construct(private readonly Statusabfrage $statusabfrage)
    {
    }

    #[Route('/status', name: 'status', methods: ['GET'])]
    public function anzeigen(#[CurrentUser] Jobsuchender $jobsuchender): Response
    {
        return $this->render('status/anzeigen.html.twig', [
            'status' => $this->statusabfrage->abfragen($jobsuchender),
            'anzahl_quellenlaeufe' => Statusabfrage::ANZAHL_QUELLENLAEUFE,
            'heartbeat_minuten' => Statusabfrage::HEARTBEAT_UEBERFAELLIG_NACH_MINUTEN,
            'backup_tage' => Statusabfrage::BACKUP_UEBERFAELLIG_NACH_TAGEN,
            'llm_tage' => LlmVerbrauchsabfrage::TAGE,
        ]);
    }
}
