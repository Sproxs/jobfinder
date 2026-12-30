<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\PostfachRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Das eigene Postfach eines Jobsuchenden für den Versand automatischer Bewerbungen (Konzept § 4.12, #301): Adresse,
 * App-Passwort, Server und Port. Angemeldet wird mit der Adresse als Benutzername.
 *
 * Das App-Passwort steht nur verschlüsselt in der Tabelle (wie der API-Key, ADR 0006); ver- und entschlüsselt wird in
 * der Postfachhinterlegung, nicht hier. Gespeichert wird ein Postfach erst nach einer erfolgreichen Testmail. Höchstens
 * eins je Jobsuchendem; mit ihm verschwindet es (ON DELETE CASCADE).
 */
#[ORM\Entity(repositoryClass: PostfachRepository::class)]
class Postfach
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\OneToOne]
    #[ORM\JoinColumn(nullable: false, unique: true, onDelete: 'CASCADE')]
    private Jobsuchender $jobsuchender;

    public function __construct(
        Jobsuchender $jobsuchender,
        #[ORM\Column(length: 254)]
        private string $adresse,
        /** App-Passwort, verschlüsselt (base64 aus Nonce ‖ Geheimtext) */
        #[ORM\Column(type: Types::TEXT)]
        private string $passwortVerschluesselt,
        /** Name des SMTP-Servers, klein und als ASCII (Umlaut-Domains als Punycode) */
        #[ORM\Column(length: 253)]
        private string $server,
        #[ORM\Column]
        private int $port,
        /** Wann die Testmail zuletzt angenommen wurde */
        #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
        private \DateTimeImmutable $geprueftAm,
    ) {
        $this->jobsuchender = $jobsuchender;
    }

    /**
     * Seit wann der Mailserver die Anmeldung beim Versand einer Bewerbung ablehnt (#303); solange gesetzt, pausiert der
     * Versand, bis der Jobsuchende den Zugang mit einer neuen Testmail erneuert. null = keine Pause.
     */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $anmeldungAbgelehntSeit = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getJobsuchender(): Jobsuchender
    {
        return $this->jobsuchender;
    }

    public function getAdresse(): string
    {
        return $this->adresse;
    }

    public function getPasswortVerschluesselt(): string
    {
        return $this->passwortVerschluesselt;
    }

    public function getServer(): string
    {
        return $this->server;
    }

    public function getPort(): int
    {
        return $this->port;
    }

    public function getGeprueftAm(): \DateTimeImmutable
    {
        return $this->geprueftAm;
    }

    /**
     * Ersetzt den Zugang nach einer erneut erfolgreichen Testmail.
     */
    public function ersetzen(string $adresse, string $passwortVerschluesselt, string $server, int $port, \DateTimeImmutable $geprueftAm): void
    {
        $this->adresse = $adresse;
        $this->passwortVerschluesselt = $passwortVerschluesselt;
        $this->server = $server;
        $this->port = $port;
        $this->geprueftAm = $geprueftAm;
        $this->anmeldungAbgelehntSeit = null;
    }

    public function getAnmeldungAbgelehntSeit(): ?\DateTimeImmutable
    {
        return $this->anmeldungAbgelehntSeit;
    }

    /**
     * Der Mailserver hat die Anmeldung beim Versand abgelehnt: Der Versand pausiert (#303). Ein früherer Zeitpunkt
     * bleibt stehen.
     */
    public function anmeldungAbgelehnt(\DateTimeImmutable $am): void
    {
        $this->anmeldungAbgelehntSeit ??= $am;
    }

    public function istVersandPausiert(): bool
    {
        return null !== $this->anmeldungAbgelehntSeit;
    }
}
