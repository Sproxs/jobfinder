<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

/**
 * Bewerbungsadresse eines Treffers, wie der Jobsuchende sie sieht (#299): die im Anzeigentext oder in der Originalanzeige
 * der Firma (#300) erkannte und seine eigene Angabe, die vorgeht.
 */
final readonly class TrefferAdresse
{
    /**
     * @param ?string          $eigene                eigene Adresse, entschlüsselt; null bei entfernter oder ohne eigene Angabe
     * @param bool             $eigeneAngabe          der Jobsuchende hat die Adresse geändert oder entfernt
     * @param bool             $nichtEntschluesselbar die eigene Adresse lässt sich nicht entschlüsseln
     * @param ?Originalanzeige $originalanzeige       der Abruf der Originalanzeige (#300); null = nicht abgerufen
     * @param ?Adressauswahl   $textlesung            was die KI beim Lesen des Anzeigentexts sagte (#326); null = nicht gelesen
     * @param bool             $textlesungStehtAus    das Lesen durch die KI steht aus, auch wenn es noch nicht begonnen hat
     *                                                (#326, F1): Bis dahin gilt keine Adresse aus der Originalanzeige
     */
    public function __construct(
        public Adressergebnis $erkannt,
        public ?string $eigene,
        public bool $eigeneAngabe,
        public bool $nichtEntschluesselbar = false,
        public ?Originalanzeige $originalanzeige = null,
        public ?Adressauswahl $textlesung = null,
        public bool $textlesungStehtAus = false,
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
