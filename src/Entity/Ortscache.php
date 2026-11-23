<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\OrtscacheRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Dauerhafter Cache für Nominatim-Antworten. Ohne Koordinaten: Nominatim kennt den Ort nicht.
 * Technische Fehler landen nicht hier.
 */
#[ORM\Entity(repositoryClass: OrtscacheRepository::class)]
#[ORM\Table(name: 'ortscache')]
class Ortscache
{
    public function __construct(
        /** Normalisierte Anfrage (getrimmt, Leerraum zusammengefasst, kleingeschrieben) */
        #[ORM\Id]
        #[ORM\Column(type: Types::TEXT)]
        private string $anfrage,
        #[ORM\Column(nullable: true)]
        private ?float $lat,
        #[ORM\Column(nullable: true)]
        private ?float $lon,
        #[ORM\Column]
        private \DateTimeImmutable $abgefragtAm,
    ) {
    }

    public function getAnfrage(): string
    {
        return $this->anfrage;
    }

    public function getLat(): ?float
    {
        return $this->lat;
    }

    public function getLon(): ?float
    {
        return $this->lon;
    }

    public function getAbgefragtAm(): \DateTimeImmutable
    {
        return $this->abgefragtAm;
    }
}
