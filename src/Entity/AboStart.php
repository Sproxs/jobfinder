<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\AboStartRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Start-Adresse und Start-Token der geplanten Aufgabe im Claude-Abo des Jobsuchenden (Glossar „Start-Token“, Konzept
 * § 4.12, #322). Damit startet der Jobfinder die Aufgabe selbst, sobald ein KI-Schritt auf das Abo wartet, statt auf
 * ihren nächsten stündlichen Lauf zu warten. Das Token kann nur diese eine Aufgabe starten und nichts lesen; es steht
 * nur verschlüsselt hier (wie der API-Key, ADR 0006 K1), wird nie wieder angezeigt und kommt in kein Log. Je Konto
 * höchstens einer; Löschen entfernt die Zeile, mit dem Konto verschwindet sie ebenso (ON DELETE CASCADE).
 *
 * Dazu der technische Stand des Startens: wann zuletzt gestartet wurde, eine Pause nach HTTP 429 und ob Anthropic das
 * Token abgelehnt hat (401, 403, 404); dann ist das Starten abgeschaltet, bis ein neues Token hinterlegt wird.
 */
#[ORM\Entity(repositoryClass: AboStartRepository::class)]
class AboStart
{
    /** Nur Adressen dieser Form werden angenommen (API-Trigger einer geplanten Aufgabe bei Anthropic) */
    public const string ADRESSMUSTER = '~^https://api\.anthropic\.com/v1/claude_code/routines/[A-Za-z0-9_-]{1,100}/fire$~';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\OneToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Jobsuchender $jobsuchender;

    #[ORM\Column(length: 200)]
    private string $startAdresse;

    /** base64(Nonce ‖ Geheimtext), verschlüsselt mit LLM_KEY_SCHLUESSEL (ApiKeyVerschluesselung) */
    #[ORM\Column(type: Types::TEXT)]
    private string $startTokenVerschluesselt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $hinterlegtAm;

    /** Wann der Jobfinder die Aufgabe zuletzt zu starten versucht hat; null = seit dem Hinterlegen noch nie */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $letzterStartAm = null;

    /** Frühester nächster Start nach HTTP 429 (Retry-After) oder einem vorübergehenden Fehler; null = keine Pause */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $pauseBis = null;

    /** Wann Anthropic das Token abgelehnt hat; null = Starten aktiv */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $abgeschaltetAm = null;

    /** HTTP-Status der Ablehnung (401, 403 oder 404) */
    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $abgeschaltetStatus = null;

    public function __construct(Jobsuchender $jobsuchender, string $startAdresse, string $startTokenVerschluesselt, \DateTimeImmutable $am)
    {
        $this->jobsuchender = $jobsuchender;
        $this->startAdresse = $startAdresse;
        $this->startTokenVerschluesselt = $startTokenVerschluesselt;
        $this->hinterlegtAm = $am;
    }

    public static function istGueltigeAdresse(string $adresse): bool
    {
        return 1 === preg_match(self::ADRESSMUSTER, $adresse);
    }

    /**
     * Neue Adresse und neues Token: Der Stand des Startens beginnt von vorn, auch ein abgeschaltetes Starten ist wieder an.
     */
    public function ersetzen(string $startAdresse, string $startTokenVerschluesselt, \DateTimeImmutable $am): void
    {
        $this->startAdresse = $startAdresse;
        $this->startTokenVerschluesselt = $startTokenVerschluesselt;
        $this->hinterlegtAm = $am;
        $this->letzterStartAm = null;
        $this->pauseBis = null;
        $this->abgeschaltetAm = null;
        $this->abgeschaltetStatus = null;
    }

    public function gestartet(\DateTimeImmutable $am): void
    {
        $this->letzterStartAm = $am;
        $this->pauseBis = null;
    }

    public function pausieren(\DateTimeImmutable $bis): void
    {
        $this->pauseBis = $bis;
    }

    public function abschalten(int $status, \DateTimeImmutable $am): void
    {
        $this->abgeschaltetAm = $am;
        $this->abgeschaltetStatus = $status;
    }

    public function istAbgeschaltet(): bool
    {
        return null !== $this->abgeschaltetAm;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getJobsuchender(): Jobsuchender
    {
        return $this->jobsuchender;
    }

    public function getStartAdresse(): string
    {
        return $this->startAdresse;
    }

    public function getStartTokenVerschluesselt(): string
    {
        return $this->startTokenVerschluesselt;
    }

    public function getHinterlegtAm(): \DateTimeImmutable
    {
        return $this->hinterlegtAm;
    }

    public function getLetzterStartAm(): ?\DateTimeImmutable
    {
        return $this->letzterStartAm;
    }

    public function getPauseBis(): ?\DateTimeImmutable
    {
        return $this->pauseBis;
    }

    public function getAbgeschaltetAm(): ?\DateTimeImmutable
    {
        return $this->abgeschaltetAm;
    }

    public function getAbgeschaltetStatus(): ?int
    {
        return $this->abgeschaltetStatus;
    }
}
