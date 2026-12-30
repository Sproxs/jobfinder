<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

/**
 * Der einzige Abruf der verlinkten Originalanzeige der Firma zu einer Anzeige (#300, Konzept § 4.12, § 5): welcher Link,
 * wann, mit welchem Ergebnis, welche Adressen darin stehen und welche davon die KI als Bewerbungsadresse gewählt hat
 * (Korrektur zu #300).
 */
final readonly class Originalanzeige
{
    /**
     * @param Adressergebnis $adressen Adressen der Originalanzeige (Fundort Originalanzeige) samt Bewerbungslink, wie die
     *                                 festen Regeln aus #299 sie einordnen; leer, wenn sie nicht gelesen wurde
     * @param Adressauswahl  $auswahl  Auswahl durch die KI; nach den Regeln, wenn keine stattfand
     */
    public function __construct(
        public string $link,
        public \DateTimeImmutable $abgerufenAm,
        public Abrufergebnis $ergebnis,
        public Adressergebnis $adressen,
        public Adressauswahl $auswahl = new Adressauswahl(Auswahlstand::Regeln),
    ) {
    }

    /**
     * Die Adressen der Originalanzeige, wie sie für die Bewerbungsadresse zählen: nach der Auswahl durch die KI.
     */
    public function wirksameAdressen(): Adressergebnis
    {
        return $this->auswahl->anwenden($this->adressen);
    }

    public function mitAuswahl(Adressauswahl $auswahl): self
    {
        return new self($this->link, $this->abgerufenAm, $this->ergebnis, $this->adressen, $auswahl);
    }
}
