<?php

declare(strict_types=1);

namespace App\Service\Llm;

/**
 * LLM_KEY_SCHLUESSEL fehlt oder ist kein base64-Wert mit 32 Byte; ohne ihn lässt sich kein API-Key verschlüsseln
 * (ADR 0006, K1).
 */
final class ServerSchluesselFehlt extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('LLM_KEY_SCHLUESSEL fehlt oder ist ungültig (32 Byte, base64).');
    }
}
