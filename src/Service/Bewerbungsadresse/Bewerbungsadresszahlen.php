<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

/**
 * Ergebnis von Bewerbungsadresszaehlung (#299), nur Zahlen.
 */
final readonly class Bewerbungsadresszahlen
{
    /**
     * @param array<string, int> $nachStand Treffer je Adressstand (Wert des Enums), aus dem Anzeigentext
     * @param int                $freemail  davon mit erkannter Bewerbungsadresse bei einem Freemail-Anbieter
     * @param int                $geaendert Treffer mit eigener Bewerbungsadresse des Jobsuchenden
     * @param int                $entfernt  Treffer, an denen der Jobsuchende die Bewerbungsadresse entfernt hat
     */
    public function __construct(
        public int $treffer,
        public array $nachStand,
        public int $freemail,
        public int $geaendert,
        public int $entfernt,
    ) {
    }

    public function anzahl(Adressstand $stand): int
    {
        return $this->nachStand[$stand->value] ?? 0;
    }
}
