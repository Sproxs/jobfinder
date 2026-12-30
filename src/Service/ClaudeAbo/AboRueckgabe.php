<?php

declare(strict_types=1);

namespace App\Service\ClaudeAbo;

/**
 * Was aus einem zurückgegebenen Ergebnis wurde (#306).
 */
enum AboRueckgabe: string
{
    /** Übernommen: Text ersetzt oder Schritt der Vorbereitung erledigt */
    case Uebernommen = 'uebernommen';
    /** Geprüft und unbrauchbar: Der Schritt ist gescheitert wie bei einer unbrauchbaren Antwort über den API-Key */
    case Unbrauchbar = 'unbrauchbar';
    /** Der Auftrag ist nicht (mehr) offen: schon zurückgegeben, ersetzt, neu angefordert oder nie da gewesen; nichts geändert */
    case NichtOffen = 'nicht_offen';
}
