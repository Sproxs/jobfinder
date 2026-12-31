<?php

declare(strict_types=1);

namespace App\Entity;

/**
 * Wofür ein LLM-Call gemacht wurde (Konzept § 4.6, „Verbrauch“). Das Tageslimit gilt für alle Zwecke zusammen,
 * außer für Anschreiben: Sie haben ein eigenes Tageslimit, mit dem eigenen API-Key wie über die KI-Freigabe (Konzept
 * § 4.11, #288).
 */
enum LlmZweck: string
{
    /** Einen Treffer gegen das Kandidatenprofil bewerten (#88) */
    case Bewerten = 'bewerten';
    /** Eine manuell hinzugefügte Stelle vorausfüllen (Konzept § 4.3) */
    case Vorausfuellen = 'vorausfuellen';
    /** Kurze Testanfrage von `app:llm:probe` */
    case Probe = 'probe';
    /** Einen Anschreiben-Entwurf zu einem Treffer schreiben (Konzept § 4.11, #215) */
    case Anschreiben = 'anschreiben';
    /** Ein Anschreiben per Anweisung überarbeiten (Konzept § 4.11, #216) */
    case Ueberarbeiten = 'ueberarbeiten';
    /** Den Mailtext einer automatischen Bewerbung schreiben (Konzept § 4.12, #302) */
    case BewerbungSchreiben = 'bewerbung_schreiben';
    /** Den Mailtext einer automatischen Bewerbung durch eine zweite KI prüfen lassen (Konzept § 4.12, #302) */
    case BewerbungPruefen = 'bewerbung_pruefen';
    /** Die Bewerbungsadresse unter den Adressen der Originalanzeige auswählen (Konzept § 4.12, Korrektur zu #300) */
    case Bewerbungsadresse = 'bewerbungsadresse';
    /** Den Anzeigentext nach der Bewerbungsadresse lesen (Konzept § 4.12, #326) */
    case BewerbungsadresseText = 'adresse_aus_text';
    /**
     * Die Webseite der Firma im Web suchen (Konzept § 4.12, #327). Nur über das Claude-Abo als Abo-Auftrag, nie als Call
     * über den API-Key: Ohne Abo nutzt der Jobfinder nur Links und Mail-Domains aus der Anzeige (F6).
     */
    case WebseiteSuchen = 'webseite_suchen';
    /** Die Bewerbungsadresse unter den Adressen auf der Webseite der Firma auswählen (Konzept § 4.12, #327) */
    case BewerbungsadresseWebseite = 'adresse_von_webseite';

    /**
     * Zwecke mit eigenem Tageslimit: mit dem eigenen API-Key LLM_TAGESLIMIT_ANSCHREIBEN bzw. der eigene Wert, über die
     * KI-Freigabe das Tageslimit für Anschreiben der Freigabe (Konzept § 4.11, #288). Schreiben und Prüfen der
     * automatischen Bewerbung zählen mit in dieses Tageslimit (#302), ebenso die Auswahl der Bewerbungsadresse in der
     * Originalanzeige (Korrektur zu #300), das Lesen des Anzeigentexts (#326) und die Auswahl auf der Webseite
     * der Firma (#327), die wie sie über den Weg des Anschreibens laufen; nie über die KI-Freigabe.
     *
     * @return list<self>
     */
    public static function fuerAnschreiben(): array
    {
        return [self::Anschreiben, self::Ueberarbeiten, self::BewerbungSchreiben, self::BewerbungPruefen, self::Bewerbungsadresse, self::BewerbungsadresseText, self::WebseiteSuchen, self::BewerbungsadresseWebseite];
    }

    /**
     * Zwecke, die nur über den eigenen API-Key laufen, nie über die KI-Freigabe (ADR 0011 A10, Konzept § 4.12).
     */
    public function nurEigenerKey(): bool
    {
        return \in_array($this, [self::BewerbungSchreiben, self::BewerbungPruefen, self::Bewerbungsadresse, self::BewerbungsadresseText, self::WebseiteSuchen, self::BewerbungsadresseWebseite], true);
    }

    /**
     * Zwecke, die der Jobsuchende selbst anstößt und die deshalb auch während der Pause nach aufgebrauchtem Guthaben bei
     * Anthropic anfragen (Entscheidungen des PO vom 26.12.2026, #285): Wer gerade aufgeladen hat, soll es sofort merken.
     * Dazu gehören Schreiben und Prüfen der automatischen Bewerbung, die auf Knopfdruck laufen (#302).
     */
    public function fragtTrotzGuthabenpauseAn(): bool
    {
        return \in_array($this, [self::Anschreiben, self::Ueberarbeiten, self::Vorausfuellen, self::BewerbungSchreiben, self::BewerbungPruefen], true);
    }

    public function istFuerAnschreiben(): bool
    {
        return \in_array($this, self::fuerAnschreiben(), true);
    }

    public function bezeichnung(): string
    {
        return match ($this) {
            self::Bewerten => 'Bewerten',
            self::Vorausfuellen => 'Vorausfüllen',
            self::Probe => 'Testanfrage',
            self::Anschreiben => 'Anschreiben',
            self::Ueberarbeiten => 'Anschreiben überarbeiten',
            self::BewerbungSchreiben => 'Automatische Bewerbung schreiben',
            self::BewerbungPruefen => 'Automatische Bewerbung prüfen',
            self::Bewerbungsadresse => 'Bewerbungsadresse auswählen',
            self::BewerbungsadresseText => 'Bewerbungsadresse im Anzeigentext suchen',
            self::WebseiteSuchen => 'Webseite der Firma suchen',
            self::BewerbungsadresseWebseite => 'Bewerbungsadresse auf der Webseite der Firma auswählen',
        };
    }
}
