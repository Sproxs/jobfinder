<?php

declare(strict_types=1);

namespace App\Entity;

/**
 * Worüber Anschreiben entstehen (Einstellung „Anschreiben schreiben über“, Konzept § 4.12, ADR 0011 A10, #306): das
 * Schreiben und Prüfen der automatischen Bewerbungen und die Knöpfe „Entwerfen“ und „Überarbeiten“.
 */
enum AnschreibenUeber: string
{
    /** Wie bisher: eigener API-Key, für Entwerfen und Überarbeiten sonst die KI-Freigabe (Standard) */
    case ApiKey = 'api_key';
    /** Über die geplante Aufgabe im eigenen Claude-Abo, die Aufträge über die Abo-Schnittstelle abholt */
    case Abo = 'abo';
    /**
     * Über das Abo; kommt nach ABO_ERSATZ_STUNDEN keine Antwort, über den eigenen gültigen API-Key, nie über die
     * KI-Freigabe; ohne ihn wartet der Schritt weiter auf das Abo (Frage 3 des PO vom 30.12.2026).
     */
    case AboMitErsatz = 'abo_mit_ersatz';

    /** Nach so vielen Stunden ohne Antwort aus dem Abo geht ein Auftrag bei „mit Ersatz“ über den API-Key */
    public const int ABO_ERSATZ_STUNDEN = 4;

    public function ueberAbo(): bool
    {
        return self::ApiKey !== $this;
    }

    public function bezeichnung(): string
    {
        return match ($this) {
            self::ApiKey => 'API-Key',
            self::Abo => 'Claude-Abo',
            self::AboMitErsatz => 'Claude-Abo mit API-Key als Ersatz nach 4 Stunden',
        };
    }
}
