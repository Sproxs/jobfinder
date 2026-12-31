<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

/**
 * Was Originalanzeigenabruf für einen Treffer getan hat (#300); für die Zahlen von `app:originalanzeigen:abrufen`.
 */
enum Abrufausgang: string
{
    case Gelesen = 'gelesen';
    case RobotsVerboten = 'robots_verboten';
    case Fehlgeschlagen = 'fehlgeschlagen';
    /** Die Originalanzeige einer seiner Anzeigen wurde schon abgerufen (höchstens einmal) */
    case SchonAbgerufen = 'schon_abgerufen';
    /** Der Anzeigentext nennt schon eine Bewerbungsadresse (nach den festen Regeln oder beim Lesen durch die KI, #326) */
    case AdresseImText = 'adresse_im_text';
    /** Die KI liest den Anzeigentext noch (#326); abgerufen wird erst, wenn sie nichts gefunden hat (F1) */
    case KiLiestText = 'ki_liest_text';
    /** Keine Anzeige mit einem Link, den der Jobfinder abrufen darf */
    case KeinLink = 'kein_link';
    /** Ohne LLM_KEY_SCHLUESSEL ließe sich das Ergebnis nicht speichern; dann wird nichts abgerufen */
    case OhneSchluessel = 'ohne_schluessel';

    public function bezeichnung(): string
    {
        return match ($this) {
            self::Gelesen => 'Originalanzeige abgerufen und durchsucht',
            self::RobotsVerboten => 'robots.txt verbietet den Abruf',
            self::Fehlgeschlagen => 'Abruf gescheitert',
            self::SchonAbgerufen => 'schon abgerufen',
            self::AdresseImText => 'Bewerbungsadresse schon im Anzeigentext',
            self::KiLiestText => 'die KI liest den Anzeigentext noch',
            self::KeinLink => 'kein Link zum Abrufen',
            self::OhneSchluessel => 'ohne LLM_KEY_SCHLUESSEL nicht abgerufen',
        };
    }

    /** Ob dabei eine Seite der Firma angefragt wurde (robots.txt eingeschlossen) */
    public function istAbruf(): bool
    {
        return \in_array($this, [self::Gelesen, self::RobotsVerboten, self::Fehlgeschlagen], true);
    }
}
