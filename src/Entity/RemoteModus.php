<?php

declare(strict_types=1);

namespace App\Entity;

/**
 * Welche Arbeitsmodelle ein Suchprofil akzeptiert. Wie das beim Sichten gegen Ort und Umkreis
 * wirkt, regelt das Konzept (§ 4.5); hier wird es nur gespeichert.
 */
enum RemoteModus: string
{
    case Egal = 'egal';
    case NurRemote = 'nur_remote';
    case RemoteOderHybrid = 'remote_oder_hybrid';
    case VorOrtOkay = 'vor_ort_okay';

    public function bezeichnung(): string
    {
        return match ($this) {
            self::Egal => 'egal',
            self::NurRemote => 'nur remote',
            self::RemoteOderHybrid => 'remote oder hybrid',
            self::VorOrtOkay => 'vor Ort okay',
        };
    }

    /**
     * Nur bei „nur remote“ darf ein Suchprofil ohne Ort auskommen.
     */
    public function brauchtOrt(): bool
    {
        return self::NurRemote !== $this;
    }
}
