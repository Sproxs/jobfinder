<?php

declare(strict_types=1);

namespace App\Service\Sichtung;

/**
 * Ergebnis des Testlaufs für eine Stelle: Kommt sie mit den Angaben durch, und wenn nicht, woran scheitert sie.
 */
final readonly class TestlaufStelle
{
    /**
     * @param int|null                     $entfernungKm Luftlinie vom Wohnort; null ohne Wohnort oder Koordinaten
     * @param list<GescheitertesKriterium> $gescheitert  leer = durchgekommen
     */
    public function __construct(
        public int $stelleId,
        public string $titel,
        public string $firma,
        public ?int $entfernungKm,
        public array $gescheitert,
    ) {
    }

    public function istDurchgekommen(): bool
    {
        return [] === $this->gescheitert;
    }

    /**
     * Alle Filtergründe als Text, wie sie eine Sichtung speichert.
     *
     * @return list<string>
     */
    public function gruende(): array
    {
        return Suchprofilpruefung::texte($this->gescheitert);
    }

    /**
     * @return list<string>
     */
    public function gruendeZu(Kriterium $kriterium): array
    {
        return Suchprofilpruefung::texte(array_values(array_filter(
            $this->gescheitert,
            static fn (GescheitertesKriterium $gescheitert): bool => $gescheitert->kriterium === $kriterium,
        )));
    }
}
