<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

/**
 * Ergebnis von Bewerbungsadresszaehlung (#299, #300), nur Zahlen.
 */
final readonly class Bewerbungsadresszahlen
{
    /** Wie das Lesen des Anzeigentexts durch die KI ausging (#326), Schlüssel von $textlesungen */
    public const array TEXTLESUNGEN = ['adresse', 'keine', 'mail_ausgeschlossen', 'aussteht', 'gescheitert'];

    /**
     * @param array<string, int> $nachStand         Treffer je Adressstand (Wert des Enums), nur aus dem Anzeigentext
     * @param int                $freemail          davon mit erkannter Bewerbungsadresse bei einem Freemail-Anbieter
     * @param int                $geaendert         Treffer mit eigener Bewerbungsadresse des Jobsuchenden
     * @param int                $entfernt          Treffer, an denen der Jobsuchende die Bewerbungsadresse entfernt hat
     * @param array<string, int> $originalanzeigen  Treffer je Abrufergebnis der Originalanzeige (Wert des Enums, #300)
     * @param int                $adresseOriginal   Treffer mit Bewerbungsadresse in der Originalanzeige allein
     * @param int                $freemailOriginal  davon bei einem Freemail-Anbieter
     * @param int                $bewerbungslink    Treffer mit Bewerbungslink (Formular in der Originalanzeige)
     * @param int                $insgesamtText     Treffer, deren Bewerbungsadresse die festen Regeln im Anzeigentext erkannten
     * @param int                $insgesamtOriginal Treffer, deren Bewerbungsadresse aus der Originalanzeige stammt
     * @param array<string, int> $textlesungen      Treffer je Ausgang des Lesens durch die KI (TEXTLESUNGEN, #326)
     * @param int                $insgesamtKi       Treffer, deren Bewerbungsadresse die KI im Anzeigentext gewählt hat;
     *                                              nicht in $insgesamtText
     */
    public function __construct(
        public int $treffer,
        public array $nachStand,
        public int $freemail,
        public int $geaendert,
        public int $entfernt,
        public array $originalanzeigen = [],
        public int $adresseOriginal = 0,
        public int $freemailOriginal = 0,
        public int $bewerbungslink = 0,
        public int $insgesamtText = 0,
        public int $insgesamtOriginal = 0,
        public array $textlesungen = [],
        public int $insgesamtKi = 0,
    ) {
    }

    public function gelesen(string $ausgang): int
    {
        return $this->textlesungen[$ausgang] ?? 0;
    }

    public function nichtGelesen(): int
    {
        return $this->treffer - array_sum($this->textlesungen);
    }

    public function anzahl(Adressstand $stand): int
    {
        return $this->nachStand[$stand->value] ?? 0;
    }

    public function abgerufen(Abrufergebnis $ergebnis): int
    {
        return $this->originalanzeigen[$ergebnis->value] ?? 0;
    }

    public function nichtAbgerufen(): int
    {
        return $this->treffer - array_sum($this->originalanzeigen);
    }
}
