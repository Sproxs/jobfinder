<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\AnzeigeRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Ein konkreter Eintrag zu einer Stelle in genau einer Quelle (Konzept § 5). Quelle und
 * externe ID sind zusammen eindeutig; damit wird eine bekannte Anzeige wiedererkannt (§ 4.4 Punkt 1).
 */
#[ORM\Entity(repositoryClass: AnzeigeRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_anzeige_quelle_externe_id', columns: ['quelle', 'externe_id'])]
class Anzeige
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'anzeigen')]
    #[ORM\JoinColumn(nullable: false)]
    private Stelle $stelle;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $url = null;

    /**
     * Antwort der Quelle, wie abgerufen (bei der BA: Suchergebnis und Details).
     *
     * @var array<mixed>
     */
    #[ORM\Column(type: Types::JSON)]
    private array $rohdaten = [];

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $veroeffentlichtAm = null;

    #[ORM\Column]
    private \DateTimeImmutable $zuletztGesehen;

    /** Der Jobsuchende hat die Anzeige von ihrer Stelle getrennt; sie verschmilzt nicht wieder (§ 4.4 Punkt 3) */
    #[ORM\Column]
    private bool $getrennt = false;

    /**
     * Seit wann die Quelle die Anzeige nicht mehr liefert (bei der BA festgestellt durch den
     * Voll-Abgleich); null = aktiv. Bleibt beim ersten Verschwinden stehen (§ 4.4 Punkt 4).
     */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $verschwundenSeit = null;

    public function __construct(
        Stelle $stelle,
        /** Kennung der Quelle, z. B. `ba` (wie in QuellenLauf) */
        #[ORM\Column(length: 50)]
        private string $quelle,
        /** ID der Anzeige bei der Quelle, z. B. die Referenznummer der BA */
        #[ORM\Column(length: 255)]
        private string $externeId,
        #[ORM\Column]
        private \DateTimeImmutable $abgerufenAm,
    ) {
        $this->zuletztGesehen = $abgerufenAm;
        $this->stelle = $stelle;
        $stelle->anzeigeAufnehmen($this);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getStelle(): Stelle
    {
        return $this->stelle;
    }

    public function getQuelle(): string
    {
        return $this->quelle;
    }

    public function getExterneId(): string
    {
        return $this->externeId;
    }

    public function getUrl(): ?string
    {
        return $this->url;
    }

    public function setUrl(?string $url): void
    {
        $this->url = $url;
    }

    /**
     * @return array<mixed>
     */
    public function getRohdaten(): array
    {
        return $this->rohdaten;
    }

    /**
     * @param array<mixed> $rohdaten
     */
    public function setRohdaten(array $rohdaten): void
    {
        $this->rohdaten = $rohdaten;
    }

    public function getVeroeffentlichtAm(): ?\DateTimeImmutable
    {
        return $this->veroeffentlichtAm;
    }

    public function setVeroeffentlichtAm(?\DateTimeImmutable $veroeffentlichtAm): void
    {
        $this->veroeffentlichtAm = $veroeffentlichtAm;
    }

    public function getAbgerufenAm(): \DateTimeImmutable
    {
        return $this->abgerufenAm;
    }

    public function getZuletztGesehen(): \DateTimeImmutable
    {
        return $this->zuletztGesehen;
    }

    public function istGetrennt(): bool
    {
        return $this->getrennt;
    }

    public function getVerschwundenSeit(): ?\DateTimeImmutable
    {
        return $this->verschwundenSeit;
    }

    public function istAktiv(): bool
    {
        return null === $this->verschwundenSeit;
    }

    /**
     * Die Quelle hat die Anzeige wieder geliefert: zuletzt gesehen setzen, sie ist wieder aktiv.
     */
    public function gesehen(\DateTimeImmutable $am): void
    {
        $this->zuletztGesehen = $am;
        $this->verschwundenSeit = null;
    }

    /**
     * Die Quelle liefert die Anzeige nicht mehr. Ein schon gesetzter Zeitpunkt bleibt stehen.
     */
    public function alsVerschwundenMarkieren(\DateTimeImmutable $am): void
    {
        $this->verschwundenSeit ??= $am;
    }
}
