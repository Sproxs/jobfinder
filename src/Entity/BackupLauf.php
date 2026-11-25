<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\BackupLaufRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Protokoll einer Datenbanksicherung (Konzept § 4.9, § 5). Wird erst gespeichert, wenn die
 * Sicherung fertig oder gescheitert ist, damit der Dump selbst keinen halben Lauf enthält.
 */
#[ORM\Entity(repositoryClass: BackupLaufRepository::class)]
#[ORM\Index(name: 'idx_backup_lauf_gestartet', columns: ['gestartet'])]
class BackupLauf
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $beendet = null;

    /** Größe der Datei in Bytes; nur bei Erfolg */
    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    private int|string|null $groesse = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $fehler = null;

    public function __construct(
        #[ORM\Column]
        private \DateTimeImmutable $gestartet,
        /** Dateiname im Backup-Verzeichnis, z. B. `jobfinder-2026-11-29-030000.dump` */
        #[ORM\Column(length: 255)]
        private string $datei,
    ) {
    }

    public function erfolgreichBeenden(\DateTimeImmutable $beendet, int $groesse): void
    {
        $this->beendet = $beendet;
        $this->groesse = $groesse;
        $this->fehler = null;
    }

    public function fehlgeschlagenBeenden(\DateTimeImmutable $beendet, string $fehler): void
    {
        $this->beendet = $beendet;
        $this->groesse = null;
        $this->fehler = '' === trim($fehler) ? 'Unbekannter Fehler' : $fehler;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getGestartet(): \DateTimeImmutable
    {
        return $this->gestartet;
    }

    public function getBeendet(): ?\DateTimeImmutable
    {
        return $this->beendet;
    }

    public function getDatei(): string
    {
        return $this->datei;
    }

    public function getGroesse(): ?int
    {
        return null === $this->groesse ? null : (int) $this->groesse;
    }

    public function getFehler(): ?string
    {
        return $this->fehler;
    }

    public function istErfolgreich(): bool
    {
        return null !== $this->beendet && null === $this->fehler;
    }
}
