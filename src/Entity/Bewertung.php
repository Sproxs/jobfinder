<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\BewertungRepository;
use App\Service\Bewertung\AngabenAusText;
use App\Service\Bewertung\Bewertungsantwort;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Einschätzung eines Treffers gegen das Kandidatenprofil (Glossar „Bewertung“, Konzept § 4.6, § 5): Score,
 * Begründung, Pro/Contra, Datengrundlage und die Angaben aus dem Anzeigentext, versioniert nach Modell und
 * Prompt-Version.
 *
 * Eine Bewertung wird nie geändert: Neu bewerten legt eine weitere an, frühere bleiben erhalten. Aktuell ist die
 * neueste pro Sichtung (BewertungRepository::aktuelleVon()).
 *
 * @phpstan-import-type Gespeichert from AngabenAusText
 */
#[ORM\Entity(repositoryClass: BewertungRepository::class)]
#[ORM\Index(name: 'idx_bewertung_sichtung_erstellt', columns: ['sichtung_id', 'erstellt_am'])]
class Bewertung
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** Der bewertete Treffer; wird die Sichtung gelöscht, verschwinden ihre Bewertungen mit */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private readonly Sichtung $sichtung;

    /** 0–100 */
    #[ORM\Column(type: Types::SMALLINT)]
    private readonly int $score;

    #[ORM\Column(type: Types::TEXT)]
    private readonly string $begruendung;

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private readonly array $pro;

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private readonly array $contra;

    #[ORM\Column(length: 10, enumType: Datengrundlage::class)]
    private readonly Datengrundlage $datengrundlage;

    /** @var Gespeichert */
    #[ORM\Column(type: Types::JSON)]
    private readonly array $ausText;

    /** Modell laut Antwort des Anbieters, z. B. `claude-haiku-5-5` */
    #[ORM\Column(length: 100)]
    private readonly string $modell;

    /** `prompt_version` aus `prompts/bewertung.md` */
    #[ORM\Column]
    private readonly int $promptVersion;

    #[ORM\Column]
    private readonly \DateTimeImmutable $erstelltAm;

    public function __construct(Sichtung $sichtung, Bewertungsantwort $antwort, string $modell, int $promptVersion, \DateTimeImmutable $erstelltAm)
    {
        $this->sichtung = $sichtung;
        $this->score = $antwort->score;
        $this->begruendung = $antwort->begruendung;
        $this->pro = $antwort->pro;
        $this->contra = $antwort->contra;
        $this->datengrundlage = $antwort->datengrundlage;
        $this->ausText = $antwort->ausText->zumSpeichern();
        $this->modell = $modell;
        $this->promptVersion = $promptVersion;
        // Gespeichert wird die Uhrzeit ohne Zeitzone, deshalb in der Zeitzone von PHP (wie LlmVerbrauch::am).
        $this->erstelltAm = $erstelltAm->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getSichtung(): Sichtung
    {
        return $this->sichtung;
    }

    public function getScore(): int
    {
        return $this->score;
    }

    public function getBegruendung(): string
    {
        return $this->begruendung;
    }

    /**
     * @return list<string>
     */
    public function getPro(): array
    {
        return $this->pro;
    }

    /**
     * @return list<string>
     */
    public function getContra(): array
    {
        return $this->contra;
    }

    public function getDatengrundlage(): Datengrundlage
    {
        return $this->datengrundlage;
    }

    public function getAusText(): AngabenAusText
    {
        return AngabenAusText::ausGespeichert($this->ausText);
    }

    public function getModell(): string
    {
        return $this->modell;
    }

    public function getPromptVersion(): int
    {
        return $this->promptVersion;
    }

    public function getErstelltAm(): \DateTimeImmutable
    {
        return $this->erstelltAm;
    }
}
