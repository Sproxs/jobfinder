<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

/**
 * Eine Mailadresse aus dem Anzeigentext (#299) oder der Originalanzeige der Firma (#300) mit Einordnung; im Anzeigentext
 * auch eine, die die KI beim Lesen gewählt hat (#326).
 */
final readonly class Adressfund
{
    /**
     * @param string  $adresse    in Kleinbuchstaben, verschleierte Schreibweisen („(at)“, „[dot]“) aufgelöst
     * @param string  $fundstelle die Zeile des Anzeigentexts, in der die Adresse steht, bei langen Zeilen um die Adresse
     *                            gekürzt
     * @param bool    $freemail   Adresse bei einem Freemail-Anbieter (Festlegung 2: zählt und wird gekennzeichnet)
     * @param Fundort $fundort    im Anzeigentext oder in der Originalanzeige der Firma (#300)
     * @param bool    $vonKi      die KI hat sie beim Lesen des Anzeigentexts als Bewerbungsadresse gewählt (#326)
     */
    public function __construct(
        public string $adresse,
        public Adresseinordnung $einordnung,
        public string $fundstelle,
        public bool $freemail,
        public Fundort $fundort = Fundort::Anzeigentext,
        public bool $vonKi = false,
    ) {
    }
}
