<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\JobsuchenderRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Ein angemeldeter Nutzer des Jobfinders. Weitere Felder aus dem Datenmodell
 * (Wohnort, Tagesmail, Funkstille) kommen mit den Tickets, die sie brauchen.
 */
#[ORM\Entity(repositoryClass: JobsuchenderRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_jobsuchender_email', columns: ['email'])]
class Jobsuchender implements UserInterface, PasswordAuthenticatedUserInterface
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 180)]
    private string $email;

    /** Passwort-Hash, nie der Klartext. */
    #[ORM\Column]
    private string $passwort = '';

    #[ORM\Column(options: ['default' => false])]
    private bool $istAdmin = false;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $registriertAm;

    public function __construct(string $email, \DateTimeImmutable $registriertAm)
    {
        $this->email = self::normalisiereEmail($email);
        $this->registriertAm = $registriertAm;
    }

    /**
     * E-Mail-Adressen werden ohne Leerraum und klein gespeichert und verglichen.
     */
    public static function normalisiereEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function getPassword(): string
    {
        return $this->passwort;
    }

    public function setPasswort(string $hash): void
    {
        $this->passwort = $hash;
    }

    public function istAdmin(): bool
    {
        return $this->istAdmin;
    }

    public function setIstAdmin(bool $istAdmin): void
    {
        $this->istAdmin = $istAdmin;
    }

    public function getRegistriertAm(): \DateTimeImmutable
    {
        return $this->registriertAm;
    }

    /**
     * @return non-empty-string
     */
    public function getUserIdentifier(): string
    {
        if ('' === $this->email) {
            throw new \LogicException('Ein Jobsuchender braucht eine E-Mail-Adresse.');
        }

        return $this->email;
    }

    /**
     * @return list<string>
     */
    public function getRoles(): array
    {
        return $this->istAdmin ? ['ROLE_USER', 'ROLE_ADMIN'] : ['ROLE_USER'];
    }

    /**
     * Im Session-Speicher steht nur ein Hash des Passwort-Hashes (Empfehlung von Symfony 7.3+).
     *
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        /** @var array<string, mixed> $daten */
        $daten = (array) $this;
        $daten["\0".self::class."\0passwort"] = hash('crc32c', $this->passwort);

        return $daten;
    }

    #[\Deprecated]
    public function eraseCredentials(): void
    {
    }
}
