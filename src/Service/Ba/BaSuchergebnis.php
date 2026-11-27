<?php

declare(strict_types=1);

namespace App\Service\Ba;

/**
 * Alle Anzeigen, die eine BA-Abfrage über alle Seiten geliefert hat, und ob das alle waren.
 *
 * Unvollständig ist ein Ergebnis, wenn ein Fehler auftrat (dann steht er in `fehler`), das Seitenlimit
 * erreicht war oder die BA keine weiteren Seiten liefert (höchstens 10.000 Anzeigen pro Abfrage).
 * Die bis dahin gelesenen Anzeigen sind trotzdem enthalten.
 *
 * Im Voll-Abgleich kann das Ergebnis aus Teilabfragen zusammengesetzt sein (BaAufteilung); `teilabfragen`
 * zählt sie, `maxErgebnisse` ist dann die Trefferzahl der ganzen Abfrage.
 */
final readonly class BaSuchergebnis
{
    /**
     * @param list<array<mixed>>                                    $anzeigen         Einträge aus `ergebnisliste`, roh
     * @param int|null                                              $maxErgebnisse    Trefferzahl laut BA (`maxErgebnisse` der letzten gelesenen Seite)
     * @param int                                                   $abgerufeneSeiten erfolgreich gelesene Seiten
     * @param string|null                                           $grund            warum das Ergebnis unvollständig ist (Seitenlimit, 10.000er-Grenze)
     * @param array<string, string>                                 $filter           zusätzliche Suchparameter einer Teilabfrage, z. B. `befristung=2`
     * @param array<string, list<array{wert: string, anzahl: int}>> $facetten         Zählungen der ersten Seite pro Facette, nur Werte mit ganzer Zahl
     * @param int                                                   $teilabfragen     wie viele Teilabfragen das Ergebnis zusammensetzen (0 = nicht aufgeteilt)
     */
    public function __construct(
        public BaAbfrage $abfrage,
        public array $anzeigen,
        public ?int $maxErgebnisse,
        public int $abgerufeneSeiten,
        public bool $vollstaendig,
        public ?string $fehler = null,
        private ?string $grund = null,
        public array $filter = [],
        public array $facetten = [],
        public int $teilabfragen = 0,
    ) {
    }

    /**
     * Null, wenn das Ergebnis vollständig ist; sonst der Fehler oder der Grund.
     */
    public function unvollstaendigWeil(): ?string
    {
        if ($this->vollstaendig) {
            return null;
        }

        return $this->fehler ?? $this->grund;
    }
}
