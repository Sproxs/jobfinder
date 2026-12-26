<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\LlmVerbrauchRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Protokoll eines LLM-Calls (Konzept § 4.6, § 5): wer, wofür, mit welchem Modell und wie viele Tokens.
 * Entsteht für jeden Call, auch wenn die Antwort danach unbrauchbar ist; kam keine Antwort (Netz- oder
 * HTTP-Fehler), mit 0 Tokens. Zählt für das Tageslimit und erscheint in den Einstellungen des Jobsuchenden
 * und in den Summen der Statusseite. Ein Call, den Anthropic wegen aufgebrauchtem Guthaben abgelehnt hat, ist als
 * solcher gekennzeichnet und zählt für kein Tageslimit (#285).
 */
#[ORM\Entity(repositoryClass: LlmVerbrauchRepository::class)]
#[ORM\Index(name: 'idx_llm_verbrauch_am', columns: ['am'])]
class LlmVerbrauch
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** Für wen der Call war; wird der Jobsuchende gelöscht, verschwindet sein Verbrauch mit */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Jobsuchender $jobsuchender;

    #[ORM\Column]
    private \DateTimeImmutable $am;

    /** Über welchen Key der Call lief (ADR 0008); Calls von vor #196 liefen alle über den eigenen */
    #[ORM\Column(length: 10, enumType: LlmKeyHerkunft::class, options: ['default' => 'eigener'])]
    private LlmKeyHerkunft $keyHerkunft;

    /**
     * Der Admin, über dessen Key der Call lief (KI-Freigabe); null beim eigenen Key und, wenn der Admin inzwischen
     * endgültig gelöscht ist.
     */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Jobsuchender $keyAdmin;

    /** Anthropic hat den Call wegen aufgebrauchtem Guthaben abgelehnt (#285); zählt dann für kein Tageslimit */
    #[ORM\Column(options: ['default' => false])]
    private bool $wegenGuthabenAbgelehnt;

    public function __construct(
        Jobsuchender $jobsuchender,
        #[ORM\Column(length: 20, enumType: LlmZweck::class)]
        private LlmZweck $zweck,
        /** Modell laut Antwort des Anbieters, z. B. `claude-haiku-5-5` */
        #[ORM\Column(length: 100)]
        private string $modell,
        #[ORM\Column]
        private int $inputTokens,
        #[ORM\Column]
        private int $outputTokens,
        \DateTimeImmutable $am,
        /* Der Admin, über dessen Key der Call lief (KI-Freigabe); null = eigener Key */
        ?Jobsuchender $keyAdmin = null,
        bool $wegenGuthabenAbgelehnt = false,
    ) {
        $this->wegenGuthabenAbgelehnt = $wegenGuthabenAbgelehnt;
        $this->jobsuchender = $jobsuchender;
        $this->keyHerkunft = null === $keyAdmin ? LlmKeyHerkunft::Eigener : LlmKeyHerkunft::Admin;
        $this->keyAdmin = $keyAdmin;
        // Gespeichert wird die Uhrzeit ohne Zeitzone; damit Zeitpunkte und Tagesgrenzen (Europe/Berlin)
        // vergleichbar bleiben, steht alles in der Zeitzone von PHP.
        $this->am = $am->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getJobsuchender(): Jobsuchender
    {
        return $this->jobsuchender;
    }

    public function getZweck(): LlmZweck
    {
        return $this->zweck;
    }

    public function getModell(): string
    {
        return $this->modell;
    }

    public function getInputTokens(): int
    {
        return $this->inputTokens;
    }

    public function getOutputTokens(): int
    {
        return $this->outputTokens;
    }

    public function getAm(): \DateTimeImmutable
    {
        return $this->am;
    }

    public function getKeyHerkunft(): LlmKeyHerkunft
    {
        return $this->keyHerkunft;
    }

    public function getKeyAdmin(): ?Jobsuchender
    {
        return $this->keyAdmin;
    }

    public function istWegenGuthabenAbgelehnt(): bool
    {
        return $this->wegenGuthabenAbgelehnt;
    }
}
