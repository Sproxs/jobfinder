<?php

declare(strict_types=1);

namespace App\Tests;

use App\Service\Llm\LlmAnbieter;
use App\Service\Llm\LlmAnfrage;
use App\Service\Llm\LlmAntwort;
use App\Service\Llm\LlmFehler;
use App\Service\Llm\Tokenverbrauch;

/**
 * LLM ohne Netz: merkt sich jede Anfrage samt dem Key, mit dem sie rausging, und jeden geprüften Key und antwortet
 * mit festen Daten oder wirft einen vorgegebenen Fehler. Für Tests mit Laufzeit kann bei jeder Anfrage eine Funktion laufen (z. B. eine MockClock
 * weiterstellen).
 */
final class LlmAnbieterAttrappe implements LlmAnbieter
{
    /** @var list<LlmAnfrage> */
    public array $anfragen = [];

    /** @var list<string> Key jeder Anfrage, in derselben Reihenfolge wie */
    public array $apiKeys = [];

    /** @var list<string> Keys, die keyPruefen() geprüft hat */
    public array $gepruefteKeys = [];

    /**
     * @param array<string, mixed> $daten
     */
    public function __construct(
        public string $modell = 'claude-haiku-5-5',
        public array $daten = ['antwort' => 'Hallo'],
        public int $inputTokens = 120,
        public int $outputTokens = 30,
        public ?LlmFehler $fehler = null,
        /** Läuft bei jeder Anfrage, z. B. um eine Uhr weiterzustellen */
        public ?\Closure $beiAnfrage = null,
        /** Fehler, den keyPruefen() wirft; null = Key gilt als gültig */
        public ?LlmFehler $pruefFehler = null,
    ) {
    }

    public function modell(): string
    {
        return $this->modell;
    }

    public function anfragen(LlmAnfrage $anfrage, #[\SensitiveParameter] string $apiKey): LlmAntwort
    {
        $this->anfragen[] = $anfrage;
        $this->apiKeys[] = $apiKey;
        if (null !== $this->beiAnfrage) {
            ($this->beiAnfrage)($anfrage);
        }
        if (null !== $this->fehler) {
            throw $this->fehler;
        }

        return new LlmAntwort($this->daten, new Tokenverbrauch($this->modell, $this->inputTokens, $this->outputTokens));
    }

    public function keyPruefen(#[\SensitiveParameter] string $apiKey): void
    {
        $this->gepruefteKeys[] = $apiKey;
        if (null !== $this->pruefFehler) {
            throw $this->pruefFehler;
        }
    }
}
