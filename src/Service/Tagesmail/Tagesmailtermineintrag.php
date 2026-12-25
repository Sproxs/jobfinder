<?php

declare(strict_types=1);

namespace App\Service\Tagesmail;

/**
 * Ein Termin, wie die Tagesmail ihn zeigt (Konzept § 4.8, #263): Tag, Uhrzeit, Art, Titel und Firma der Stelle (wie der
 * Jobsuchende sie sieht, Stellenansicht), Ort oder Link und der Link zum Treffer. Die Notiz des Termins steht nicht in
 * der Mail.
 */
final readonly class Tagesmailtermineintrag
{
    public function __construct(
        /** „heute“, „morgen“ oder Wochentag mit Datum, z. B. „Montag, 28.12.“ */
        public string $tag,
        /** „14:30“; null = ganztägig */
        public ?string $uhrzeit,
        /** Bezeichnung der Art, z. B. „Gespräch“ */
        public string $art,
        public string $titel,
        public string $firma,
        /** Ort, wenn er kein Link ist; null ohne Ort oder bei einem Link */
        public ?string $ort,
        /** Ort, wenn er ein Link ist (http oder https); sonst null */
        public ?string $link,
        /** Link zur Detailansicht des Treffers, beginnt mit `DEFAULT_URI` */
        public string $trefferLink,
    ) {
    }

    /**
     * Tag und Uhrzeit in einer Zeile, z. B. „heute, 14:30 Uhr“ oder „morgen“ (ganztägig).
     */
    public function wann(): string
    {
        return null === $this->uhrzeit ? $this->tag : $this->tag.', '.$this->uhrzeit.' Uhr';
    }
}
