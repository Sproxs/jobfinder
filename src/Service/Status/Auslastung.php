<?php

declare(strict_types=1);

namespace App\Service\Status;

/**
 * Auslastung auf der Statusseite (Konzept § 4.7, ADR 0007, E7): Daran erkennt der Admin, ob der Server überlastet
 * ist oder sich Aufgaben aufstauen.
 */
final readonly class Auslastung
{
    /**
     * @param list<Warteschlange> $warteschlangen
     */
    public function __construct(
        public Ampelstand $ampel,
        public array $warteschlangen,
        /** Der letzte reguläre BA-Lauf, dessen Abfragen alle abgeschlossen sind */
        public ?Laufzeit $regulaererLauf,
        /** Der neueste reguläre BA-Lauf, falls er noch offene Abfragen hat (läuft oder abgebrochen) */
        public ?Laufzeit $offenerRegulaererLauf,
        /** Abstand zweier regulärer BA-Läufe laut BA_LAUF_INTERVALL; null, wenn es sich nicht lesen lässt */
        public ?int $taktSekunden,
        /** Der letzte BA-Voll-Abgleich, dessen Abfragen alle abgeschlossen sind */
        public ?Laufzeit $vollAbgleich,
        /** Der neueste BA-Voll-Abgleich, falls er noch offene Abfragen hat (läuft oder abgebrochen) */
        public ?Laufzeit $offenerVollAbgleich,
        public Umfang $umfang,
        /** Freie Bytes auf dem Volume mit den Backups; null = nicht messbar */
        public ?int $freierSpeicherBytes,
        public int $datenbankBytes,
        /** Zeitpunkt der Abfrage; daran misst sich die bisherige Laufzeit offener Läufe */
        public \DateTimeImmutable $zeitpunkt,
    ) {
    }

    /**
     * Laufzeit im Verhältnis zum Takt der regulären Läufe in Prozent; null ohne lesbaren Takt.
     */
    public function prozentDesTakts(Laufzeit $lauf): ?int
    {
        if (null === $this->taktSekunden || $this->taktSekunden <= 0) {
            return null;
        }

        return (int) round($lauf->sekunden($this->zeitpunkt) / $this->taktSekunden * 100);
    }
}
