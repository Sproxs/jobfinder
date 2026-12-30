<?php

declare(strict_types=1);

namespace App\Service\ClaudeAbo;

use App\Entity\LlmZweck;
use App\Service\Llm\LlmAntwort;
use App\Service\Llm\Tokenverbrauch;

/**
 * Das Ergebnis, das die geplante Aufgabe im Claude-Abo für einen Auftrag zurückgibt (#306): die Antwort nach dem
 * JSON-Schema des Auftrags, für den Zweck des Schritts. Es durchläuft dieselben Prüfungen wie eine Antwort über den
 * API-Key; als Modell steht MODELL am Anschreiben, Tokens gibt es keine (das Abo zählt nicht in den Verbrauch).
 */
final readonly class AboErgebnis
{
    /** Modell, das am Anschreiben steht, wenn der Text über das Claude-Abo entstand */
    public const string MODELL = 'claude-abo';

    /**
     * @param array<string, mixed> $daten
     */
    public function __construct(
        public LlmZweck $zweck,
        public array $daten,
    ) {
    }

    public function alsAntwort(): LlmAntwort
    {
        return new LlmAntwort($this->daten, new Tokenverbrauch(self::MODELL, 0, 0));
    }
}
