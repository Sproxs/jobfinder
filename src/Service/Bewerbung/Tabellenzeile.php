<?php

declare(strict_types=1);

namespace App\Service\Bewerbung;

use App\Entity\Sichtung;
use App\Entity\Stellenansicht;
use App\Service\Ansprechpartner\Ansprechpartnereintrag;

/**
 * Eine Zeile der Tabelle der Bewerbungen (#329): der Treffer, die Stelle, wie der Jobsuchende sie sieht, „Beworben am“
 * (F2), seine Ansprechpartner in der Reihenfolge des Anlegens (nicht entschlüsselbare ohne Angaben), ob Funkstille
 * besteht und ob die Bewerbung abgeschlossen ist (Verworfen, Absage).
 */
final readonly class Tabellenzeile
{
    /**
     * @param list<Ansprechpartnereintrag> $ansprechpartner
     */
    public function __construct(
        public Sichtung $sichtung,
        public Stellenansicht $stelle,
        public ?\DateTimeImmutable $beworbenAm,
        public array $ansprechpartner,
        public bool $funkstille,
        public bool $abgeschlossen,
    ) {
    }

    /**
     * Der erste Ansprechpartner; null ohne Ansprechpartner.
     */
    public function ersterAnsprechpartner(): ?Ansprechpartnereintrag
    {
        return $this->ansprechpartner[0] ?? null;
    }

    /**
     * Wie viele Ansprechpartner es außer dem ersten gibt („+1“, F6).
     */
    public function weitereAnsprechpartner(): int
    {
        return max(0, \count($this->ansprechpartner) - 1);
    }

    /**
     * Text, in dem das Suchfeld sucht: Firma, Tätigkeit und die Namen aller lesbaren Ansprechpartner, klein
     * geschrieben (F5, im Browser).
     */
    public function suchtext(): string
    {
        $teile = [$this->stelle->getFirma(), $this->stelle->getTitel()];
        foreach ($this->ansprechpartner as $person) {
            if (null !== $person->name) {
                $teile[] = $person->name;
            }
        }

        return mb_strtolower(implode(' ', $teile));
    }
}
