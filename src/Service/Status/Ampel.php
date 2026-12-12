<?php

declare(strict_types=1);

namespace App\Service\Status;

/**
 * Stufen der Ampel für die Auslastung auf der Statusseite (Konzept § 4.7).
 */
enum Ampel: string
{
    case Gruen = 'gruen';
    case Gelb = 'gelb';
    case Rot = 'rot';

    public function bezeichnung(): string
    {
        return match ($this) {
            self::Gruen => 'Grün',
            self::Gelb => 'Gelb',
            self::Rot => 'Rot',
        };
    }

    /**
     * Die schlechtere der beiden Stufen.
     */
    public function mit(self $andere): self
    {
        return $andere->rang() > $this->rang() ? $andere : $this;
    }

    private function rang(): int
    {
        return match ($this) {
            self::Gruen => 0,
            self::Gelb => 1,
            self::Rot => 2,
        };
    }
}
