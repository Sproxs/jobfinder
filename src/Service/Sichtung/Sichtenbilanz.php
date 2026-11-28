<?php

declare(strict_types=1);

namespace App\Service\Sichtung;

/**
 * Zähler eines Sichtens für einen Jobsuchenden: wie viele Sichtungen berechnet wurden, wie viele davon
 * neue Treffer sind und wie viele Treffer zur Sichtung zurückgefallen sind.
 */
final class Sichtenbilanz
{
    public int $sichtungen = 0;
    public int $neueTreffer = 0;
    public int $zurueckgefallen = 0;

    public function zaehlen(Sichtungsaenderung $aenderung): void
    {
        ++$this->sichtungen;

        match ($aenderung) {
            Sichtungsaenderung::NeuerTreffer => ++$this->neueTreffer,
            Sichtungsaenderung::Zurueckgefallen => ++$this->zurueckgefallen,
            Sichtungsaenderung::Keine => null,
        };
    }

    public function addieren(self $andere): void
    {
        $this->sichtungen += $andere->sichtungen;
        $this->neueTreffer += $andere->neueTreffer;
        $this->zurueckgefallen += $andere->zurueckgefallen;
    }
}
