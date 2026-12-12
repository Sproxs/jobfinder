<?php

declare(strict_types=1);

namespace App\Service\StelleHinzufuegen;

/**
 * Die Angaben einer Stelle, die der Jobsuchende auf der Seite „Stelle hinzufügen“ bestätigt (Konzept § 4.3
 * „Manuell“): Firma, Titel, Orte, Beschreibung und optional der Link zur Anzeige. Vorausgefüllt vom LLM oder von Hand.
 */
final readonly class StellenAngaben
{
    /**
     * @param list<string> $orte jeder Ort als „PLZ Ort“ oder nur der Ort, z. B. „82377 Penzberg“ oder „München“
     */
    public function __construct(
        public string $firma,
        public string $titel,
        public array $orte,
        public string $beschreibung,
        public ?string $url,
    ) {
    }

    /**
     * Leere Angaben mit dem eingefügten Text als Beschreibung: wenn das Vorausfüllen nicht ging.
     */
    public static function leerMitText(string $text): self
    {
        return new self('', '', [], $text, null);
    }

    public function mitUrl(string $url): self
    {
        return new self($this->firma, $this->titel, $this->orte, $this->beschreibung, $url);
    }
}
