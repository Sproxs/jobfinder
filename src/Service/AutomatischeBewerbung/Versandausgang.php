<?php

declare(strict_types=1);

namespace App\Service\AutomatischeBewerbung;

/**
 * Was ein Versuch ergab, eine automatische Bewerbung zu verschicken (#303).
 */
enum Versandausgang: string
{
    /** An die Bewerbungsadresse der Firma verschickt, Treffer auf „Beworben“ */
    case Verschickt = 'verschickt';
    /** Im Probelauf an die eigene Adresse verschickt */
    case ProbelaufVerschickt = 'probelauf';
    /** Die letzte Prüfung fand einen Grund zu warten (keine Adresse, Firma in 90 Tagen, Anhang, Text geändert) */
    case Wartet = 'wartet';
    /** Jetzt nicht (Versand aus, Stand, nicht mehr ausgeschrieben, Tagesgrenze, kein Postfach, Pause); es bleibt, wie es ist */
    case Uebersprungen = 'uebersprungen';
    /** Vermerkt, aber der Mailserver hat nichts bekommen (nicht erreichbar, Anmeldung abgelehnt); später erneut */
    case NichtBegonnen = 'nicht_begonnen';
    /** Vermerkt, und ob die Mail ankam, ist unklar (auch nach der einen Wiederholung); sie wartet und wird nicht mehr wiederholt */
    case Unklar = 'unklar';
    /** Ein unerwarteter Fehler bei dieser Bewerbung; der Lauf geht mit den übrigen weiter (vor dem Vermerk: frühestens nach 15 Minuten ein neuer Versuch, danach: unklar) */
    case Fehler = 'fehler';

    public function bezeichnung(): string
    {
        return match ($this) {
            self::Verschickt => 'an die Firma verschickt',
            self::ProbelaufVerschickt => 'im Probelauf an die eigene Adresse verschickt',
            self::Wartet => 'wartet (letzte Prüfung vor dem Versand)',
            self::Uebersprungen => 'jetzt nicht dran',
            self::NichtBegonnen => 'Mailserver hat nichts bekommen, später erneut',
            self::Unklar => 'unklar, ob angekommen (wird nicht wiederholt)',
            self::Fehler => 'Fehler (siehe Log)',
        };
    }
}
