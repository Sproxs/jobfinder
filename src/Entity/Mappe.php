<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\MappeRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Ein Download der Bewerbungsmappe eines Treffers (Glossar „Bewerbungsmappe“, Konzept § 4.11, #217): wann, in welchem
 * Format und mit welchen Dokumenten in welcher Reihenfolge. Die Datei selbst wird nicht gespeichert.
 *
 * Je Dokument stehen ID, Art, Name (verschlüsselt wie `Dokument.name`) und die SHA-256-Prüfsumme des Inhalts darin,
 * damit der Eintrag lesbar bleibt, wenn das Dokument später gelöscht wird; die ID wird dann null (Konzept § 5). Mit der Sichtung verschwinden ihre Mappen
 * (ON DELETE CASCADE).
 *
 * @phpstan-type MappenEintrag array{dokument_id: ?int, art: string, name: string, pruefsumme: string}
 */
#[ORM\Entity(repositoryClass: MappeRepository::class)]
#[ORM\Index(name: 'idx_mappe_sichtung', columns: ['sichtung_id'])]
class Mappe
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Sichtung $sichtung;

    /**
     * @param list<MappenEintrag> $dokumente in Mappen-Reihenfolge
     */
    public function __construct(
        Sichtung $sichtung,
        #[ORM\Column(length: 3, enumType: MappeFormat::class)]
        private MappeFormat $format,
        #[ORM\Column(type: Types::JSON)]
        private array $dokumente,
        #[ORM\Column]
        private \DateTimeImmutable $heruntergeladenAm,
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

    public function getFormat(): MappeFormat
    {
        return $this->format;
    }

    /**
     * @return list<MappenEintrag>
     */
    public function getDokumente(): array
    {
        return $this->dokumente;
    }

    public function getHeruntergeladenAm(): \DateTimeImmutable
    {
        return $this->heruntergeladenAm;
    }
}
