<?php

declare(strict_types=1);

namespace App\Twig;

use App\Entity\Stelle;
use App\Entity\Stellenansicht;
use App\Service\Bewertung\AngabenAusText;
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
        'manuell' => 'manuell',
        'linkedin' => 'LinkedIn',
        'stepstone' => 'StepStone',
        'indeed' => 'Indeed',
    ];

    /**
     * `{{ stelle|gehalt }}`: das von der Quelle angegebene Gehalt (Jahresbrutto), z. B. „50.000–60.000 €“,
     * ein hochgerechneter Stundenlohn mit „(hochgerechnet)“; unbekannt „–“.
     */
    #[AsTwigFilter('gehalt')]
    public function gehalt(Stelle|Stellenansicht $stelle): string
    {
        $betrag = self::betrag($stelle->getGehaltMin(), $stelle->getGehaltMax());

        if (null === $betrag) {
            return '–';
        }

        return $betrag.' €'.($stelle->istGehaltHochgerechnet() ? ' (hochgerechnet)' : '');
    }

    /**
     * `{{ bewertung.ausText|gehalt_aus_text }}`: das Gehalt, das eine Bewertung aus dem Anzeigentext gelesen hat,
     * gekennzeichnet, z. B. „55.000–65.000 € (aus Text)“; ohne Angabe null. Nur zur Anzeige (Konzept § 4.6).
     */
    #[AsTwigFilter('gehalt_aus_text')]
    public function gehaltAusText(AngabenAusText $angaben): ?string
    {
        $betrag = self::betrag($angaben->gehaltMin, $angaben->gehaltMax);

        return null === $betrag ? null : $betrag.' € (aus Text)';
    }

    /**
     * `{{ anzeige.quelle|quelle }}`, z. B. „BA“.
     */
    #[AsTwigFilter('quelle')]
    public function quelle(string $quelle): string
    {
        return self::QUELLEN[$quelle] ?? $quelle;
    }

    private static function betrag(?int $min, ?int $max): ?string
    {
        return match (true) {
            null === $min && null === $max => null,
            null === $max => 'ab '.self::euro((int) $min),
            null === $min => 'bis '.self::euro($max),
            $min === $max => self::euro($max),
            default => self::euro($min).'–'.self::euro($max),
        };
    }

    private static function euro(int $betrag): string
    {
        return number_format($betrag, 0, ',', '.');
    }
}
