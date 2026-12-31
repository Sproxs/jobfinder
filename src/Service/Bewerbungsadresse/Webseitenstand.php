<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

/**
 * Wo die Suche nach der Bewerbungsadresse auf der Webseite der Firma für eine Anzeige steht (#327, Konzept § 4.12).
 */
enum Webseitenstand: string
{
    /** Die geplante Aufgabe im Claude-Abo sucht die Webseite (Abo-Auftrag); bis dahin keine Links */
    case SucheOffen = 'suche_offen';
    /** Die Links stehen fest; der Worker ruft die Seiten ab */
    case AbrufOffen = 'abruf_offen';
    /** Die Seiten sind abgerufen; die Adressen darauf und die Auswahl der KI stehen an der Suche */
    case Abgerufen = 'abgerufen';
    /** Weder die Suche noch die Anzeige ergab einen Link, den der Jobfinder abrufen darf */
    case KeineSeite = 'keine_seite';
}
