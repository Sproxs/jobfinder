<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\DokumentRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Eine Datei, die der Jobsuchende im Jobfinder ablegt (Glossar „Dokument“, Konzept § 4.11, #211): PDF, JPG oder PNG,
 * höchstens 10 MB je Datei und 50 MB je Konto.
 *
 * Inhalt, Name und Dateiname stehen nur verschlüsselt in der Tabelle (gleiches Verfahren und gleicher Server-Schlüssel
 * wie der Lebenslauf); ver- und entschlüsselt wird in der Dokumentenablage, nicht hier. Die Entität hält deshalb nur
 * die gespeicherten Werte. Mit dem Jobsuchenden verschwinden seine Dokumente (ON DELETE CASCADE).
 *
 * Ohne Sichtung ist es ein allgemeines Dokument (Seite „Unterlagen“), mit Sichtung ein Dokument dieser Bewerbung, etwa
 * das fertige Anschreiben (#217); es verschwindet mit der Sichtung (ON DELETE CASCADE).
 */
#[ORM\Entity(repositoryClass: DokumentRepository::class)]
#[ORM\Index(name: 'idx_dokument_jobsuchender', columns: ['jobsuchender_id'])]
#[ORM\Index(name: 'idx_dokument_sichtung', columns: ['sichtung_id'])]
class Dokument
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Jobsuchender $jobsuchender;

    /** null = allgemeines Dokument */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?Sichtung $sichtung;

    public function __construct(
        Jobsuchender $jobsuchender,
        #[ORM\Column(length: 20, enumType: DokumentArt::class)]
        private DokumentArt $art,
        /** Name (auf der Seite „Titel“), verschlüsselt */
        #[ORM\Column(type: Types::TEXT)]
        private string $name,
        /** Dateiname beim Hochladen, verschlüsselt */
        #[ORM\Column(type: Types::TEXT)]
        private string $dateiname,
        /** application/pdf, image/jpeg oder image/png, erkannt am Inhalt */
        #[ORM\Column(length: 30)]
        private string $mimeTyp,
        /** Größe in Byte vor der Verschlüsselung; zählt für die Grenzen je Datei und Konto */
        #[ORM\Column]
        private int $groesse,
        /** Nonce ‖ Geheimtext (sodium secretbox), roh */
        #[ORM\Column(type: Types::BLOB)]
        private mixed $inhalt,
        /** In jeder Bewerbungsmappe vorausgewählt */
        #[ORM\Column]
        private bool $standard,
        #[ORM\Column]
        private \DateTimeImmutable $hochgeladenAm,
        ?Sichtung $sichtung = null,
    ) {
        $this->jobsuchender = $jobsuchender;
        $this->sichtung = $sichtung;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getJobsuchender(): Jobsuchender
    {
        return $this->jobsuchender;
    }

    public function getSichtung(): ?Sichtung
    {
        return $this->sichtung;
    }

    public function getArt(): DokumentArt
    {
        return $this->art;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getDateiname(): string
    {
        return $this->dateiname;
    }

    public function getMimeTyp(): string
    {
        return $this->mimeTyp;
    }

    public function getGroesse(): int
    {
        return $this->groesse;
    }

    /**
     * Der gespeicherte, verschlüsselte Inhalt.
     */
    public function getInhalt(): string
    {
        $inhalt = $this->inhalt;
        if (\is_resource($inhalt)) {
            rewind($inhalt);
            $inhalt = stream_get_contents($inhalt);
        }
        if (!\is_string($inhalt)) {
            throw new \LogicException('Der Inhalt eines Dokuments lässt sich nicht lesen.');
        }

        return $inhalt;
    }

    public function istStandard(): bool
    {
        return $this->standard;
    }

    public function getHochgeladenAm(): \DateTimeImmutable
    {
        return $this->hochgeladenAm;
    }
}
