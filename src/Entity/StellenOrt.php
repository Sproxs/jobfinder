<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Ein Ort, an dem eine Stelle ausgeschrieben ist (Konzept § 5). Ohne Koordinaten ist die
 * Entfernung zu diesem Ort unbekannt. Entsteht über Stelle::ortHinzufuegen().
 *
 * Ein Ort aus einer privaten Anzeige (manuell oder aus einer Mail) gilt nur für ihren Jobsuchenden (Konzept § 4.4,
 * ADR 0007); er hängt deshalb an dieser Anzeige. Welche Orte ein Jobsuchender sieht, berechnet Stelle::fuer().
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
        /** Die manuelle Anzeige, aus der der Ort stammt; null = aus Anzeigen anderer Quellen, gilt für alle */
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
        private ?Anzeige $anzeige = null,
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

    public function getAnzeige(): ?Anzeige
    {
        return $this->anzeige;
    }

    /**
     * Ob der Jobsuchende den Ort sehen darf: jeden Ort aus Anzeigen anderer Quellen, einen aus einer manuellen
     * Anzeige nur, wenn sie ihm gehört.
     */
    public function darfSehen(Jobsuchender $jobsuchender): bool
    {
        return null === $this->anzeige || $this->anzeige->gehoert($jobsuchender);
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

    /**
     * Koordinaten nachträglich ergänzen (Nachholen, #245): Bekommt ein Ort einer Stelle Koordinaten, zählt das als
     * Änderung der Stelle (Ort ergänzt, Konzept § 3), die Stelle wird neu gesichtet.
     */
    public function koordinatenErgaenzen(float $lat, float $lon): void
    {
        $this->lat = $lat;
        $this->lon = $lon;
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
