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
    ) {
    }
}
