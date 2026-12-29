<?php

declare(strict_types=1);

namespace App\Entity;

/**
 * Warum eine vorbereitete Bewerbung wartet, statt versandfertig zu sein (Glossar „Wartende Bewerbung“, Konzept § 4.12,
 * #302). Eine Bewerbung kann mehrere Gründe zugleich haben. Gründe, die erst mit Versand und Auswahl dazukommen (keine
 * Bewerbungsadresse, schon eine Bewerbung an diese Firma, Anhang), legen #303 und #304 fest.
 */
enum Wartegrund: string
{
    /** Die zweite KI hat auch im zweiten Versuch Mängel gefunden (bzw. am eigenen Anschreiben, das nicht neu geschrieben wird) */
    case PruefungNichtBestanden = 'pruefung_nicht_bestanden';
    /** Die Anzeige fragt nach einem Gehaltswunsch, und der Jobsuchende hat keinen hinterlegt (oder er lässt sich nicht entschlüsseln) */
    case GehaltswunschFehlt = 'gehaltswunsch_fehlt';
    /** Die Anzeige fragt nach dem Startdatum, und der Jobsuchende hat keins hinterlegt (oder es lässt sich nicht entschlüsseln) */
    case StartdatumFehlt = 'startdatum_fehlt';
    /** Der Treffer hatte schon ein Anschreiben; es wird nicht überschrieben und nicht automatisch verschickt */
    case EigenesAnschreiben = 'eigenes_anschreiben';

    public function bezeichnung(): string
    {
        return match ($this) {
            self::PruefungNichtBestanden => 'Prüfung nicht bestanden',
            self::GehaltswunschFehlt => 'Die Anzeige fragt nach deinem Gehaltswunsch, in den Einstellungen fehlt er oder lässt sich nicht lesen',
            self::StartdatumFehlt => 'Die Anzeige fragt nach deinem Startdatum, in den Einstellungen fehlt es oder lässt sich nicht lesen',
            self::EigenesAnschreiben => 'Eigenes Anschreiben vorhanden',
        };
    }
}
