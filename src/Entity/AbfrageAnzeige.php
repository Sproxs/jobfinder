<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\AbfrageAnzeigeRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Eine Anzeige gehört zu einer Abfrage, weil ein Lauf dieser Abfrage sie gefunden hat (Konzept § 4.3, § 5).
 * Der Voll-Abgleich einer Abfrage lässt nur ihre eigenen Anzeigen verschwinden. Anzeigen, deren Abfragen alle
 * nicht mehr laufen (aus gelöschten, geänderten oder deaktivierten Suchprofilen), verschwinden am Ende eines
 * vollständigen Voll-Abgleichs (BaVollAbgleichAbschluss).
 *
 * Geschrieben wird über AbfrageAnzeigeRepository::merken() (ein Upsert pro Lauf), nicht über den EntityManager.
 */
#[ORM\Entity(repositoryClass: AbfrageAnzeigeRepository::class, readOnly: true)]
#[ORM\UniqueConstraint(name: 'uniq_abfrage_anzeige', columns: ['abfrage_schluessel', 'anzeige_id'])]
class AbfrageAnzeige
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Anzeige $anzeige;

    public function __construct(
        /** Technischer Schlüssel der Abfrage wie in QuellenLauf (z. B. BaAbfrage::schluessel()) */
        #[ORM\Column(type: Types::TEXT)]
        private string $abfrageSchluessel,
        Anzeige $anzeige,
        #[ORM\Column]
        private \DateTimeImmutable $erstmalsGefunden,
        #[ORM\Column]
        private \DateTimeImmutable $zuletztGefunden,
    ) {
        $this->anzeige = $anzeige;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getAbfrageSchluessel(): string
    {
        return $this->abfrageSchluessel;
    }

    public function getAnzeige(): Anzeige
    {
        return $this->anzeige;
    }

    public function getErstmalsGefunden(): \DateTimeImmutable
    {
        return $this->erstmalsGefunden;
    }

    public function getZuletztGefunden(): \DateTimeImmutable
    {
        return $this->zuletztGefunden;
    }
}
