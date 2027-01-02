<?php

declare(strict_types=1);

namespace App\Message;

/**
 * „Erneut suchen“ an einem Treffer (#366, Regel 4): Der Worker ruft die Originalanzeige noch einmal ab und beginnt danach
 * die Suche auf der Webseite der Firma mit neuer Websuche. Trägt nur die ID der Sichtung.
 */
final readonly class AdresssucheErneut
{
    public function __construct(
        public int $sichtungId,
    ) {
    }
}
