<?php

declare(strict_types=1);

namespace App\Service\Tagesmail;

use App\Entity\Arbeitsmodell;

/**
 * Ein Treffer, wie die Tagesmail ihn zeigt (Konzept § 4.8, #259): nur Angaben, die der Jobsuchende sehen darf
 * (Stellenansicht, ADR 0007, E6), ohne Begründung, Pro und Contra der Bewertung.
 */
final readonly class Tagesmailtreffer
{
    public function __construct(
        public int $sichtungId,
        /** Score der aktuellen Bewertung; null = ohne Bewertung */
        public ?int $score,
        public string $titel,
        public string $firma,
        /** Nächstgelegener Ort (ohne Entfernung der erste); null ohne Ort */
        public ?string $ort,
        /** Luftlinie vom Wohnort in ganzen km; null ohne Wohnort oder Koordinaten */
        public ?int $entfernungKm,
        public Arbeitsmodell $arbeitsmodell,
        /** Gehalt der Quelle, sonst aus dem Text der Bewertung (gekennzeichnet); null = unbekannt */
        public ?string $gehalt,
        /** Link zur Detailansicht, beginnt mit `DEFAULT_URI` */
        public string $link,
    ) {
    }

    /**
     * Ort, Entfernung und Arbeitsmodell in einer Zeile, z. B. „Berlin · 12 km · hybrid“; ein unbekanntes Arbeitsmodell
     * fehlt, ohne beides „Ort: –“.
     */
    public function ortZeile(): string
    {
        $teile = [];
        if (null !== $this->ort) {
            $teile[] = $this->ort.(null === $this->entfernungKm ? '' : ' · '.number_format($this->entfernungKm, 0, ',', '.').' km');
        }
        if (Arbeitsmodell::Unbekannt !== $this->arbeitsmodell) {
            $teile[] = $this->arbeitsmodell->bezeichnung();
        }

        return [] === $teile ? 'Ort: –' : implode(' · ', $teile);
    }
}
