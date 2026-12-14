<?php

declare(strict_types=1);

namespace App\Twig;

use App\Entity\Jobsuchender;
use App\Service\KiFreigabe\KiFreigabeAnfragen;
use Symfony\Bundle\SecurityBundle\Security;
use Twig\Attribute\AsTwigFunction;

/**
 * Zahl der offenen Anfragen der KI-Freigabe am Navigationslink „Konten“ (#197). Nur für Admins; die Navigation fragt
 * sie nur ab, wenn sie den Link zeigt.
 */
final readonly class KiFreigabeAnfragenZahl
{
    public function __construct(
        private Security $security,
        private KiFreigabeAnfragen $anfragen,
    ) {
    }

    /**
     * `{{ ki_freigabe_anfragen_offen() }}`: offene Anfragen in der Kontenliste des angemeldeten Admins, sonst 0.
     */
    #[AsTwigFunction('ki_freigabe_anfragen_offen')]
    public function anzahl(): int
    {
        $nutzer = $this->security->getUser();
        if (!$nutzer instanceof Jobsuchender || !$this->security->isGranted('ROLE_ADMIN')) {
            return 0;
        }

        return $this->anfragen->anzahlOffene($nutzer);
    }
}
