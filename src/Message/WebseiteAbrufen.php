<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Der Worker ruft die Webseite der Firma ab, sobald die Links feststehen (#327): nach der Websuche im Claude-Abo oder
 * gleich mit den Hinweisen aus der Anzeige. Trägt nur die ID der Anzeige und den Zeitpunkt, seit dem der Abruf wartet.
 */
final readonly class WebseiteAbrufen
{
    public function __construct(
        public int $anzeigeId,
        public \DateTimeImmutable $seit,
    ) {
    }
}
