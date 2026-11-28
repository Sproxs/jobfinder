<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Ein Wechsel des Bewerbungsstands einer Sichtung (Konzept § 4.5, § 5). Der erste Eintrag eines Treffers
 * hat kein „von“ und führt nach „Neu“. Entsteht nur über Sichtung.
 */
#[ORM\Entity]
#[ORM\Index(name: 'idx_stand_verlauf_sichtung', columns: ['sichtung_id'])]
class StandVerlauf
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'verlauf')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Sichtung $sichtung;

    public function __construct(
        Sichtung $sichtung,
        #[ORM\Column(length: 20, nullable: true, enumType: Bewerbungsstand::class)]
        private ?Bewerbungsstand $von,
        #[ORM\Column(length: 20, enumType: Bewerbungsstand::class)]
        private Bewerbungsstand $nach,
        #[ORM\Column]
        private \DateTimeImmutable $am,
    ) {
        $this->sichtung = $sichtung;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getSichtung(): Sichtung
    {
        return $this->sichtung;
    }

    public function getVon(): ?Bewerbungsstand
    {
        return $this->von;
    }

    public function getNach(): Bewerbungsstand
    {
        return $this->nach;
    }

    public function getAm(): \DateTimeImmutable
    {
        return $this->am;
    }
}
