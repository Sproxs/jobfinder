<?php

declare(strict_types=1);

namespace App\Service\Tagesmail;

/**
 * Ergebnis der Auswahl für einen Durchlauf der Tagesmail (#260): der Inhalt der Mail und die Treffer, die danach als
 * geprüft gelten, auch die unter „und X weitere“ und die, die an Mindest-Score, Stand oder „nicht mehr ausgeschrieben“
 * gescheitert sind.
 */
final readonly class Tagesmaildurchlauf
{
    /**
     * @param list<int> $zuPruefen IDs der Sichtungen
     */
    public function __construct(
        public Tagesmailinhalt $inhalt,
        public array $zuPruefen,
        /**
         * Ob ein Treffer länger als Tagesmailauswahl::AUSFALL_NACH_STUNDEN auf seine Bewertung wartet (#265), gleich ob
         * die Mail den Ausfall meldet oder er schon gemeldet ist. Ohne solchen Treffer ist ein gemeldeter Ausfall vorbei.
         */
        public bool $bewertungsausfallBesteht = false,
        /**
         * Bis wann der Durchlauf verschickte und wartende automatische Bewerbungen berücksichtigt hat (#305); der nächste
         * Durchlauf beginnt dort (Jobsuchender::getTagesmailZuletztGeprueftAm()). null = jetzt.
         */
        public ?\DateTimeImmutable $stichzeit = null,
    ) {
    }
}
