<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Das Setup-Token aus der Server-Konfiguration (`REGISTRIERUNG_SETUP_TOKEN`, Konzept § 4.1).
 *
 * Ist es gesetzt, verlangt die erste Registrierung dieses Token. Fehlt die Variable oder ist
 * sie leer, gibt es kein Token und die Registrierung bleibt wie ohne.
 */
final readonly class SetupToken
{
    private string $token;

    public function __construct(
        #[Autowire(env: 'default::REGISTRIERUNG_SETUP_TOKEN')]
        ?string $token,
    ) {
        $this->token = trim($token ?? '');
    }

    public function istGesetzt(): bool
    {
        return '' !== $this->token;
    }

    /**
     * Vergleicht zeitkonstant, damit die Antwortzeit nichts über das Token verrät.
     */
    public function passt(?string $eingabe): bool
    {
        if (!$this->istGesetzt() || null === $eingabe) {
            return false;
        }

        return hash_equals($this->token, trim($eingabe));
    }
}
