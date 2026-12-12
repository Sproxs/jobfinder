<?php

declare(strict_types=1);

namespace App\Service\Sichtung;

use App\Entity\Stellenansicht;

/**
 * Gehaltskriterium (Konzept § 4.5, Glossar „Gehalt“): Eine Stelle scheitert nur, wenn ein von der Quelle
 * angegebenes Gehalt unter dem Mindestgehalt liegt. Bei einer Spanne zählt der obere Wert, ein
 * hochgerechneter Stundenlohn zählt. Ein unbekanntes Gehalt lässt durch (ADR 0002), ebenso eine Spanne
 * ohne Obergrenze („ab …“).
 */
final class Gehaltsregel
{
    /**
     * Der Filtergrund, an dem die Stelle scheitert; null = bestanden.
     *
     * @param int|null $mindestgehalt Jahresbrutto in Euro; null = keins
     */
    public function grund(?int $mindestgehalt, Stellenansicht $stelle): ?string
    {
        $obererWert = $stelle->getGehaltMax();
        if (null === $mindestgehalt || null === $obererWert || $obererWert >= $mindestgehalt) {
            return null;
        }

        return \sprintf(
            'Gehalt %s €%s unter Minimum %s €',
            $this->gehalt($stelle->getGehaltMin(), $obererWert),
            $stelle->istGehaltHochgerechnet() ? ' (hochgerechnet)' : '',
            self::euro($mindestgehalt),
        );
    }

    private function gehalt(?int $min, int $max): string
    {
        return match (true) {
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
