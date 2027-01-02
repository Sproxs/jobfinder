<?php

declare(strict_types=1);

namespace App\Twig;

use App\Service\Trefferliste\Passungsgruppe;
use Twig\Attribute\AsTwigFilter;
use Twig\Attribute\AsTwigFunction;

/**
 * Hilfen für die Seite „Stellen“ im neuen Design (#347).
 */
final class StellenseiteExtension
{
    /**
     * `{{ passungsgruppe(score) }}`: Gruppe nach Passung zum Score der aktuellen Bewertung (null = noch nicht bewertet).
     */
    #[AsTwigFunction('passungsgruppe')]
    public function passungsgruppe(?int $score): Passungsgruppe
    {
        return Passungsgruppe::zu($score);
    }

    /**
     * `{{ text|gross_anfang }}`: erster Buchstabe groß, der Rest bleibt („vor Ort“ wird „Vor Ort“), für Beschriftungen
     * wie im Entwurf.
     */
    #[AsTwigFilter('gross_anfang')]
    public function grossAnfang(string $text): string
    {
        return mb_strtoupper(mb_substr($text, 0, 1)).mb_substr($text, 1);
    }
}
