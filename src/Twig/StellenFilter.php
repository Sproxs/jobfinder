<?php

declare(strict_types=1);

namespace App\Twig;

use App\Entity\Stelle;
use Twig\Attribute\AsTwigFilter;

/**
 * Anzeige von Angaben einer Stelle in der Oberfläche.
 */
final class StellenFilter
{
    /** Lesbare Namen der Quellen; unbekannte Kennungen erscheinen, wie sie sind. */
    private const array QUELLEN = [
        'ba' => 'BA',
        'arbeitnow' => 'Arbeitnow',
        'adzuna' => 'Adzuna',
        'manuell' => 'manuell',
    ];

    /**
     * `{{ stelle|gehalt }}`: das von der Quelle angegebene Gehalt (Jahresbrutto), z. B. „50.000–60.000 €“,
     * ein hochgerechneter Stundenlohn mit „(hochgerechnet)“; unbekannt „–“.
     */
    #[AsTwigFilter('gehalt')]
    public function gehalt(Stelle $stelle): string
    {
        $min = $stelle->getGehaltMin();
        $max = $stelle->getGehaltMax();

        $betrag = match (true) {
            null === $min && null === $max => null,
            null === $max => 'ab '.self::euro((int) $min),
            null === $min => 'bis '.self::euro($max),
            $min === $max => self::euro($max),
            default => self::euro($min).'–'.self::euro($max),
        };

        if (null === $betrag) {
            return '–';
        }

        return $betrag.' €'.($stelle->istGehaltHochgerechnet() ? ' (hochgerechnet)' : '');
    }

    /**
     * `{{ anzeige.quelle|quelle }}`, z. B. „BA“.
     */
    #[AsTwigFilter('quelle')]
    public function quelle(string $quelle): string
    {
        return self::QUELLEN[$quelle] ?? $quelle;
    }

    private static function euro(int $betrag): string
    {
        return number_format($betrag, 0, ',', '.');
    }
}
