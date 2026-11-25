<?php

declare(strict_types=1);

namespace App\Service\Zuordnung;

use App\Entity\Anzeige;

final readonly class Zuordnungsergebnis
{
    public function __construct(
        public Anzeige $anzeige,
        public ZuordnungsArt $art,
    ) {
    }

    public function istNeueAnzeige(): bool
    {
        return ZuordnungsArt::AnzeigeAktualisiert !== $this->art;
    }
}
