<?php

declare(strict_types=1);

namespace App\Service\Geocoding;

/**
 * Gemeinsamer Stand der Nominatim-Drossel über alle Prozesse (app-Anfragen, worker,
 * scheduler, Konsolenbefehle). Zeitpunkte sind Unix-Sekunden mit Nachkommastellen.
 */
interface DrosselSpeicher
{
    /**
     * Reserviert atomar den nächsten freien Zeitpunkt für eine Anfrage: frühestens $jetzt und
     * mindestens $abstandSekunden nach dem zuletzt reservierten. Läge er nach $spaetestens,
     * wird nichts reserviert und null zurückgegeben.
     */
    public function reserviere(float $jetzt, float $abstandSekunden, float $spaetestens): ?float;
}
