<?php

declare(strict_types=1);

namespace App\Service\Adzuna;

use App\Service\Ba\BaAbfrage;

/**
 * Die Abfragen des Messbefehls aus den BA-Abfragen (BaAbfragen::ausSuchprofilen()), also dieselben wie beim BA-Lauf (eine je Suchprofil und Keyword, aus allen aktiven
 * Suchprofilen ohne Konten in der Löschfrist und wartende Konten), ohne Vermittlerausschluss zusammengelegt.
 */
final class AdzunaAbfragen
{
    /**
     * Reihenfolge wie die BA-Abfragen; von zusammengelegten bleibt die erste.
     *
     * @param list<BaAbfrage> $baAbfragen
     *
     * @return list<AdzunaAbfrage>
     */
    public static function ausBaAbfragen(array $baAbfragen): array
    {
        $abfragen = [];
        foreach ($baAbfragen as $baAbfrage) {
            $abfrage = AdzunaAbfrage::ausBaAbfrage($baAbfrage);
            $abfragen[$abfrage->schluessel()] ??= $abfrage;
        }

        return array_values($abfragen);
    }
}
