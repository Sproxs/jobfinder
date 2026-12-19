<?php

declare(strict_types=1);

namespace App\Service\Ba;

use App\Entity\Anzeige;
use App\Service\Zuordnung\AnzeigeNeuLesen;
use App\Service\Zuordnung\NormalisierteAnzeige;

/**
 * Liest eine gespeicherte BA-Anzeige aus ihren Rohdaten (Eintrag der Suche, dazu die Details, falls geholt) so, wie
 * BaNormalisierung sie beim Einsammeln liest.
 */
final readonly class BaAnzeigeNeuLesen implements AnzeigeNeuLesen
{
    public function __construct(private BaNormalisierung $normalisierung)
    {
    }

    public function quelle(): string
    {
        return BaNormalisierung::QUELLE;
    }

    public function neuLesen(Anzeige $anzeige): ?NormalisierteAnzeige
    {
        $rohdaten = $anzeige->getRohdaten();
        $suche = $rohdaten['suche'] ?? null;
        $details = $rohdaten['details'] ?? null;
        if (!\is_array($suche) || (null !== $details && !\is_array($details))) {
            return null;
        }

        try {
            return $this->normalisierung->normalisieren($suche, $details);
        } catch (UnbrauchbareBaAnzeige) {
            return null;
        }
    }
}
