<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Ein Lesen des Anzeigentexts durch die KI, das aussteht, geht über den API-Key (#326): wie AdressauswahlErsatz bei
 * „Claude-Abo mit API-Key als Ersatz“ nach 4 Stunden ohne Antwort, sofort bei „API-Key“ (auch als neuer Versuch nach
 * erreichtem Tageslimit). Trägt nur die ID der Anzeige und den Zeitpunkt, seit dem es wartet.
 */
final readonly class TextlesungErsatz
{
    public function __construct(
        public int $anzeigeId,
        public \DateTimeImmutable $seit,
    ) {
    }
}
