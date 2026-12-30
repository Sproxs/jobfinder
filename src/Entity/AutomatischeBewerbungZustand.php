<?php

declare(strict_types=1);

namespace App\Entity;

/**
 * Wie weit eine automatische Bewerbung ist (Glossar „Automatische Bewerbung“, Konzept § 4.12): vorbereiten (#302) und
 * verschicken (#303). Ist unklar, ob eine Mail ankam (auch die eine Wiederholung einer abgebrochenen Übergabe scheiterte,
 * oder der Lauf brach nach dem Vermerk ab), wartet die Bewerbung mit dem Grund Wartegrund::VersandUnklar und wird nicht
 * mehr wiederholt.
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
    /** Vor dem Versand vermerkt („nie doppelt“, Festlegung 4); die Mail geht gerade raus oder der Versand brach ab */
    case WirdVerschickt = 'wird_verschickt';
    /** Im Probelauf an die eigene Adresse verschickt; nach dem Umschalten auf „Echt“ wird sie nachgeholt */
    case ProbelaufVerschickt = 'probelauf';
    /** An die Bewerbungsadresse der Firma verschickt; der Treffer steht danach auf „Beworben“ */
    case Verschickt = 'verschickt';

    public function bezeichnung(): string
    {
        return match ($this) {
            self::WirdVorbereitet => 'wird vorbereitet',
            self::Bereit => 'geprüft und versandfertig',
            self::Wartet => 'wartet auf dich',
            self::Gescheitert => 'nicht fertig geworden',
            self::WirdVerschickt => 'wird verschickt',
            self::ProbelaufVerschickt => 'im Probelauf an dich verschickt',
            self::Verschickt => 'verschickt',
        };
    }
}
