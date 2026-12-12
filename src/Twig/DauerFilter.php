<?php

declare(strict_types=1);

namespace App\Twig;

use App\Service\Status\Dauer;
use Twig\Attribute\AsTwigFilter;

final class DauerFilter
{
    /**
     * `{{ sekunden|dauer }}`, z. B. „2 Std. 5 Min.“; leer bleibt „–“.
     */
    #[AsTwigFilter('dauer')]
    public function dauer(?int $sekunden): string
    {
        return null === $sekunden ? '–' : Dauer::lesbar($sekunden);
    }
}
