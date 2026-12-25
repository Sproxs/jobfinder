<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\Status\LlmVerbrauchsabfrage;
use App\Service\Status\Statusabfrage;
use App\Service\Zuordnung\VorschlaegeZumTrennen;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Statusseite (Konzept § 4.7 Punkt 5), nur für Admins (ADR 0007, E4): Quellenläufe aller Abfragen, fehlgeschlagene
 * Messages, Scheduler, Backup, Version, LLM-Verbrauch aller Jobsuchenden als Summen, die Auslastung mit Ampel
 * (E7, #136), die offenen Vorschläge zum Trennen (#234) und den Versand der Tagesmails als Zahlen (#269). Nicht erkannte Mails zeigt sie nicht, die sieht nur ihr Empfänger in seinen Einstellungen (#250). Was ein Jobsuchender zu seinem eigenen Konto sieht, steht in
 * den Einstellungen.
 */
#[IsGranted('ROLE_ADMIN')]
final class StatusController extends AbstractController
{
    public function __construct(
        private readonly Statusabfrage $statusabfrage,
        private readonly VorschlaegeZumTrennen $vorschlaegeZumTrennen,
    ) {
    }

    #[Route('/status', name: 'status', methods: ['GET'])]
    public function anzeigen(): Response
    {
        return $this->render('status/anzeigen.html.twig', [
            'status' => $this->statusabfrage->abfragen(),
            'anzahl_quellenlaeufe' => Statusabfrage::ANZAHL_QUELLENLAEUFE,
            'heartbeat_minuten' => Statusabfrage::HEARTBEAT_UEBERFAELLIG_NACH_MINUTEN,
            'backup_tage' => Statusabfrage::BACKUP_UEBERFAELLIG_NACH_TAGEN,
            'llm_tage' => LlmVerbrauchsabfrage::TAGE,
            // Offene Vorschläge zum Trennen je Anzeige mit „Trennen“ und „Ablehnen“ (VorschlagZumTrennenController, #234)
            'vorschlaege_zum_trennen' => $this->vorschlaegeZumTrennen->offene(),
        ]);
    }
}
