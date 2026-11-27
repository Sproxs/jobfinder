<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\QuellenLaufArt;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'app:ba:lauf', description: 'Startet sofort einen regulären BA-Lauf (Suche, Details, Zuordnung für alle aktiven Suchprofile)')]
final class BaLaufCommand extends BaLaufAusfuehren
{
    protected function art(): QuellenLaufArt
    {
        return QuellenLaufArt::Regulaer;
    }
}
