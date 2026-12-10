<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\LlmVerbrauchRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Protokoll eines LLM-Calls (Konzept § 4.6, § 5): wer, wofür, mit welchem Modell und wie viele Tokens.
 * Entsteht für jeden Call, auf den der Anbieter geantwortet hat, auch wenn die Antwort danach unbrauchbar
 * ist. Zählt für das Tageslimit und erscheint auf der Statusseite.
 */
#[ORM\Entity(repositoryClass: LlmVerbrauchRepository::class)]
#[ORM\Index(name: 'idx_llm_verbrauch_am', columns: ['am'])]
class LlmVerbrauch
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /**
     * Für wen der Call war; null bei Calls ohne Jobsuchenden (Testanfrage) und nachdem der Jobsuchende
     * gelöscht wurde. Der Call zählt dann weiter für das Tageslimit.
     */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Jobsuchender $jobsuchender;

    #[ORM\Column]
    private \DateTimeImmutable $am;

    public function __construct(
        ?Jobsuchender $jobsuchender,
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
    ) {
        $this->jobsuchender = $jobsuchender;
        // Gespeichert wird die Uhrzeit ohne Zeitzone; damit Zeitpunkte und Tagesgrenzen (Europe/Berlin)
        // vergleichbar bleiben, steht alles in der Zeitzone von PHP.
        $this->am = $am->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getJobsuchender(): ?Jobsuchender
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
}
