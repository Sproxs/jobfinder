<?php

declare(strict_types=1);

namespace App\Tests\Service\Geocoding;

use App\Service\Geocoding\DrosselSpeicher;

/**
 * Drosselspeicher ohne Datenbank für Unit-Tests. Mehrere Drosseln mit derselben Instanz
 * verhalten sich wie mehrere Prozesse mit gemeinsamer Datenbank.
 */
final class DrosselSpeicherImArbeitsspeicher implements DrosselSpeicher
{
    private ?float $naechsteFreigabe = null;

    public function reserviere(float $jetzt, float $abstandSekunden, float $spaetestens): ?float
    {
        $zeitpunkt = max($this->naechsteFreigabe ?? $jetzt, $jetzt);
        if ($zeitpunkt > $spaetestens) {
            return null;
        }

        $this->naechsteFreigabe = $zeitpunkt + $abstandSekunden;

        return $zeitpunkt;
    }
}
