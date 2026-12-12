<?php

declare(strict_types=1);

namespace App\Service\Konto;

use App\Entity\QuellenLauf;

/**
 * Ein Quellenlauf zu einer Abfrage aus den eigenen aktiven Suchprofilen, für die Übersicht zum eigenen Konto.
 */
final readonly class EigenerQuellenLauf
{
    public function __construct(
        public QuellenLauf $lauf,
        /**
         * Die Abfrage, wie sie aus dem eigenen Suchprofil entsteht. Der Lauf selbst trägt die Schreibweise des
         * Jobsuchenden, dessen Abfrage beim Zusammenlegen zuerst kam; die geht andere nichts an.
         */
        public string $suchbegriff,
    ) {
    }
}
