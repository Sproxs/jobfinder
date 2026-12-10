<?php

declare(strict_types=1);

namespace App\Service\Trefferliste;

use App\Entity\Anzeige;
use App\Entity\Bewertung;
use App\Entity\Sichtung;
use App\Entity\StellenOrt;

/**
 * Ein Treffer, wie die Trefferliste ihn zeigt.
 */
final readonly class Trefferzeile
{
    /** Höchstlänge der Kurzbegründung in Zeichen, ohne das angehängte „…“ */
    public const int KURZBEGRUENDUNG_ZEICHEN = 160;

    /**
     * @param StellenOrt|null $naechsterOrt nächstgelegener Ort (ohne Entfernung der erste), null ohne Ort
     * @param int             $weitereOrte  Zahl der übrigen Orte der Stelle
     * @param list<Anzeige>   $anzeigen     eine aktive Anzeige pro Quelle, mit Link
     * @param Bewertung|null  $bewertung    die aktuelle Bewertung, null = noch nicht bewertet
     */
    public function __construct(
        public Sichtung $sichtung,
        public ?StellenOrt $naechsterOrt,
        public int $weitereOrte,
        public array $anzeigen,
        public ?Bewertung $bewertung = null,
    ) {
    }

    /**
     * Die Begründung der aktuellen Bewertung, gekürzt auf höchstens KURZBEGRUENDUNG_ZEICHEN Zeichen am Ende eines
     * Worts, mit „…“, wenn etwas fehlt; null ohne Bewertung.
     */
    public function kurzbegruendung(): ?string
    {
        if (null === $this->bewertung) {
            return null;
        }

        $begruendung = trim((string) preg_replace('/\s+/u', ' ', $this->bewertung->getBegruendung()));
        if (mb_strlen($begruendung) <= self::KURZBEGRUENDUNG_ZEICHEN) {
            return $begruendung;
        }

        $kurz = mb_substr($begruendung, 0, self::KURZBEGRUENDUNG_ZEICHEN + 1);
        $wortende = mb_strrpos($kurz, ' ');
        // Ohne Leerzeichen (ein einziges langes Wort) wird mitten im Wort gekürzt.
        $kurz = false === $wortende || 0 === $wortende ? mb_substr($kurz, 0, self::KURZBEGRUENDUNG_ZEICHEN) : mb_substr($kurz, 0, $wortende);

        // Mehrbytesicher: rtrim() würde mit „–“ in der Zeichenliste einzelne Bytes anderer Zeichen abschneiden.
        return preg_replace('/[\s,;:.\-–]+$/u', '', $kurz).'…';
    }
}
