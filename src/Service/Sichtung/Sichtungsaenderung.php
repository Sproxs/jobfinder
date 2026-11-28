<?php

declare(strict_types=1);

namespace App\Service\Sichtung;

/**
 * Was sich beim (neuen) Sichten am Treffer-Status einer Sichtung geändert hat.
 */
enum Sichtungsaenderung
{
    /** Die Sichtung ist (wieder) Treffer geworden und steht auf „Neu“. */
    case NeuerTreffer;

    /** Ein Treffer bei „Neu“ ist wieder zur bloßen Sichtung geworden. */
    case Zurueckgefallen;

    /** Treffer bleibt Treffer, keiner bleibt keiner. */
    case Keine;
}
