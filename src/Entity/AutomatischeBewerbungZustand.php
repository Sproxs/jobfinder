<?php

declare(strict_types=1);

namespace App\Entity;

/**
 * Wie weit eine automatische Bewerbung ist (Glossar „Automatische Bewerbung“, Konzept § 4.12, #302). Verschickt wird mit
 * #302 noch nichts; die Zustände für den Versand (geplant, wird verschickt, verschickt, unklar) kommen mit #303.
 */
enum AutomatischeBewerbungZustand: string
{
    /** Schreiben und Prüfen laufen im Worker oder warten auf das Tageslimit des nächsten Tages */
    case WirdVorbereitet = 'wird_vorbereitet';
    /** Geprüft und versandfertig: Die zweite KI hat nichts gefunden, und es fehlt nichts */
    case Bereit = 'bereit';
    /** Wartende Bewerbung: vorbereitet, aber mit mindestens einem Grund (Wartegrund), sie nicht automatisch zu verschicken */
    case Wartet = 'wartet';
    /** Ein Schritt scheiterte technisch (KI nicht erreichbar, Antwort unbrauchbar, kein Kandidatenprofil); lässt sich erneut anstoßen */
    case Gescheitert = 'gescheitert';

    public function bezeichnung(): string
    {
        return match ($this) {
            self::WirdVorbereitet => 'wird vorbereitet',
            self::Bereit => 'geprüft und versandfertig',
            self::Wartet => 'wartet auf dich',
            self::Gescheitert => 'nicht fertig geworden',
        };
    }
}
