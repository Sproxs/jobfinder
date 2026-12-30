<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Regelmäßig vom Scheduler: gibt KI-Schritte, die zu lange auf das Claude-Abo warten oder nicht mehr darauf warten
 * sollen, über den API-Key an den Worker (#306, AboAuftraege::ersetzen()).
 */
final readonly class AboAuftraegeErsetzen
{
}
