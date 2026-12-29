<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

/**
 * Bewerbungsadresse eines Treffers, wie der Jobsuchende sie sieht (#299): die im Anzeigentext erkannte und seine eigene
 * Angabe, die vorgeht.
 */
final readonly class TrefferAdresse
{
    /**
     * @param ?string $eigene                eigene Adresse, entschlüsselt; null bei entfernter oder ohne eigene Angabe
     * @param bool    $eigeneAngabe          der Jobsuchende hat die Adresse geändert oder entfernt
     * @param bool    $nichtEntschluesselbar die eigene Adresse lässt sich nicht entschlüsseln
     */
    public function __construct(
        public Adressergebnis $erkannt,
        public ?string $eigene,
        public bool $eigeneAngabe,
        public bool $nichtEntschluesselbar = false,
    ) {
    }

    /** Die Adresse, die gilt: die eigene, sonst die erkannte; null = keine (auch nach „Entfernen“) */
    public function wirksam(): ?string
    {
        return $this->eigeneAngabe ? $this->eigene : $this->erkannt->bewerbungsadresse()?->adresse;
    }

    public function istEntfernt(): bool
    {
        return $this->eigeneAngabe && null === $this->eigene && !$this->nichtEntschluesselbar;
    }

    public function istFreemail(): bool
    {
        $adresse = $this->wirksam();

        return null !== $adresse && Bewerbungsadresssuche::istFreemail($adresse);
    }
}
