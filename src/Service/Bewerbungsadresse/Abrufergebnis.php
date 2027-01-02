<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

/**
 * Wie der Abruf der Originalanzeige einer Anzeige oder einer Seite der Firma ausging (#300, Konzept § 4.12). Wiederholt
 * wird er nur nach den Regeln aus #366 (kurzer Ausfall, einmal nach dem Deployment, „Erneut suchen“).
 */
enum Abrufergebnis: string
{
    /** Abgerufen und nach den Regeln aus #299 durchsucht */
    case Gelesen = 'gelesen';
    /** Die robots.txt der Firma verbietet den Abruf oder ließ sich nicht lesen; abgerufen wurde nur sie */
    case RobotsVerboten = 'robots_verboten';
    /** Abruf gescheitert (nicht erreichbar, Zeit, Größe, keine Webseite, gesperrtes Ziel einer Weiterleitung …) */
    case Fehlgeschlagen = 'fehlgeschlagen';

    public function bezeichnung(): string
    {
        return match ($this) {
            self::Gelesen => 'abgerufen und durchsucht',
            self::RobotsVerboten => 'nicht abgerufen, die robots.txt der Seite verbietet es',
            self::Fehlgeschlagen => 'Abruf gescheitert',
        };
    }
}
