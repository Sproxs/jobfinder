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
     * @param Adressergebnis    $adressen          Adressen der Originalanzeige (Fundort Originalanzeige) samt Bewerbungslink, wie die
     *                                             festen Regeln aus #299 sie einordnen; leer, wenn sie nicht gelesen wurde
     * @param Adressauswahl     $auswahl           Auswahl durch die KI; nach den Regeln, wenn keine stattfand
     * @param bool              $voruebergehend    der letzte Abruf scheiterte wohl vorübergehend (#366, K6)
     * @param Abrufwiederholung $wiederholung      weitere Versuche nach einem vorübergehenden Ausfall (#366, K6)
     * @param bool              $einmalWiederholen vor #366 abgeschlossen: wird nach dem Deployment einmal wiederholt
     *                                             (#366, Regel 1); nur beim Lesen gesetzt
     */
    public function __construct(
        public string $link,
        public \DateTimeImmutable $abgerufenAm,
        public Abrufergebnis $ergebnis,
        public Adressergebnis $adressen,
        public Adressauswahl $auswahl = new Adressauswahl(Auswahlstand::Regeln),
        public bool $voruebergehend = false,
        public Abrufwiederholung $wiederholung = new Abrufwiederholung(),
        public bool $einmalWiederholen = false,
    ) {
    }

    /**
     * Die Adressen der Originalanzeige, wie sie für die Bewerbungsadresse zählen: nach der Auswahl durch die KI, ohne
     * Adressen der Domain eines Jobportals (#365, K7; auch bei Abrufen von vor #365).
     */
    public function wirksameAdressen(): Adressergebnis
    {
        return $this->auswahl->anwenden($this->adressenDerFirma());
    }

    /**
     * Die Adressen ohne die der Domain des Jobportals, wenn der Link zu einem führt (#365, K7): Adressen des Portals
     * zählen nie, Adressen der Firma dort weiter.
     */
    public function adressenDerFirma(): Adressergebnis
    {
        $portal = $this->jobportal();

        return null === $portal ? $this->adressen : $this->adressen->ohneDomain($portal);
    }

    /** Die Domain des Jobportals, zu dem der Link führt (Firmenwebseite::JOBPORTALE, #365); null = Seite der Firma */
    public function jobportal(): ?string
    {
        return Firmenwebseite::jobportal($this->link);
    }

    /** Wie die Seite heißt: „Anzeige auf get-in-it.de“ bei einem Jobportal, sonst „Originalanzeige der Firma“ (#365) */
    public function bezeichnung(): string
    {
        $portal = $this->jobportal();

        return null === $portal ? 'Originalanzeige der Firma' : 'Anzeige auf '.$portal;
    }

    /** Der Fundort ihrer Adressen: „in der Originalanzeige der Firma“ oder „in der Anzeige auf get-in-it.de“ (#365) */
    public function fundort(): string
    {
        return 'in der '.$this->bezeichnung();
    }

    public function mitAuswahl(Adressauswahl $auswahl): self
    {
        return new self($this->link, $this->abgerufenAm, $this->ergebnis, $this->adressen, $auswahl, $this->voruebergehend, $this->wiederholung, $this->einmalWiederholen);
    }

    /** Dasselbe Ergebnis mit anderen weiteren Versuchen; gilt danach nicht mehr als vor #366 abgeschlossen */
    public function mitWiederholung(Abrufwiederholung $wiederholung): self
    {
        return new self($this->link, $this->abgerufenAm, $this->ergebnis, $this->adressen, $this->auswahl, $this->voruebergehend, $wiederholung);
    }

    /** Ob ein weiterer Abruf die Adressen verbessern könnte: nicht nach einem Verbot durch die robots.txt (#366, Regel 1) */
    public function istWiederholbar(): bool
    {
        return Abrufergebnis::RobotsVerboten !== $this->ergebnis && !$this->auswahl->istOffen();
    }
}
