<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Neues Sichten für einen Jobsuchenden, nachdem sich eines seiner Suchprofile oder sein Wohnort geändert hat
 * (Konzept § 3). Trägt nur die ID: Der Handler liest den Stand zum Zeitpunkt der Verarbeitung, deshalb ergeben
 * mehrere Messages in beliebiger Reihenfolge denselben Endstand.
 */
final readonly class NeuesSichten
{
    public function __construct(public int $jobsuchenderId)
    {
    }
}
