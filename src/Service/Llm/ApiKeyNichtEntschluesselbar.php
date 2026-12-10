<?php

declare(strict_types=1);

namespace App\Service\Llm;

/**
 * Ein gespeicherter API-Key lässt sich nicht entschlüsseln: falscher oder fehlender LLM_KEY_SCHLUESSEL (z. B. nach
 * einer Wiederherstellung auf einem anderen Server) oder ein verfälschter Wert. Der Key gilt dann als „neu
 * eingeben“ (ADR 0006, Q6). Die Meldung nennt nie den Wert.
 */
final class ApiKeyNichtEntschluesselbar extends \RuntimeException
{
    public function __construct(string $grund)
    {
        parent::__construct('Der gespeicherte API-Key lässt sich nicht entschlüsseln: '.$grund);
    }
}
