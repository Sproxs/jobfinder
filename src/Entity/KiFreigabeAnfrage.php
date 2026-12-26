<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\KiFreigabeAnfrageRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Anfrage einer KI-Freigabe durch den Jobsuchenden (#197, ADR 0008): Ein Jobsuchender ohne gültigen eigenen API-Key
 * und ohne KI-Freigabe bittet per Knopf darum. Die Anfrage gilt als seine Zustimmung: Gibt ein Admin ihr statt, ist
 * die Freigabe sofort aktiv.
 *
 * Je Jobsuchendem gibt es höchstens eine Zeile. Lehnt ein Admin ab, bleibt sie mit „abgelehnt am“ stehen; erst
 * {@see self::SPERRE_TAGE} Tage danach kann der Jobsuchende erneut anfragen. Zieht er sie zurück, erteilt ein Admin
 * die Freigabe oder hinterlegt er einen gültigen eigenen Key, verschwindet eine offene Anfrage.
 */
#[ORM\Entity(repositoryClass: KiFreigabeAnfrageRepository::class)]
class KiFreigabeAnfrage
{
    /** So viele Tage nach einer Ablehnung kann der Jobsuchende frühestens erneut anfragen (Entscheidung des PO) */
    public const int SPERRE_TAGE = 30;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** Wer angefragt hat; mit seiner endgültigen Löschung verschwindet die Anfrage samt Ablehnung */
    #[ORM\OneToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Jobsuchender $jobsuchender;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $angefragtAm;

    /**
     * Ob der Hinweis beim Anfragen Anschreiben nannte (#288). Anfragen aus der Version davor nannten sie nicht; ihre
     * Zustimmung gilt deshalb nur für Bewerten und Vorausfüllen. Neue Anfragen nennen alle Funktionen.
     */
    #[ORM\Column(options: ['default' => false])]
    private bool $anschreibenImHinweis = true;

    /** Seit wann ein Admin die Anfrage abgelehnt hat; null = offen */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $abgelehntAm = null;

    public function __construct(Jobsuchender $jobsuchender, \DateTimeImmutable $am)
    {
        $this->jobsuchender = $jobsuchender;
        $this->angefragtAm = self::ortszeit($am);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getJobsuchender(): Jobsuchender
    {
        return $this->jobsuchender;
    }

    public function getAngefragtAm(): \DateTimeImmutable
    {
        return $this->angefragtAm;
    }

    public function getAbgelehntAm(): ?\DateTimeImmutable
    {
        return $this->abgelehntAm;
    }

    /**
     * Ob die Zustimmung durch die Anfrage auch Anschreiben umfasst.
     */
    public function nenntAnschreiben(): bool
    {
        return $this->anschreibenImHinweis;
    }

    public function istOffen(): bool
    {
        return null === $this->abgelehntAm;
    }

    public function istAbgelehnt(): bool
    {
        return null !== $this->abgelehntAm;
    }

    /**
     * Ab wann der Jobsuchende nach einer Ablehnung erneut anfragen kann; null bei einer offenen Anfrage.
     */
    public function erneutMoeglichAb(): ?\DateTimeImmutable
    {
        return $this->abgelehntAm?->modify(\sprintf('+%d days', self::SPERRE_TAGE));
    }

    /**
     * Ob die Anfrage abgelehnt ist und die Sperre danach abgelaufen.
     */
    public function kannErneutAnfragen(\DateTimeImmutable $jetzt): bool
    {
        $ab = $this->erneutMoeglichAb();

        return null !== $ab && $jetzt >= $ab;
    }

    /**
     * Ein Admin lehnt die offene Anfrage ab.
     */
    public function ablehnen(\DateTimeImmutable $am): void
    {
        if (!$this->istOffen()) {
            throw new \LogicException('Nur eine offene Anfrage lässt sich ablehnen.');
        }
        $this->abgelehntAm = self::ortszeit($am);
    }

    /**
     * Der Jobsuchende fragt nach Ablauf der Sperre erneut an.
     */
    public function erneutAnfragen(\DateTimeImmutable $am): void
    {
        if (!$this->kannErneutAnfragen($am)) {
            throw new \LogicException(\sprintf('Erneut anfragen geht erst %d Tage nach einer Ablehnung.', self::SPERRE_TAGE));
        }
        $this->angefragtAm = self::ortszeit($am);
        $this->abgelehntAm = null;
        $this->anschreibenImHinweis = true;
    }

    /**
     * Gespeichert wird ohne Zeitzone; wie bei den übrigen Zeitpunkten steht alles in der Zeitzone von PHP.
     */
    private static function ortszeit(\DateTimeImmutable $am): \DateTimeImmutable
    {
        return $am->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }
}
