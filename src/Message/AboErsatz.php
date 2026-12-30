<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Ein KI-Schritt, der auf das Claude-Abo gewartet hat, geht über den API-Key (#306): nach 4 Stunden ohne Antwort bei
 * „Claude-Abo mit API-Key als Ersatz“ oder sofort, wenn „Anschreiben schreiben über“ nicht mehr auf einem Abo-Wert
 * steht. Trägt wie AnschreibenEntwerfen und AutomatischeBewerbungVorbereiten nur IDs und den Zeitpunkt, den der
 * Handler mit dem gespeicherten vergleicht.
 */
final readonly class AboErsatz
{
    /**
     * @param bool $bewerbung true = Vorbereitung der automatischen Bewerbung (Zeitpunkt des Anstoßes), false = Entwurf
     *                        oder Überarbeitung des Anschreibens (Zeitpunkt der Anforderung)
     */
    public function __construct(
        public int $sichtungId,
        public \DateTimeImmutable $am,
        public bool $bewerbung,
    ) {
    }
}
