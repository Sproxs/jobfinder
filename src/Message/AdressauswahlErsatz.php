<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Eine Auswahl der Bewerbungsadresse, die aussteht, geht über den API-Key (Korrektur zu #300): bei
 * „Claude-Abo mit API-Key als Ersatz“ nach 4 Stunden ohne Antwort, sofort, wenn „Anschreiben schreiben über“ auf
 * „API-Key“ steht (auch als neuer Versuch nach erreichtem Tageslimit). Trägt nur die ID der Anzeige und den Zeitpunkt,
 * seit dem sie wartet; der Handler vergleicht ihn mit dem gespeicherten.
 */
final readonly class AdressauswahlErsatz
{
    public function __construct(
        public int $anzeigeId,
        public \DateTimeImmutable $seit,
    ) {
    }
}
