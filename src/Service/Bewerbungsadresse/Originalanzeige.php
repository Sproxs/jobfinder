<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

/**
 * Der geltende Abruf der verlinkten Originalanzeige der Firma zu einer Anzeige (#300, #366, Konzept § 4.12, § 5): welcher Link,
 * wann, mit welchem Ergebnis, welche Adressen darin stehen und welche davon die KI als Bewerbungsadresse gewählt hat
 * (Korrektur zu #300).
 */
final readonly class Originalanzeige
{
    /**
     * @param Adressergebnis      $adressen          Adressen der Originalanzeige (Fundort Originalanzeige) samt Bewerbungslink, wie die
     *                                               festen Regeln aus #299 sie einordnen; leer, wenn sie nicht gelesen wurde
     * @param Adressauswahl       $auswahl           Auswahl durch die KI; nach den Regeln, wenn keine stattfand
     * @param bool                $voruebergehend    der letzte Abruf scheiterte wohl vorübergehend (#366, K6)
     * @param Abrufwiederholung   $wiederholung      weitere Versuche nach einem vorübergehenden Ausfall (#366, K6)
     * @param bool                $einmalWiederholen vor #366 abgeschlossen: wird nach dem Deployment einmal wiederholt
     *                                               (#366, Regel 1); nur beim Lesen gesetzt
     * @param ?Originalanzeige    $vorherige         das bisherige Ergebnis, solange die Auswahl der KI nach einem weiteren
     *                                               Abruf aussteht (#366, Regel 6)
     * @param bool                $erneutGewuenscht  „Erneut suchen“ gedrückt, ohne dass schon eine Suche auf der Webseite
     *                                               der Firma besteht; der neue Abruf hat noch nicht begonnen (#366, Regel 4)
     * @param ?\DateTimeImmutable $erneutAm          wann zuletzt „Erneut suchen“ für diese Originalanzeige gedrückt wurde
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
        public ?Originalanzeige $vorherige = null,
        public bool $erneutGewuenscht = false,
        public ?\DateTimeImmutable $erneutAm = null,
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

    /**
     * Mit der Auswahl durch die KI. Ist damit ein weiterer Abruf abgeschlossen, gilt das neue Ergebnis, außer die Auswahl
     * scheiterte (#366, Regel 6, aufgeloest()).
     */
    public function mitAuswahl(Adressauswahl $auswahl): self
    {
        return new self($this->link, $this->abgerufenAm, $this->ergebnis, $this->adressen, $auswahl, $this->voruebergehend, $this->wiederholung, $this->einmalWiederholen, $this->vorherige, $this->erneutGewuenscht, $this->erneutAm)->aufgeloest();
    }

    /** Dasselbe Ergebnis mit anderen weiteren Versuchen; gilt danach nicht mehr als vor #366 abgeschlossen */
    public function mitWiederholung(Abrufwiederholung $wiederholung): self
    {
        return new self($this->link, $this->abgerufenAm, $this->ergebnis, $this->adressen, $this->auswahl, $this->voruebergehend, $wiederholung, false, $this->vorherige, $this->erneutGewuenscht, $this->erneutAm);
    }

    /**
     * Dieses Ergebnis eines weiteren Abrufs (#366) folgt auf $bisher: Steht die Auswahl der KI noch aus, bleibt das
     * bisherige sichtbar (sichtbar()); ist sie schon da, gilt gleich aufgeloest(). „Erneut suchen“ ist damit begonnen, der
     * Tag des Knopfs bleibt.
     */
    public function wiederholtVon(self $bisher): self
    {
        $vorherige = $bisher->sichtbar();
        $vorherige = new self($vorherige->link, $vorherige->abgerufenAm, $vorherige->ergebnis, $vorherige->adressen, $vorherige->auswahl, $vorherige->voruebergehend);

        return new self($this->link, $this->abgerufenAm, $this->ergebnis, $this->adressen, $this->auswahl, $this->voruebergehend, $this->wiederholung, false, $vorherige, false, $bisher->erneutAm)->aufgeloest();
    }

    /** „Erneut suchen“ gedrückt (#366, Regel 4), ohne Suche auf der Webseite der Firma: der neue Abruf folgt im Worker */
    public function erneutGewuenschtAm(\DateTimeImmutable $am): self
    {
        return new self($this->link, $this->abgerufenAm, $this->ergebnis, $this->adressen, $this->auswahl, $this->voruebergehend, $this->wiederholung, $this->einmalWiederholen, $this->vorherige, true, $am);
    }

    /** Der Wunsch nach „Erneut suchen“ entfällt, weil nichts mehr zu suchen ist (eigene Angabe, Adresse gefunden, …) */
    public function ohneErneutWunsch(): self
    {
        return new self($this->link, $this->abgerufenAm, $this->ergebnis, $this->adressen, $this->auswahl, $this->voruebergehend, $this->wiederholung, $this->einmalWiederholen, $this->vorherige, false, $this->erneutAm);
    }

    /**
     * Was der Jobsuchende sieht und was für die Bewerbungsadresse gilt (#366, Regel 6): solange die Auswahl der KI nach
     * einem weiteren Abruf aussteht, das bisherige Ergebnis, sonst dieses.
     */
    public function sichtbar(): self
    {
        return $this->auswahl->istOffen() && null !== $this->vorherige ? $this->vorherige : $this;
    }

    /** Ob gerade ein weiterer Abruf aussteht („Erneut suchen“ gedrückt oder die Auswahl der KI danach offen, #366) */
    public function wirdWiederholt(): bool
    {
        return $this->erneutGewuenscht || ($this->auswahl->istOffen() && null !== $this->vorherige);
    }

    /**
     * Ist der weitere Abruf samt Auswahl abgeschlossen, gilt das neue Ergebnis, außer die Auswahl der KI scheiterte, obwohl
     * die bisherige nicht gescheitert war (#366, Regel 6). Dann bleibt das bisherige, mit den weiteren Versuchen und dem
     * Tag des Knopfs.
     */
    private function aufgeloest(): self
    {
        $bisher = $this->vorherige;
        if (null === $bisher || $this->auswahl->istOffen()) {
            return $this;
        }
        $gilt = Auswahlstand::Gescheitert === $this->auswahl->stand && Auswahlstand::Gescheitert !== $bisher->auswahl->stand ? $bisher : $this;

        return new self($gilt->link, $gilt->abgerufenAm, $gilt->ergebnis, $gilt->adressen, $gilt->auswahl, $gilt->voruebergehend, $this->wiederholung, false, null, $this->erneutGewuenscht, $this->erneutAm);
    }

    /** Ob ein weiterer Abruf die Adressen verbessern könnte: nicht nach einem Verbot durch die robots.txt (#366, Regel 1) */
    public function istWiederholbar(): bool
    {
        return Abrufergebnis::RobotsVerboten !== $this->ergebnis && !$this->auswahl->istOffen();
    }
}
