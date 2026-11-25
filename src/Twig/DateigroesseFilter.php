<?php

declare(strict_types=1);

namespace App\Twig;

use App\Service\Backup\Dateigroesse;
use Twig\Attribute\AsTwigFilter;

final class DateigroesseFilter
{
    /**
     * `{{ bytes|dateigroesse }}`, z. B. „3,0 MB“; leer bleibt „–“.
     */
    #[AsTwigFilter('dateigroesse')]
    public function dateigroesse(?int $bytes): string
    {
        return null === $bytes ? '–' : Dateigroesse::lesbar($bytes);
    }
}
