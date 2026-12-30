<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\AboSchluesselRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Zugang der geplanten Aufgabe im Claude-Konto des Jobsuchenden zur Abo-Schnittstelle (Glossar „Abo-Schlüssel“,
 * Konzept § 4.12, ADR 0011 A10, #306). Gespeichert wird nur die SHA-256 des Schlüssels; den Schlüssel selbst sieht der
 * Jobsuchende genau einmal beim Erzeugen. Er erlaubt nur, offene Schreib- und Prüfaufträge seines Kontos abzuholen
 * und ihre Ergebnisse zurückzugeben, nie den Versand. Je Konto gilt höchstens ein Schlüssel; ein neuer widerruft den
 * alten. Mit dem Konto verschwindet er (ON DELETE CASCADE).
 *
 * Zugangsdaten zum Claude-Konto speichert der Jobfinder nie: Der Schlüssel ist einer des Jobfinders, den die geplante
 * Aufgabe mitschickt.
 */
#[ORM\Entity(repositoryClass: AboSchluesselRepository::class)]
class AboSchluessel
{
    /** Kennung am Anfang jedes Schlüssels, damit man ihn erkennt (etwa in einem versehentlich geteilten Text) */
    public const string PRAEFIX = 'jfabo_';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Jobsuchender $jobsuchender;

    /** SHA-256 des Schlüssels, hexadezimal */
    #[ORM\Column(length: 64, unique: true)]
    private string $schluesselHash;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $erstelltAm;

    /** null = gilt noch */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $widerrufenAm = null;

    /** Wann die geplante Aufgabe zuletzt mit diesem Schlüssel da war; null = noch nie */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $zuletztGenutztAm = null;

    public function __construct(Jobsuchender $jobsuchender, string $schluesselHash, \DateTimeImmutable $am)
    {
        $this->jobsuchender = $jobsuchender;
        $this->schluesselHash = $schluesselHash;
        $this->erstelltAm = $am;
    }

    public static function hashFuer(string $schluessel): string
    {
        return hash('sha256', $schluessel);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getJobsuchender(): Jobsuchender
    {
        return $this->jobsuchender;
    }

    public function getSchluesselHash(): string
    {
        return $this->schluesselHash;
    }

    public function getErstelltAm(): \DateTimeImmutable
    {
        return $this->erstelltAm;
    }

    public function getWiderrufenAm(): ?\DateTimeImmutable
    {
        return $this->widerrufenAm;
    }

    public function getZuletztGenutztAm(): ?\DateTimeImmutable
    {
        return $this->zuletztGenutztAm;
    }

    public function istGueltig(): bool
    {
        return null === $this->widerrufenAm;
    }

    public function widerrufen(\DateTimeImmutable $am): void
    {
        $this->widerrufenAm ??= $am;
    }

    public function genutzt(\DateTimeImmutable $am): void
    {
        $this->zuletztGenutztAm = $am;
    }
}
