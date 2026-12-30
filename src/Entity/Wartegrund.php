<?php

declare(strict_types=1);

namespace App\Entity;

/**
 * Warum eine vorbereitete Bewerbung wartet, statt versandfertig zu sein (Glossar „Wartende Bewerbung“, Konzept § 4.12,
 * #302, #303). Eine Bewerbung kann mehrere Gründe zugleich haben. Die Gründe aus der Vorbereitung (#302) betreffen den
 * Text; die aus der letzten Prüfung vor dem Versand (#303) betreffen Empfänger, Firma, Anhang und den Versand selbst.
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
    /** Keine erkannte Bewerbungsadresse aus der Anzeige (auch, wenn der Jobsuchende sie geändert, eingetragen oder entfernt hat) */
    case KeineBewerbungsadresse = 'keine_bewerbungsadresse';
    /** An dieselbe Firma ging in den letzten 90 Tagen schon eine Bewerbung (automatisch oder von Hand) */
    case FirmaInNeunzigTagen = 'firma_in_90_tagen';
    /** Die erkannte Bewerbungsadresse ist als Empfänger einer Mail ungültig, oder der Mailserver nimmt sie nicht an, bevor etwas rausgeht */
    case BewerbungsadresseUngueltig = 'bewerbungsadresse_ungueltig';
    /** Kein als Standard markiertes Dokument der Art Lebenslauf */
    case LebenslaufFehlt = 'lebenslauf_fehlt';
    /** Die Anhänge sind zusammen größer als 10 MB */
    case AnhangZuGross = 'anhang_zu_gross';
    /** Ein Dokument für den Anhang lässt sich nicht entschlüsseln oder nicht zur PDF machen */
    case AnhangNichtLesbar = 'anhang_nicht_lesbar';
    /** Der Versand brach nach dem Vermerk ab; ob die Mail ankam, ist unklar. Sie wird nie wiederholt */
    case VersandUnklar = 'versand_unklar';

    public function bezeichnung(): string
    {
        return match ($this) {
            self::PruefungNichtBestanden => 'Prüfung nicht bestanden',
            self::GehaltswunschFehlt => 'Die Anzeige fragt nach deinem Gehaltswunsch, in den Einstellungen fehlt er oder lässt sich nicht lesen',
            self::StartdatumFehlt => 'Die Anzeige fragt nach deinem Startdatum, in den Einstellungen fehlt es oder lässt sich nicht lesen',
            self::EigenesAnschreiben => 'Eigenes Anschreiben vorhanden',
            self::KeineBewerbungsadresse => 'Keine Bewerbungsadresse aus der Anzeige; an eine geänderte oder selbst eingetragene Adresse verschickt der Jobfinder nicht',
            self::FirmaInNeunzigTagen => 'An diese Firma ging in den letzten 90 Tagen schon eine Bewerbung',
            self::BewerbungsadresseUngueltig => 'Die Bewerbungsadresse aus der Anzeige ist keine gültige Mailadresse oder dein Mailserver nimmt sie nicht an; der Jobfinder verschickt nicht dorthin',
            self::LebenslaufFehlt => 'Kein Lebenslauf als Standard in deinen Unterlagen; ohne ihn verschickt der Jobfinder nichts',
            self::AnhangZuGross => 'Die Dokumente für den Anhang sind zusammen größer als 10 MB',
            self::AnhangNichtLesbar => 'Ein Dokument für den Anhang lässt sich nicht lesen oder nicht als PDF anhängen',
            self::VersandUnklar => 'Der Versand brach ab, ob die Mail ankam, ist unklar. Sieh in deinem Postfach unter „Gesendet“ nach; der Jobfinder verschickt sie nicht noch einmal',
        };
    }
}
