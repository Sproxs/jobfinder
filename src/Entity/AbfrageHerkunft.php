<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\AbfrageHerkunftRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Eine Abfrage stammt (auch) aus Suchprofilen dieses Jobsuchenden (Konzept § 4.1, § 5; #182). Jeder BA-Lauf merkt
 * sich das für seine Abfragen. Danach richtet sich bei der endgültigen Löschung eines Kontos, welche Einträge in
 * `QuellenLauf` und `AbfrageAnzeige` nur aus seinen Suchprofilen stammen, auch aus früheren, inzwischen geänderten
 * oder gelöschten. Verschwindet mit dem Jobsuchenden (ON DELETE CASCADE).
 *
 * Geschrieben wird über AbfrageHerkunftRepository::merken() (ein Upsert pro Lauf), nicht über den EntityManager.
 */
#[ORM\Entity(repositoryClass: AbfrageHerkunftRepository::class, readOnly: true)]
#[ORM\UniqueConstraint(name: 'uniq_abfrage_herkunft', columns: ['jobsuchender_id', 'quelle', 'abfrage_schluessel'])]
class AbfrageHerkunft
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Jobsuchender $jobsuchender;

    public function __construct(
        Jobsuchender $jobsuchender,
        /** Kennung der Quelle wie in QuellenLauf, z. B. `ba` */
        #[ORM\Column(length: 50)]
        private string $quelle,
        /** Technischer Schlüssel der Abfrage wie in QuellenLauf (z. B. BaAbfrage::schluessel()) */
        #[ORM\Column(type: Types::TEXT)]
        private string $abfrageSchluessel,
    ) {
        $this->jobsuchender = $jobsuchender;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getJobsuchender(): Jobsuchender
    {
        return $this->jobsuchender;
    }

    public function getQuelle(): string
    {
        return $this->quelle;
    }

    public function getAbfrageSchluessel(): string
    {
        return $this->abfrageSchluessel;
    }
}
