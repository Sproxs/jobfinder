<?php

declare(strict_types=1);

namespace App\Entity;

/**
 * Zustand der KI-Freigabe eines Jobsuchenden (ADR 0008), wie ihn Kontenliste und Einstellungen zeigen.
 */
enum KiFreigabeStand: string
{
    /** Keine Freigabe oder vom Admin beendet */
    case Aus = 'aus';
    /** Erteilt, der Jobsuchende hat noch nicht zugestimmt; es findet kein Call über den Key des Admins statt */
    case WartetAufZustimmung = 'wartet';
    /** Zugestimmt, und der Key des Admins ist gültig */
    case Aktiv = 'aktiv';
    /** Zugestimmt, aber der Key des Admins fehlt, ist ungültig oder nicht entschlüsselbar, oder der Admin ist in der Löschfrist */
    case Ruht = 'ruht';

    public function bezeichnung(): string
    {
        return match ($this) {
            self::Aus => 'aus',
            self::WartetAufZustimmung => 'wartet auf Zustimmung',
            self::Aktiv => 'aktiv',
            self::Ruht => 'ruht',
        };
    }
}
