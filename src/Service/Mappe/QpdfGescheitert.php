<?php

declare(strict_types=1);

namespace App\Service\Mappe;

/**
 * qpdf selbst ist gestört, nicht ein bestimmtes PDF: nicht installiert oder nicht ausführbar, Zeitüberschreitung oder
 * ein Fehler beim Zusammenfügen, obwohl jedes PDF einzeln lesbar ist.
 */
final class QpdfGescheitert extends \RuntimeException
{
    /**
     * @param string $grund        kurzer Grund für den Hinweis an den Jobsuchenden
     * @param string $einzelheiten Ausgabe von qpdf o. Ä., nur fürs Log
     */
    public function __construct(public readonly string $grund, string $einzelheiten = '', ?\Throwable $previous = null)
    {
        parent::__construct('' === $einzelheiten ? $grund : $grund.' '.$einzelheiten, previous: $previous);
    }
}
