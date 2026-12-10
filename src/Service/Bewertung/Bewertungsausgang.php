<?php

declare(strict_types=1);

namespace App\Service\Bewertung;

/**
 * Wie der Versuch ausging, einen Treffer zu bewerten.
 */
enum Bewertungsausgang: string
{
    /** Eine neue Bewertung ist gespeichert */
    case Bewertet = 'bewertet';
    /** Kein Kandidatenprofil oder leerer Lebenslauf; es fand kein Call statt */
    case OhneKandidatenprofil = 'ohne_kandidatenprofil';
    /** Kein Treffer oder Stand „Verworfen“ bzw. „Absage“; es fand kein Call statt */
    case NichtBewertbar = 'nicht_bewertbar';
    /** Fehler des LLM oder ungültige Antwort; es ist keine Bewertung gespeichert */
    case Fehler = 'fehler';
}
