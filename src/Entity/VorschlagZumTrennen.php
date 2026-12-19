<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\VorschlagZumTrennenRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Vorschlag zum Trennen (Glossar, Konzept § 4.4 Punkt 3, § 5, #234): Ein Jobsuchender schlägt dem Admin vor, eine
 * Anzeige von ihrer Stelle abzutrennen („Ist eigene Stelle?“). Bis der Admin trennt oder ablehnt, ändert sich nichts.
 *
 * Je Jobsuchendem und Anzeige gibt es höchstens einen Vorschlag: einen offenen, und nach der Entscheidung bleibt er mit
 * seinem Ergebnis stehen; ein abgelehnter lässt sich deshalb nicht erneut stellen.
 *
 * Die Stelle ist die, an der die Anzeige beim Vorschlag hing. Nach dem Trennen hängt die Anzeige an ihrer eigenen
 * Stelle; der Jobsuchende sieht das Ergebnis trotzdem an seinem Treffer der alten Stelle.
 *
 * Beim endgültigen Löschen des Kontos verschwinden offene Vorschläge; entschiedene bleiben ohne Jobsuchenden
 * (Konzept § 4.1, Entscheidung des PO vom 18.12.2026).
 */
#[ORM\Entity(repositoryClass: VorschlagZumTrennenRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_vorschlag_zum_trennen_anzeige_jobsuchender', columns: ['anzeige_id', 'jobsuchender_id'])]
class VorschlagZumTrennen
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Anzeige $anzeige;

    /** Wer vorgeschlagen hat; null, wenn sein Konto nach der Entscheidung gelöscht wurde */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Jobsuchender $jobsuchender;

    /** Die Stelle, an der die Anzeige beim Vorschlag hing */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Stelle $stelle;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $vorgeschlagenAm;

    /** null = offen */
    #[ORM\Column(length: 20, nullable: true, enumType: Vorschlagsergebnis::class)]
    private ?Vorschlagsergebnis $ergebnis = null;

    public function __construct(Anzeige $anzeige, Jobsuchender $jobsuchender, \DateTimeImmutable $am)
    {
        $this->anzeige = $anzeige;
        $this->jobsuchender = $jobsuchender;
        $this->stelle = $anzeige->getStelle();
        // Gespeichert wird ohne Zeitzone; wie bei den übrigen Zeitpunkten steht alles in der Zeitzone von PHP.
        $this->vorgeschlagenAm = $am->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getAnzeige(): Anzeige
    {
        return $this->anzeige;
    }

    public function getJobsuchender(): ?Jobsuchender
    {
        return $this->jobsuchender;
    }

    public function getStelle(): Stelle
    {
        return $this->stelle;
    }

    public function getVorgeschlagenAm(): \DateTimeImmutable
    {
        return $this->vorgeschlagenAm;
    }

    public function getErgebnis(): ?Vorschlagsergebnis
    {
        return $this->ergebnis;
    }

    public function istOffen(): bool
    {
        return null === $this->ergebnis;
    }

    /**
     * Ein Admin hat getrennt oder abgelehnt. Ein entschiedener Vorschlag bleibt, wie er ist.
     */
    public function entscheiden(Vorschlagsergebnis $ergebnis): void
    {
        $this->ergebnis ??= $ergebnis;
    }
}
