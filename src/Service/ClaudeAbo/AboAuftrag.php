<?php

declare(strict_types=1);

namespace App\Service\ClaudeAbo;

use App\Service\Llm\LlmAnfrage;

/**
 * Ein offener Schreib- oder Prüfauftrag, wie ihn die geplante Aufgabe im Claude-Abo abholt (#306): dieselbe Anfrage,
 * die sonst über den API-Key an Anthropic ginge.
 */
final readonly class AboAuftrag
{
    public function __construct(
        /** Kennung des wartenden Schritts; passt nach einem Ergebnis, dem Ersatz oder einer neuen Anforderung nicht mehr */
        public string $id,
        public LlmAnfrage $anfrage,
    ) {
    }

    /**
     * Für die Antwort der Schnittstelle; ohne Jobsuchenden und Modell, mit Text, Eingabe und Schema der Anfrage.
     *
     * @return array<string, mixed>
     */
    public function alsJson(): array
    {
        return [
            'id' => $this->id,
            'art' => $this->anfrage->zweck->value,
            'bezeichnung' => $this->anfrage->zweck->bezeichnung(),
            'systemprompt' => $this->anfrage->systemprompt,
            'eingabe' => $this->anfrage->eingabe,
            'schema' => $this->anfrage->schema,
            'max_tokens' => $this->anfrage->maxTokens,
        ];
    }
}
