<?php

declare(strict_types=1);

namespace App\Service\Bewertung;

use App\Entity\Bewertung;
use App\Service\Llm\Tokenverbrauch;

/**
 * Ergebnis von Bewerten::bewerten(): Ausgang, die neue Bewertung, bei einem Fehler der Grund und, wenn das LLM
 * geantwortet hat, der Verbrauch dieses Calls (auch bei einer ungültigen Antwort).
 */
final readonly class Bewertungsergebnis
{
    private function __construct(
        public Bewertungsausgang $ausgang,
        public ?Bewertung $bewertung = null,
        public ?string $fehler = null,
        public ?Tokenverbrauch $verbrauch = null,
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

    public static function fehler(string $fehler, ?Tokenverbrauch $verbrauch): self
    {
        return new self(Bewertungsausgang::Fehler, null, $fehler, $verbrauch);
    }
}
