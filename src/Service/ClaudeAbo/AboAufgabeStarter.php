<?php

declare(strict_types=1);

namespace App\Service\ClaudeAbo;

/**
 * Startet die geplante Aufgabe im Claude-Konto des Jobsuchenden über ihren API-Trigger (Konzept § 4.12, #322). Der
 * Aufruf trägt nur das Start-Token, keine Inhalte aus Aufträgen. In den Tests eine Attrappe ohne Netz.
 */
interface AboAufgabeStarter
{
    public function starten(string $adresse, #[\SensitiveParameter] string $token): AboStartantwort;
}
