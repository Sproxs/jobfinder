<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

/**
 * Wie die Bewerbungsadresse in der Originalanzeige ausgewählt wurde (Korrektur zu #300, Konzept § 4.12).
 */
enum Auswahlstand: string
{
    /**
     * Ohne KI nach den festen Regeln aus #299: Die Originalanzeige nennt keine Adresse, verlangt das Portal, wurde nicht
     * gelesen oder vor der Korrektur abgerufen.
     */
    case Regeln = 'regeln';
    /** Die KI hat unter den gefundenen Adressen gewählt, auch „keine eindeutige“ */
    case Gewaehlt = 'gewaehlt';
    /** Die Auswahl steht aus: wartet auf das Claude-Abo oder auf einen weiteren Versuch über den API-Key */
    case Offen = 'offen';
    /** Der Call brachte keine brauchbare Antwort; die Originalanzeige liefert keine Bewerbungsadresse */
    case Gescheitert = 'gescheitert';
}
