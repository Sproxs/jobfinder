<?php

declare(strict_types=1);

namespace App\Service\Mappe;

/**
 * Die Bewerbungsmappe lässt sich nicht erstellen; nichts wird festgehalten. Die Meldung ist für den Jobsuchenden
 * bestimmt und nennt die betroffenen Dokumente.
 */
final class MappeNichtErstellbar extends \RuntimeException
{
}
