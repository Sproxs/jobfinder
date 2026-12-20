<?php

declare(strict_types=1);

namespace App\Service\Zuordnung;

use App\Entity\Anzeige;

/**
 * Die offenen Vorschläge zum Trennen einer Anzeige, wie die Statusseite sie zeigt (Konzept § 4.7 Punkt 5, #234).
 */
final readonly class OffenerVorschlag
{
    public function __construct(
        public Anzeige $anzeige,
        public int $anzahl,
        public \DateTimeImmutable $aeltester,
    ) {
    }
}
