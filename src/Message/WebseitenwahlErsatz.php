<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Die Auswahl der Bewerbungsadresse auf der Webseite der Firma, die aussteht, geht über den API-Key (#327): wie
 * AdressauswahlErsatz. Trägt nur die ID der Anzeige und den Zeitpunkt, seit dem sie wartet.
 */
final readonly class WebseitenwahlErsatz
{
    public function __construct(
        public int $anzeigeId,
        public \DateTimeImmutable $seit,
    ) {
    }
}
