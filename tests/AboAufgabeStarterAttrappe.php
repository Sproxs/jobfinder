<?php

declare(strict_types=1);

namespace App\Tests;

use App\Service\ClaudeAbo\AboAufgabeStarter;
use App\Service\ClaudeAbo\AboStartantwort;
use App\Service\ClaudeAbo\AboStartergebnis;

/**
 * Start der geplanten Aufgabe ohne Netz (#322): merkt sich jeden Start und antwortet mit $antwort.
 */
final class AboAufgabeStarterAttrappe implements AboAufgabeStarter
{
    /** @var list<array{adresse: string, token: string}> */
    public array $starts = [];

    public AboStartantwort $antwort;

    public function __construct()
    {
        $this->antwort = new AboStartantwort(AboStartergebnis::Gestartet, 200);
    }

    public function starten(string $adresse, #[\SensitiveParameter] string $token): AboStartantwort
    {
        $this->starts[] = ['adresse' => $adresse, 'token' => $token];

        return $this->antwort;
    }
}
