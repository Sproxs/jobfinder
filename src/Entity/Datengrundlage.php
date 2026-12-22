<?php

declare(strict_types=1);

namespace App\Entity;

/**
 * Wie viel über die Stelle bekannt war, als das LLM sie bewertet hat (Konzept § 4.6). „Dünn“, wenn nur ein
 * Ausschnitt der Anzeige vorlag (etwa bei Alert-Mails) oder die Beschreibung fehlte. Sagt nichts darüber,
 * wie gut die Stelle passt, und verändert den Score nicht.
 */
enum Datengrundlage: string
{
    case Gut = 'gut';
    case Mittel = 'mittel';
    case Duenn = 'duenn';

    public function bezeichnung(): string
    {
        return match ($this) {
            self::Gut => 'gut',
            self::Mittel => 'mittel',
            self::Duenn => 'dünn',
        };
    }
}
