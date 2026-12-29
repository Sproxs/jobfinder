<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

/**
 * Der einzige Abruf der verlinkten Originalanzeige der Firma zu einer Anzeige (#300, Konzept § 4.12, § 5): welcher Link,
 * wann, mit welchem Ergebnis und welche Adressen darin stehen.
 */
final readonly class Originalanzeige
{
    /**
     * @param Adressergebnis $adressen Adressen der Originalanzeige (Fundort Originalanzeige) samt Bewerbungslink; leer,
     *                                 wenn sie nicht gelesen wurde
     */
    public function __construct(
        public string $link,
        public \DateTimeImmutable $abgerufenAm,
        public Abrufergebnis $ergebnis,
        public Adressergebnis $adressen,
    ) {
    }
}
