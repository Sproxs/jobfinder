<?php

declare(strict_types=1);

namespace App\Service\Llm;

/**
 * Ein LLM-Call hat nichts Brauchbares geliefert. Der Grund sagt, warum; die Meldung nennt Einzelheiten
 * des Anbieters (HTTP-Status, Fehlermeldung), nie den API-Key.
 *
 * Hat der Anbieter geantwortet (Ablehnung, abgeschnitten, kein JSON), steht der Verbrauch dabei. Ohne
 * Antwort (Netz- oder HTTP-Fehler) fehlt er; der Call wird dann mit 0 Tokens protokolliert.
 */
final class LlmFehler extends \RuntimeException
{
    public function __construct(
        public readonly LlmFehlergrund $grund,
        string $einzelheiten = '',
        public readonly ?Tokenverbrauch $verbrauch = null,
    ) {
        parent::__construct($grund->bezeichnung().('' === $einzelheiten ? '' : ': '.$einzelheiten));
    }
}
