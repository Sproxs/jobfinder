<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

/**
 * Eine Mailadresse aus dem Anzeigentext mit Einordnung (#299).
 */
final readonly class Adressfund
{
    /**
     * @param string $adresse    in Kleinbuchstaben, verschleierte Schreibweisen („(at)“, „[dot]“) aufgelöst
     * @param string $fundstelle die Zeile des Anzeigentexts, in der die Adresse steht, bei langen Zeilen um die Adresse
     *                           gekürzt
     * @param bool   $freemail   Adresse bei einem Freemail-Anbieter (Festlegung 2: zählt und wird gekennzeichnet)
     */
    public function __construct(
        public string $adresse,
        public Adresseinordnung $einordnung,
        public string $fundstelle,
        public bool $freemail,
    ) {
    }
}
