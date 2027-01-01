<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Nach „Bewerben“ bei eingeschaltetem Versand (Konzept § 4.12, #344; bis dahin nach einem Wechsel auf „Interessant“): Für diesen Treffer sucht der
 * Worker die Bewerbungsadresse (Originalanzeige) und stößt die Vorbereitung an, ohne auf den nächsten Lauf zu warten.
 * Trägt nur die ID; ob der Treffer dann noch in Frage kommt, prüft der Handler.
 */
final readonly class AutomatischeBewerbungAnstossen
{
    public function __construct(
        public int $sichtungId,
    ) {
    }
}
