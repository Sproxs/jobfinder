<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

use App\Entity\Anzeige;
use App\Entity\Sichtung;

/**
 * Eine Suche auf der Webseite der Firma, bei der etwas aussteht (#327): Suche, Abruf oder Auswahl; an welcher Anzeige und
 * für welchen Treffer (dessen Konto den Weg bestimmt).
 */
final readonly class OffeneWebseitensuche
{
    public function __construct(
        public Anzeige $anzeige,
        public Webseitensuche $suche,
        /** Der Treffer, für den sie läuft; verwaist ein anderer, der sie übernehmen kann */
        public Sichtung $sichtung,
        /** Der bisherige Treffer passt nicht mehr; $sichtung übernimmt */
        public bool $verwaist = false,
    ) {
    }
}
