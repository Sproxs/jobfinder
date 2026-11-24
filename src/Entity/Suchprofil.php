<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\SuchprofilRepository;
use App\Service\Suchprofil\SuchprofilAngaben;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Ein benanntes Bündel harter Kriterien eines Jobsuchenden. Ein unbekanntes Kriterium
 * schließt beim Sichten nie aus; den Score beeinflusst das Suchprofil nicht.
 */
#[ORM\Entity(repositoryClass: SuchprofilRepository::class)]
#[ORM\Index(name: 'idx_suchprofil_jobsuchender', columns: ['jobsuchender_id'])]
class Suchprofil
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Jobsuchender $jobsuchender;

    #[ORM\Column(length: 255)]
    private string $name = '';

    #[ORM\Column]
    private bool $aktiv = true;

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $keywords = [];

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $ausschlussKeywords = [];

    /** Ort, wie der Jobsuchende ihn eingegeben hat; null nur bei „nur remote“. */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $ortLabel = null;

    /** Koordinaten des Orts; ohne sie ist die Entfernung unbekannt. */
    #[ORM\Column(nullable: true)]
    private ?float $ortLat = null;

    #[ORM\Column(nullable: true)]
    private ?float $ortLon = null;

    /** Gesetzt genau dann, wenn ein Ort gesetzt ist. */
    #[ORM\Column(nullable: true)]
    private ?int $umkreisKm = null;

    #[ORM\Column(length: 20, enumType: RemoteModus::class)]
    private RemoteModus $remoteModus = RemoteModus::Egal;

    /** Jahresbrutto in Euro, auf Vollzeit gerechnet; null = kein Mindestgehalt. */
    #[ORM\Column(nullable: true)]
    private ?int $mindestgehalt = null;

    #[ORM\Column]
    private bool $vermittlerAusschliessen = false;

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $ausgeschlosseneFirmen = [];

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $ausgeschlosseneBranchen = [];

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $geaendertAm;

    public function __construct(Jobsuchender $jobsuchender, \DateTimeImmutable $am)
    {
        $this->jobsuchender = $jobsuchender;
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

    public function getName(): string
    {
        return $this->name;
    }

    public function istAktiv(): bool
    {
        return $this->aktiv;
    }

    /**
     * @return list<string>
     */
    public function getKeywords(): array
    {
        return $this->keywords;
    }

    /**
     * @return list<string>
     */
    public function getAusschlussKeywords(): array
    {
        return $this->ausschlussKeywords;
    }

    public function getOrtLabel(): ?string
    {
        return $this->ortLabel;
    }

    public function getOrtLat(): ?float
    {
        return $this->ortLat;
    }

    public function getOrtLon(): ?float
    {
        return $this->ortLon;
    }

    public function istOrtBekannt(): bool
    {
        return null !== $this->ortLat && null !== $this->ortLon;
    }

    public function getUmkreisKm(): ?int
    {
        return $this->umkreisKm;
    }

    public function getRemoteModus(): RemoteModus
    {
        return $this->remoteModus;
    }

    public function getMindestgehalt(): ?int
    {
        return $this->mindestgehalt;
    }

    public function istVermittlerAusschliessen(): bool
    {
        return $this->vermittlerAusschliessen;
    }

    /**
     * @return list<string>
     */
    public function getAusgeschlosseneFirmen(): array
    {
        return $this->ausgeschlosseneFirmen;
    }

    /**
     * @return list<string>
     */
    public function getAusgeschlosseneBranchen(): array
    {
        return $this->ausgeschlosseneBranchen;
    }

    public function getGeaendertAm(): \DateTimeImmutable
    {
        return $this->geaendertAm;
    }

    /**
     * Übernimmt gültige Angaben. Ohne Ort gibt es weder Koordinaten noch Umkreis.
     */
    public function aendern(SuchprofilAngaben $angaben, ?float $ortLat, ?float $ortLon, \DateTimeImmutable $am): void
    {
        $ortLabel = $angaben->ortLabel();

        $this->name = trim((string) $angaben->name);
        $this->aktiv = $angaben->aktiv;
        $this->keywords = $angaben->keywords;
        $this->ausschlussKeywords = $angaben->ausschlussKeywords;
        $this->ortLabel = $ortLabel;
        $this->ortLat = null === $ortLabel ? null : $ortLat;
        $this->ortLon = null === $ortLabel ? null : $ortLon;
        $this->umkreisKm = null === $ortLabel ? null : $angaben->umkreisKm;
        $this->remoteModus = $angaben->remoteModus;
        $this->mindestgehalt = $angaben->mindestgehalt;
        $this->vermittlerAusschliessen = $angaben->vermittlerAusschliessen;
        $this->ausgeschlosseneFirmen = $angaben->ausgeschlosseneFirmen;
        $this->ausgeschlosseneBranchen = $angaben->ausgeschlosseneBranchen;
        $this->geaendertAm = $am;
    }

    public function aktivSetzen(bool $aktiv, \DateTimeImmutable $am): void
    {
        $this->aktiv = $aktiv;
        $this->geaendertAm = $am;
    }
}
