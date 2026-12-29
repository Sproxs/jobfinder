<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

/**
 * Alle Adressen eines Anzeigentexts mit Einordnung und ob die Anzeige ausdrücklich das Portal verlangt (#299).
 */
final readonly class Adressergebnis
{
    /**
     * @param list<Adressfund> $funde jede Adresse einmal, in der Reihenfolge des Texts
     */
    public function __construct(
        public array $funde,
        public bool $portalVerlangt,
    ) {
    }

    public function stand(): Adressstand
    {
        if ($this->portalVerlangt) {
            return Adressstand::PortalVerlangt;
        }
        $zumBewerben = \count($this->mit(Adresseinordnung::ZumBewerben));

        return match (true) {
            1 === $zumBewerben => Adressstand::Bewerbungsadresse,
            $zumBewerben > 1 => Adressstand::Mehrdeutig,
            [] !== $this->mit(Adresseinordnung::Unklar) => Adressstand::Unklar,
            [] !== $this->funde => Adressstand::AndererZweck,
            default => Adressstand::Keine,
        };
    }

    /**
     * Die erkannte Bewerbungsadresse: die einzige Adresse zum Bewerben, wenn die Anzeige kein Portal verlangt.
     */
    public function bewerbungsadresse(): ?Adressfund
    {
        return Adressstand::Bewerbungsadresse === $this->stand() ? $this->mit(Adresseinordnung::ZumBewerben)[0] : null;
    }

    /**
     * @return list<Adressfund>
     */
    private function mit(Adresseinordnung $einordnung): array
    {
        return array_values(array_filter($this->funde, static fn (Adressfund $fund): bool => $fund->einordnung === $einordnung));
    }
}
