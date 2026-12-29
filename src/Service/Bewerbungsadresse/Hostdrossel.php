<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

use App\Service\Warten;
use Symfony\Component\Clock\ClockInterface;

/**
 * Drosselt den Abruf von Originalanzeigen (#300, Konzept § 4.12): höchstens eine Anfrage pro Sekunde insgesamt
 * (robots.txt und Weiterleitungen eingeschlossen) und an denselben Host höchstens eine Anfrage nach einer Seite alle
 * 10 Sekunden (jedes Ziel einer Weiterleitung eingeschlossen, die robots.txt nicht). Gilt innerhalb eines Prozesses; abgerufen wird nur
 * nacheinander im Befehl `app:originalanzeigen:abrufen`.
 */
final class Hostdrossel
{
    public const float ABSTAND_SEKUNDEN = 1.0;
    public const float ABSTAND_HOST_SEKUNDEN = 10.0;

    private ?float $letzte = null;

    /** @var array<string, float> Host => Zeitpunkt der letzten Anfrage nach einer Seite */
    private array $proHost = [];

    public function __construct(
        private readonly ClockInterface $uhr,
    ) {
    }

    /**
     * Wartet vor einer Anfrage. Mit $host zählt sie als Anfrage nach einer Seite auf diesem Host (die Originalanzeige
     * oder ein Ziel ihrer Weiterleitung); ohne (robots.txt) gilt nur der Abstand insgesamt.
     */
    public function warten(?string $host = null): void
    {
        $ziel = null === $this->letzte ? 0.0 : $this->letzte + self::ABSTAND_SEKUNDEN;
        if (null !== $host && isset($this->proHost[$host])) {
            $ziel = max($ziel, $this->proHost[$host] + self::ABSTAND_HOST_SEKUNDEN);
        }
        Warten::bis($this->uhr, $ziel);

        $jetzt = Warten::sekunden($this->uhr);
        $this->letzte = $jetzt;
        if (null !== $host) {
            $this->proHost[$host] = $jetzt;
        }
    }
}
