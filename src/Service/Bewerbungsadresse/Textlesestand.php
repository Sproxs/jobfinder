<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

/**
 * Wo das Lesen des Anzeigentexts durch die KI für einen Treffer steht (#326, Textlesungen::fuerTreffer()); bestimmt, ob
 * danach die Originalanzeige abgerufen wird (F1).
 */
enum Textlesestand
{
    /** Nicht nötig: kein Text, die festen Regeln nennen eine Bewerbungsadresse, oder die Anzeige verlangt das Portal */
    case NichtNoetig;
    /** Die Antwort steht aus (Claude-Abo, Tageslimit, Fehler, oder schon 20 wartende des Kontos); erst danach weiter */
    case Aussteht;
    /** Die KI hat eine Bewerbungsadresse im Text gewählt */
    case AdresseGefunden;
    /** Gelesen, aber keine Adresse: keine eindeutige, Mail ausgeschlossen oder gescheitert */
    case KeineAdresse;
}
