<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Ein Ort, an dem eine Stelle ausgeschrieben ist (Konzept § 5). Ohne Koordinaten ist die
 * Entfernung zu diesem Ort unbekannt. Entsteht über Stelle::ortHinzufuegen().
 */
#[ORM\Entity]
class StellenOrt
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne(inversedBy: 'orte')]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Stelle $stelle,
        /** Ort, wie die Quelle ihn liefert, z. B. „München“ */
        #[ORM\Column(length: 255)]
        private string $label,
        #[ORM\Column(length: 10, nullable: true)]
        private ?string $plz,
        #[ORM\Column(nullable: true)]
        private ?float $lat,
        #[ORM\Column(nullable: true)]
        private ?float $lon,
    ) {
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getStelle(): Stelle
    {
        return $this->stelle;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function getPlz(): ?string
    {
        return $this->plz;
    }

    public function getLat(): ?float
    {
        return $this->lat;
    }

    public function getLon(): ?float
    {
        return $this->lon;
    }

    public function hatKoordinaten(): bool
    {
        return null !== $this->lat && null !== $this->lon;
    }

    /**
     * Gleicher Ort: gleiches Label (ohne Groß/Kleinschreibung und überzähligen Leerraum) und
     * gleiche PLZ; fehlt die PLZ auf einer Seite, entscheidet das Label allein.
     */
    public function istGleicherOrt(string $label, ?string $plz): bool
    {
        if (self::labelVergleichen($this->label) !== self::labelVergleichen($label)) {
            return false;
        }

        return null === $this->plz || null === $plz || trim($this->plz) === trim($plz);
    }

    private static function labelVergleichen(string $label): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $label)));
    }
}
