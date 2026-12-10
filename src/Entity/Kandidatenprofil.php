<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\KandidatenprofilRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Lebenslauf und Prioritäten eines Jobsuchenden, Maßstab für jede Bewertung.
 * Genau eines pro Jobsuchendem; der Wohnort steht am Jobsuchenden.
 */
#[ORM\Entity(repositoryClass: KandidatenprofilRepository::class)]
class Kandidatenprofil
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\OneToOne]
    #[ORM\JoinColumn(nullable: false, unique: true, onDelete: 'CASCADE')]
    private Jobsuchender $jobsuchender;

    #[ORM\Column(type: Types::TEXT)]
    private string $lebenslauf;

    #[ORM\Column(type: Types::TEXT)]
    private string $prioritaeten;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $geaendertAm;

    public function __construct(Jobsuchender $jobsuchender, string $lebenslauf, string $prioritaeten, \DateTimeImmutable $am)
    {
        $this->jobsuchender = $jobsuchender;
        $this->lebenslauf = $lebenslauf;
        $this->prioritaeten = $prioritaeten;
        $this->geaendertAm = $am;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getJobsuchender(): Jobsuchender
    {
        return $this->jobsuchender;
    }

    public function getLebenslauf(): string
    {
        return $this->lebenslauf;
    }

    public function getPrioritaeten(): string
    {
        return $this->prioritaeten;
    }

    public function getGeaendertAm(): \DateTimeImmutable
    {
        return $this->geaendertAm;
    }

    /**
     * „Geändert am“ zählt nur weiter, wenn sich Lebenslauf oder Prioritäten wirklich ändern: Nur dann veralten die
     * Bewertungen (Konzept § 4.6), und nur dann zeigt die Trefferliste den Hinweis darauf.
     */
    public function aendern(string $lebenslauf, string $prioritaeten, \DateTimeImmutable $am): void
    {
        if ($lebenslauf === $this->lebenslauf && $prioritaeten === $this->prioritaeten) {
            return;
        }

        $this->lebenslauf = $lebenslauf;
        $this->prioritaeten = $prioritaeten;
        $this->geaendertAm = $am;
    }
}
