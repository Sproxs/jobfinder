<?php

declare(strict_types=1);

namespace App\Service\Zuordnung;

use App\Entity\Anzeige;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Liest eine gespeicherte Anzeige einer Quelle aus ihren Rohdaten wieder ins gemeinsame Schema, wie beim
 * Einsammeln (Pipeline-Schritt 2). Das Trennen braucht das (Konzept § 4.4 Punkt 3): Die Stelle merkt sich nicht, welche
 * Angabe aus welcher Anzeige kam; nach dem Trennen berechnet sie ihre Angaben aus den verbliebenen Anzeigen neu.
 *
 * Jede automatische Quelle hat eine Umsetzung. Manuelle Anzeigen brauchen keine, ihre Angaben stehen an der Anzeige.
 */
#[AutoconfigureTag(self::TAG)]
interface AnzeigeNeuLesen
{
    public const string TAG = 'app.anzeige_neu_lesen';

    /** Die Quelle, deren Anzeigen diese Umsetzung liest, z. B. `ba` */
    public function quelle(): string;

    /**
     * @return ?NormalisierteAnzeige null, wenn die Rohdaten dafür nicht reichen
     */
    public function neuLesen(Anzeige $anzeige): ?NormalisierteAnzeige;
}
