<?php

declare(strict_types=1);

namespace App\Service\StelleHinzufuegen;

/**
 * Ergebnis von „Vorausfüllen“: die Angaben fürs Formular und, wenn das LLM nicht vorausfüllen konnte, warum.
 */
final readonly class Vorausfuellung
{
    private function __construct(
        public StellenAngaben $angaben,
        public bool $vorausgefuellt,
        /** Warum nicht vorausgefüllt wurde; null, wenn das LLM vorausgefüllt hat */
        public ?string $hinweis,
    ) {
    }

    public static function vorausgefuellt(StellenAngaben $angaben): self
    {
        return new self($angaben, true, null);
    }

    public static function nichtVorausgefuellt(string $text, string $hinweis): self
    {
        return new self(StellenAngaben::leerMitText($text), false, $hinweis);
    }
}
