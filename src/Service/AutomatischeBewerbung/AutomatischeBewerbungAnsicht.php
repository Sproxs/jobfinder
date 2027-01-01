<?php

declare(strict_types=1);

namespace App\Service\AutomatischeBewerbung;

use App\Entity\AutomatischeBewerbung;

/**
 * Was die Detailansicht im Abschnitt „Automatische Bewerbung“ zeigt (#302, #303).
 */
final readonly class AutomatischeBewerbungAnsicht
{
    /**
     * @param list<string>|null          $maengel          null = nicht entschlüsselbar
     * @param list<VerschickteBewerbung> $verschickteMails jede verschickte Mail, neueste zuerst (#303); leer = noch keine
     */
    public function __construct(
        /** null = noch nie angestoßen */
        public ?AutomatischeBewerbung $bewerbung,
        public bool $laeuft,
        public ?array $maengel,
        /** Warum sich gerade nichts anstoßen lässt; null = Knopf aktiv */
        public ?string $sperrgrund,
        /** Ob das Anschreiben seit dem Ende der Vorbereitung geändert wurde; dann gilt die Prüfung nicht mehr für den Text */
        public bool $anschreibenSeitherGeaendert = false,
        public array $verschickteMails = [],
        /** Ob sich der Treffer hier verwerfen lässt (Probelauf, versandfertig oder wartend, #303) */
        public bool $verwerfbar = false,
        /** Ob der nächste Schritt auf die geplante Aufgabe im Claude-Abo wartet (#306) */
        public bool $wartetAufAbo = false,
        /** Ob es den Knopf „Abschicken“ gibt (Freigabe im Einzelfall, #304, Bewerbungsfreigabe) */
        public bool $abschickbar = false,
        /** Ob es den Knopf „Stoppen“ gibt (#344, Bewerben::stoppbarMit()) */
        public bool $stoppbar = false,
    ) {
    }
}
