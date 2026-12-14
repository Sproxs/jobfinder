<?php

declare(strict_types=1);

namespace App\Twig;

use App\Repository\JobsuchenderRepository;
use Twig\Attribute\AsTwigFunction;

/**
 * Zahl der wartenden Konten für den Navigationslink „Konten“ (#198); die Navigation fragt sie nur für Admins ab.
 */
final readonly class WartendeKontenZahl
{
    public function __construct(private JobsuchenderRepository $jobsuchende)
    {
    }

    /**
     * `{{ wartende_konten_zahl() }}`: wartende Konten außerhalb der Löschfrist.
     */
    #[AsTwigFunction('wartende_konten_zahl')]
    public function zahl(): int
    {
        return $this->jobsuchende->anzahlWartender();
    }
}
