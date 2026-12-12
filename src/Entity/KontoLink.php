<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\KontoLinkRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Link aus einer Mail an einen Jobsuchenden (Konzept § 5, ADR 0007). Gespeichert ist nur der Hash des Tokens;
 * das Token selbst steht nur in der Mail und entsteht erst, wenn der Worker sie erzeugt. Ein Link ist einmal einlösbar und nur bis `gueltigBis`.
 *
 * Der Bestätigungslink trägt zusätzlich das Passwort der Registrierung als Hash: Es gilt erst mit dem Klick (B3).
 */
#[ORM\Entity(repositoryClass: KontoLinkRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_konto_link_token_hash', columns: ['token_hash'])]
#[ORM\Index(name: 'idx_konto_link_jobsuchender_zweck', columns: ['jobsuchender_id', 'zweck'])]
class KontoLink
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Jobsuchender $jobsuchender;

    #[ORM\Column(length: 30, enumType: KontoLinkZweck::class)]
    private KontoLinkZweck $zweck;

    /** SHA-256 des Tokens als Hex */
    #[ORM\Column(length: 64)]
    private string $tokenHash;

    /** Nur beim Bestätigungslink: Hash des Passworts der Registrierung; nach dem Einlösen geleert */
    #[ORM\Column(nullable: true)]
    private ?string $passwortHash;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $erstelltAm;

    /** Ab diesem Zeitpunkt gilt der Link nicht mehr. */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $gueltigBis;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $eingeloestAm = null;

    public function __construct(
        Jobsuchender $jobsuchender,
        KontoLinkZweck $zweck,
        string $tokenHash,
        \DateTimeImmutable $erstelltAm,
        \DateTimeImmutable $gueltigBis,
        ?string $passwortHash = null,
    ) {
        $this->jobsuchender = $jobsuchender;
        $this->zweck = $zweck;
        $this->tokenHash = $tokenHash;
        $this->erstelltAm = $erstelltAm;
        $this->gueltigBis = $gueltigBis;
        $this->passwortHash = $passwortHash;
    }

    /**
     * Hash, unter dem ein Token gespeichert und gesucht wird. Das Token hat 256 zufällige Bit, deshalb reicht ein
     * schneller Hash ohne Salt.
     */
    public static function hashFuer(string $token): string
    {
        return hash('sha256', $token);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getJobsuchender(): Jobsuchender
    {
        return $this->jobsuchender;
    }

    public function getZweck(): KontoLinkZweck
    {
        return $this->zweck;
    }

    public function getTokenHash(): string
    {
        return $this->tokenHash;
    }

    public function getPasswortHash(): ?string
    {
        return $this->passwortHash;
    }

    public function getErstelltAm(): \DateTimeImmutable
    {
        return $this->erstelltAm;
    }

    public function getGueltigBis(): \DateTimeImmutable
    {
        return $this->gueltigBis;
    }

    public function getEingeloestAm(): ?\DateTimeImmutable
    {
        return $this->eingeloestAm;
    }

    /**
     * Ersetzt das Token des Links: Ab jetzt löst ihn nur noch das neue Token ein. Der Worker ruft das auf, wenn er
     * die Mail mit dem Link erzeugt.
     */
    public function tokenErsetzen(string $tokenHash): void
    {
        $this->tokenHash = $tokenHash;
    }

    /**
     * Gültig ist ein Link, der noch nicht eingelöst und noch nicht abgelaufen ist.
     */
    public function istGueltig(\DateTimeImmutable $jetzt): bool
    {
        return null === $this->eingeloestAm && $jetzt < $this->gueltigBis;
    }

    /**
     * Löst den Link ein; danach gilt er nicht mehr. Der Hash des Passworts wird nicht länger gebraucht.
     */
    public function einloesen(\DateTimeImmutable $am): void
    {
        if (!$this->istGueltig($am)) {
            throw new \LogicException('Der Link ist nicht mehr gültig.');
        }
        $this->eingeloestAm = $am;
        $this->passwortHash = null;
    }
}
