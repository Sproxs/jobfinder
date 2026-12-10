<?php

declare(strict_types=1);

namespace App\Service\Bewertung;

use App\Entity\Bewertung;
use App\Service\Llm\LlmFehlergrund;
use App\Service\Llm\Tokenverbrauch;

/**
 * Ergebnis von Bewerten::bewerten(): Ausgang, die neue Bewertung, bei einem Fehler die Meldung und, wenn das LLM
 * geantwortet hat, der Verbrauch dieses Calls (auch bei einer ungültigen Antwort). Kam der Fehler vom LLM selbst,
 * steht sein Grund dabei; bei einer Antwort, die die Prüfung nicht besteht, fehlt er.
 */
final readonly class Bewertungsergebnis
{
    private function __construct(
        public Bewertungsausgang $ausgang,
        public ?Bewertung $bewertung = null,
        public ?string $fehler = null,
        public ?Tokenverbrauch $verbrauch = null,
        public ?LlmFehlergrund $fehlergrund = null,
    ) {
    }

    public static function bewertet(Bewertung $bewertung, Tokenverbrauch $verbrauch): self
    {
        return new self(Bewertungsausgang::Bewertet, $bewertung, null, $verbrauch);
    }

    public static function ohneKandidatenprofil(): self
    {
        return new self(Bewertungsausgang::OhneKandidatenprofil);
    }

    public static function nichtBewertbar(): self
    {
        return new self(Bewertungsausgang::NichtBewertbar);
    }

    public static function fehler(string $fehler, ?Tokenverbrauch $verbrauch, ?LlmFehlergrund $fehlergrund = null): self
    {
        return new self(Bewertungsausgang::Fehler, null, $fehler, $verbrauch, $fehlergrund);
    }

    /**
     * Ein vorübergehender Fehler des Anbieters (LlmFehlergrund::istVoruebergehend()); ein neuer Versuch kann gelingen.
     */
    public function istVoruebergehenderFehler(): bool
    {
        return $this->fehlergrund?->istVoruebergehend() ?? false;
    }

    /**
     * Ein Fehler, der jeden weiteren Call ebenso trifft (LlmFehlergrund::betrifftJedenCall()), z. B. ein ungültiger Key.
     */
    public function istFehlerBeiJedemCall(): bool
    {
        return $this->fehlergrund?->betrifftJedenCall() ?? false;
    }
}
