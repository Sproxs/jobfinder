<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\QuellenLaufArt;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'app:ba:voll-abgleich', description: 'Startet sofort einen BA-Voll-Abgleich (jede Abfrage ohne Datumsgrenze, verschwundene Anzeigen markieren, auch die, deren Abfragen alle nicht mehr laufen)')]
final class BaVollAbgleichCommand extends BaLaufAusfuehren
{
    protected function art(): QuellenLaufArt
    {
        return QuellenLaufArt::VollAbgleich;
    }
}
