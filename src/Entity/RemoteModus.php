<?php

declare(strict_types=1);

namespace App\Entity;

/**
 * Welche Arbeitsmodelle ein Suchprofil akzeptiert. Wie das beim Sichten gegen den Umkreis um den Wohnort
 * wirkt, regelt das Konzept (§ 4.5); hier wird es nur gespeichert.
 */
enum RemoteModus: string
{
    case Egal = 'egal';
    case NurRemote = 'nur_remote';
    case RemoteOderHybrid = 'remote_oder_hybrid';

    public function bezeichnung(): string
    {
        return match ($this) {
            self::Egal => 'egal',
            self::NurRemote => 'nur remote',
            self::RemoteOderHybrid => 'remote oder hybrid',
        };
    }

    /**
     * Bei „nur remote“ gibt es keinen Umkreis, bei allen anderen Modi ist er Pflicht.
     */
    public function hatUmkreis(): bool
    {
        return self::NurRemote !== $this;
    }
}
