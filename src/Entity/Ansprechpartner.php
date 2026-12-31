<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\AnsprechpartnerRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Eine Person auf Seiten der Firma zu einem Treffer (Glossar „Ansprechpartner“, Konzept § 4.11, #213), mit Name und
 * optional Rolle, E-Mail und Telefon.
 *
 * Daten Dritter: Alle vier Angaben stehen nur verschlüsselt in der Tabelle (Verfahren und Server-Schlüssel wie die
 * Dokumente); ver- und entschlüsselt wird in der Ansprechpartnerverwaltung, nicht hier. Die Entität hält deshalb nur
 * die gespeicherten Werte. Mit der Sichtung verschwinden ihre Ansprechpartner (ON DELETE CASCADE), mit dem Konto also
 * auch.
 */
#[ORM\Entity(repositoryClass: AnsprechpartnerRepository::class)]
#[ORM\Index(name: 'idx_ansprechpartner_sichtung', columns: ['sichtung_id'])]
class Ansprechpartner
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Sichtung $sichtung;

    /** Verschlüsselt */
    #[ORM\Column(type: Types::TEXT)]
    private string $name;

    /** Verschlüsselt, null = keine Angabe */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $rolle;

    /** Verschlüsselt, null = keine Angabe */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $email;

    /** Verschlüsselt, null = keine Angabe */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $telefon;

    #[ORM\Column]
    private \DateTimeImmutable $erstelltAm;

    /**
     * Die KI hat ihn aus dem Anzeigentext übernommen (#331, Konzept § 4.11); bleibt auch nach dem Bearbeiten, denn er
     * stammt von dort.
     */
    #[ORM\Column(options: ['default' => false])]
    private bool $ausAnzeige = false;

    /**
     * Alle Angaben verschlüsselt; null = keine Angabe.
     */
    public function __construct(Sichtung $sichtung, string $name, ?string $rolle, ?string $email, ?string $telefon, \DateTimeImmutable $erstelltAm, bool $ausAnzeige = false)
    {
        $this->ausAnzeige = $ausAnzeige;
        $this->sichtung = $sichtung;
        $this->erstelltAm = $erstelltAm;
        $this->name = $name;
        $this->rolle = $rolle;
        $this->email = $email;
        $this->telefon = $telefon;
    }

    /**
     * Ersetzt alle Angaben durch neue, verschlüsselte; null = keine Angabe.
     */
    public function aendern(string $name, ?string $rolle, ?string $email, ?string $telefon): void
    {
        $this->name = $name;
        $this->rolle = $rolle;
        $this->email = $email;
        $this->telefon = $telefon;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getSichtung(): Sichtung
    {
        return $this->sichtung;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getRolle(): ?string
    {
        return $this->rolle;
    }

    public function getEmail(): ?string
    {
        return $this->email;
    }

    public function getTelefon(): ?string
    {
        return $this->telefon;
    }

    public function getErstelltAm(): \DateTimeImmutable
    {
        return $this->erstelltAm;
    }

    public function istAusAnzeige(): bool
    {
        return $this->ausAnzeige;
    }
}
