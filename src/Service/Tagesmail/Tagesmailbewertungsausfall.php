<?php

declare(strict_types=1);

namespace App\Service\Tagesmail;

/**
 * Hinweis in der Tagesmail, dass die KI-Bewertung ausfällt (Konzept § 4.8, #265): wie viele Treffer länger als
 * Tagesmailauswahl::AUSFALL_NACH_STUNDEN auf ihre Bewertung warten, der Grund und ein Link zu den Einstellungen.
 */
final readonly class Tagesmailbewertungsausfall
{
    public function __construct(
        public int $anzahl,
        public Bewertungsausfallgrund $grund,
        /** Link zum passenden Abschnitt der Einstellungen, beginnt mit `DEFAULT_URI` */
        public string $einstellungenLink,
    ) {
    }
}
