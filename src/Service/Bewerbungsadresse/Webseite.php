<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

/**
 * Eine Seite der Firma, die der Jobfinder bei der Suche nach der Bewerbungsadresse abgerufen hat oder abrufen wollte
 * (#327): wie der Abruf ausging, ob sie den Firmennamen nennt (F4) und ob sie kaum Text ergab (#363).
 */
final readonly class Webseite
{
    public function __construct(
        public string $url,
        public Abrufergebnis $ergebnis,
        public bool $firmaGenannt = false,
        /** Gelesen, aber unter Adresstext::MIN_TEXT Zeichen (#363); vor #363 gespeicherte Seiten: immer false */
        public bool $nichtLesbar = false,
        /** Der Abruf scheiterte wohl vorübergehend (#366, K6: Zeitlimit, nicht erreichbar, HTTP 429 oder 5xx) */
        public bool $voruebergehend = false,
    ) {
    }

    public function istGelesen(): bool
    {
        return Abrufergebnis::Gelesen === $this->ergebnis;
    }

    /** Für die Detailansicht (#363, Regel 6) */
    public function zustand(): string
    {
        return match ($this->ergebnis) {
            Abrufergebnis::Gelesen => $this->nichtLesbar ? 'nicht lesbar' : 'gelesen',
            Abrufergebnis::Fehlgeschlagen => 'nicht erreichbar',
            Abrufergebnis::RobotsVerboten => 'von der Firma nicht erlaubt',
        };
    }
}
