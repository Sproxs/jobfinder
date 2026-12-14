<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\KiFreigabeRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * KI-Freigabe (Glossar, ADR 0008): Ein Admin gibt einem Jobsuchenden seinen eigenen API-Key frei. Solange der
 * Jobsuchende keinen gültigen eigenen Key hat, laufen seine LLM-Calls nach seiner Zustimmung über den Key dieses
 * Admins, im Tageslimit der Freigabe.
 *
 * Je Jobsuchendem gibt es höchstens eine Zeile. Schaltet der Admin die Freigabe aus (oder wird er endgültig gelöscht),
 * bleibt sie mit „beendet am“ stehen, damit der Jobsuchende den Hinweis darauf in der App sieht, bis er ihn ausblendet;
 * eine beendete Freigabe wirkt wie keine. Beendet der Jobsuchende sie selbst, verschwindet die Zeile.
 */
#[ORM\Entity(repositoryClass: KiFreigabeRepository::class)]
class KiFreigabe
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** Wem die Freigabe gilt; mit seiner endgültigen Löschung verschwindet sie */
    #[ORM\OneToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Jobsuchender $jobsuchender;

    /**
     * Der freigebende Admin, dessen Key zahlt. null nur bei einer beendeten Freigabe, deren Admin endgültig gelöscht
     * ist.
     */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Jobsuchender $admin;

    /** Tageslimit, das der Admin festgelegt hat (ganze Zahl ab 0) */
    #[ORM\Column]
    private int $tageslimit;

    /** Kleinerer Wert, den der Jobsuchende gesetzt hat; null = das Tageslimit des Admins */
    #[ORM\Column(nullable: true)]
    private ?int $tageslimitJobsuchender = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $erteiltAm;

    /** Seit wann der Jobsuchende zugestimmt hat; erst dann wirkt die Freigabe (K7 analog: Treffer danach) */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $zugestimmtAm = null;

    /** Seit wann der Admin die Freigabe beendet hat; null = nicht beendet */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $beendetAm = null;

    public function __construct(Jobsuchender $jobsuchender, Jobsuchender $admin, int $tageslimit, \DateTimeImmutable $am)
    {
        $this->jobsuchender = $jobsuchender;
        $this->admin = $admin;
        $this->tageslimit = self::pruefen($tageslimit);
        $this->erteiltAm = self::ortszeit($am);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getJobsuchender(): Jobsuchender
    {
        return $this->jobsuchender;
    }

    public function getAdmin(): ?Jobsuchender
    {
        return $this->admin;
    }

    public function istVon(Jobsuchender $admin): bool
    {
        return null !== $this->admin && null !== $admin->getId() && $this->admin->getId() === $admin->getId();
    }

    public function getTageslimit(): int
    {
        return $this->tageslimit;
    }

    public function getTageslimitJobsuchender(): ?int
    {
        return $this->tageslimitJobsuchender;
    }

    /**
     * Was für Calls über den Key des Admins gilt: das Tageslimit des Admins oder der kleinere Wert des Jobsuchenden.
     */
    public function wirksamesTageslimit(): int
    {
        return null === $this->tageslimitJobsuchender ? $this->tageslimit : min($this->tageslimit, $this->tageslimitJobsuchender);
    }

    public function getErteiltAm(): \DateTimeImmutable
    {
        return $this->erteiltAm;
    }

    public function getZugestimmtAm(): ?\DateTimeImmutable
    {
        return $this->zugestimmtAm;
    }

    public function getBeendetAm(): ?\DateTimeImmutable
    {
        return $this->beendetAm;
    }

    public function istBeendet(): bool
    {
        return null !== $this->beendetAm;
    }

    public function istZugestimmt(): bool
    {
        return null !== $this->zugestimmtAm && !$this->istBeendet();
    }

    /**
     * Erteilt die Freigabe (neu): Eine beendete Zeile beginnt von vorn, mit neuem Admin und neuer Zustimmung.
     */
    public function neuErteilen(Jobsuchender $admin, int $tageslimit, \DateTimeImmutable $am): void
    {
        $this->admin = $admin;
        $this->tageslimit = self::pruefen($tageslimit);
        $this->tageslimitJobsuchender = null;
        $this->erteiltAm = self::ortszeit($am);
        $this->zugestimmtAm = null;
        $this->beendetAm = null;
    }

    /**
     * Der Admin ändert sein Tageslimit. Ein kleinerer Wert des Jobsuchenden bleibt, ein größerer fällt weg.
     */
    public function tageslimitAendern(int $tageslimit): void
    {
        $this->tageslimit = self::pruefen($tageslimit);
        if (null !== $this->tageslimitJobsuchender && $this->tageslimitJobsuchender >= $this->tageslimit) {
            $this->tageslimitJobsuchender = null;
        }
    }

    /**
     * Der Jobsuchende senkt das Tageslimit; null = wieder das des Admins.
     *
     * @throws \InvalidArgumentException wenn der Wert negativ ist oder über dem Tageslimit des Admins liegt
     */
    public function tageslimitSenken(?int $tageslimit): void
    {
        if (null !== $tageslimit && ($tageslimit < 0 || $tageslimit > $this->tageslimit)) {
            throw new \InvalidArgumentException(\sprintf('Das Tageslimit lässt sich nur auf einen Wert von 0 bis %d senken.', $this->tageslimit));
        }
        $this->tageslimitJobsuchender = $tageslimit === $this->tageslimit ? null : $tageslimit;
    }

    /**
     * Der Jobsuchende stimmt zu. Ein früherer Zeitpunkt bleibt stehen.
     */
    public function zustimmen(\DateTimeImmutable $am): void
    {
        if ($this->istBeendet()) {
            throw new \LogicException('Einer beendeten KI-Freigabe kann niemand zustimmen.');
        }
        $this->zugestimmtAm ??= self::ortszeit($am);
    }

    /**
     * Der Admin beendet die Freigabe (oder sie endet mit seiner endgültigen Löschung). Ein früherer Zeitpunkt bleibt.
     */
    public function beenden(\DateTimeImmutable $am): void
    {
        $this->beendetAm ??= self::ortszeit($am);
    }

    private static function pruefen(int $tageslimit): int
    {
        if ($tageslimit < 0) {
            throw new \InvalidArgumentException('Das Tageslimit ist eine ganze Zahl ab 0.');
        }

        return $tageslimit;
    }

    /**
     * Gespeichert wird ohne Zeitzone; wie bei den übrigen Zeitpunkten steht alles in der Zeitzone von PHP.
     */
    private static function ortszeit(\DateTimeImmutable $am): \DateTimeImmutable
    {
        return $am->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }
}
