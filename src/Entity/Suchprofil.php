<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\SuchprofilRepository;
use App\Service\Suchprofil\SuchprofilAngaben;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Ein benanntes Bündel harter Kriterien eines Jobsuchenden. Einen eigenen Ort hat es nicht: Der Umkreis
 * gilt um den Wohnort aus dem Kandidatenprofil (Konzept § 4.2). Den Score beeinflusst das Suchprofil nicht.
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

    /**
     * Ob Treffer dieses Suchprofils in die Tagesmail kommen (Konzept § 4.8, #268). Ein Treffer kommt hinein, wenn er
     * mindestens ein aktives Suchprofil mit Häkchen besteht. Sichten, Trefferliste und Bewertung hängen nicht davon ab.
     */
    #[ORM\Column(options: ['default' => true])]
    private bool $inTagesmail = true;

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $keywords = [];

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $ausschlussKeywords = [];

    /** Umkreis um den Wohnort des Jobsuchenden; null genau bei „nur remote“. */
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

    public function istInTagesmail(): bool
    {
        return $this->inTagesmail;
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
     * Übernimmt gültige Angaben. Bei „nur remote“ gibt es keinen Umkreis.
     */
    public function aendern(SuchprofilAngaben $angaben, \DateTimeImmutable $am): void
    {
        $this->name = trim((string) $angaben->name);
        $this->aktiv = $angaben->aktiv;
        $this->inTagesmail = $angaben->inTagesmail;
        $this->keywords = $angaben->keywords;
        $this->ausschlussKeywords = $angaben->ausschlussKeywords;
        $this->umkreisKm = $angaben->umkreisZumSpeichern();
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
