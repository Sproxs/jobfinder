<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

/**
 * Eine Mailadresse aus dem Anzeigentext (#299) oder der Originalanzeige der Firma (#300) mit Einordnung; im Anzeigentext
 * auch eine, die die KI beim Lesen gewählt hat (#326). Auf einer abgerufenen Seite (Originalanzeige, Webseite der Firma)
 * dazu Überschrift des Abschnitts und Umgebung der Zeile für die Auswahl durch die KI (#364, Regel 3).
 */
final readonly class Adressfund
{
    /** Höchstens so viele Zeichen Umgebung vor und nach der Zeile einer Adresse auf einer abgerufenen Seite (#364) */
    public const int UMGEBUNG_MAX = 300;

    /** Höchstens so lang ist die Überschrift des Abschnitts */
    public const int UEBERSCHRIFT_MAX = 200;

    /**
     * @param string  $adresse      in Kleinbuchstaben, verschleierte Schreibweisen („(at)“, „[dot]“) aufgelöst
     * @param string  $fundstelle   die Zeile des Anzeigentexts, in der die Adresse steht, bei langen Zeilen um die Adresse
     *                              gekürzt
     * @param bool    $freemail     Adresse bei einem Freemail-Anbieter (Festlegung 2: zählt und wird gekennzeichnet)
     * @param Fundort $fundort      im Anzeigentext oder in der Originalanzeige der Firma (#300)
     * @param bool    $vonKi        die KI hat sie beim Lesen des Anzeigentexts als Bewerbungsadresse gewählt (#326)
     * @param string  $ueberschrift die Überschrift des Abschnitts, in dem sie auf einer abgerufenen Seite steht (#364),
     *                              leer ohne oder im Anzeigentext
     * @param string  $davor        auf einer abgerufenen Seite höchstens UMGEBUNG_MAX Zeichen Text vor ihrer Zeile (#364)
     * @param string  $danach       auf einer abgerufenen Seite höchstens UMGEBUNG_MAX Zeichen Text nach ihrer Zeile (#364)
     */
    public function __construct(
        public string $adresse,
        public Adresseinordnung $einordnung,
        public string $fundstelle,
        public bool $freemail,
        public Fundort $fundort = Fundort::Anzeigentext,
        public bool $vonKi = false,
        public string $ueberschrift = '',
        public string $davor = '',
        public string $danach = '',
    ) {
    }

    /** Derselbe Fund an einem anderen Fundort, mit Überschrift und Umgebung */
    public function mitFundort(Fundort $fundort): self
    {
        return new self($this->adresse, $this->einordnung, $this->fundstelle, $this->freemail, $fundort, $this->vonKi, $this->ueberschrift, $this->davor, $this->danach);
    }

    /** Derselbe Fund mit anderer Einordnung, mit Überschrift und Umgebung */
    public function mitEinordnung(Adresseinordnung $einordnung): self
    {
        return new self($this->adresse, $einordnung, $this->fundstelle, $this->freemail, $this->fundort, $this->vonKi, $this->ueberschrift, $this->davor, $this->danach);
    }
}
