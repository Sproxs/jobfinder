<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

/**
 * Warum ein Treffer keine Bewerbungsadresse hat (#365, Regel 1), für „Wartet auf dich“ auf der Seite „Bewerbungen“.
 * Gibt es mehrere Gründe, zählt der, mit dem der Jobsuchende weiterkommt: erst das Formular, dann die allgemeine Adresse
 * (TrefferAdresse::grundOhneAdresse()).
 */
enum Adressgrund: string
{
    /** Die Firma will ein Formular oder Portal: Bewerbungslink gefunden oder die Anzeige schließt Mail aus */
    case Formular = 'formular';
    /** Nur eine allgemeine Adresse (info@, kontakt@ …) gefunden; der Jobsuchende kann sie übernehmen (K2) */
    case AllgemeineAdresse = 'allgemeine_adresse';
    /** Der Jobsuchende hat die Bewerbungsadresse entfernt */
    case Entfernt = 'entfernt';
    /** Die KI liest noch, eine Auswahl steht aus oder die Webseite der Firma wird noch gesucht oder abgerufen */
    case SucheLaeuft = 'suche_laeuft';
    /** Die Seiten der Firma waren nicht erreichbar oder durften nicht abgerufen werden */
    case NichtErreichbar = 'nicht_erreichbar';
    /** Gesucht und nichts gefunden */
    case NichtsGefunden = 'nichts_gefunden';

    public function satz(): string
    {
        return match ($this) {
            self::Formular => 'Die Firma will eine Bewerbung über ihr Formular oder Portal; „Link öffnen“ führt dorthin.',
            self::AllgemeineAdresse => 'Die Firma nennt nur eine allgemeine Adresse; übernimmst du sie, geht die Bewerbung an sie.',
            self::Entfernt => 'Du hast die Bewerbungsadresse entfernt.',
            self::SucheLaeuft => 'Die Suche nach der Bewerbungsadresse läuft noch.',
            self::NichtErreichbar => 'Die Seite der Firma war nicht erreichbar, deshalb fehlt die Bewerbungsadresse.',
            self::NichtsGefunden => 'Weder die Anzeige noch die Seiten der Firma nennen eine Bewerbungsadresse.',
        };
    }
}
