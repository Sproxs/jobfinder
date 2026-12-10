<?php

declare(strict_types=1);

namespace App\Service\Bewertung;

use App\Entity\Arbeitsmodell;

/**
 * Die Angaben, die das LLM bei einer Bewertung aus dem Anzeigentext gelesen hat (`aus_text`, Konzept § 4.6).
 * Alle sind optional. Sie werden nur angezeigt („aus Text“), nie gefiltert (ADR 0002).
 *
 * @phpstan-type Gespeichert array{gehalt_min: int|null, gehalt_max: int|null, arbeitsmodell: string|null, tech_stack: list<string>, seniority: string|null}
 */
final readonly class AngabenAusText
{
    /**
     * @param int|null           $gehaltMin     Jahresbrutto Vollzeit in Euro
     * @param int|null           $gehaltMax     Jahresbrutto Vollzeit in Euro
     * @param Arbeitsmodell|null $arbeitsmodell nie „unbekannt“; unbekannt ist null
     * @param list<string>       $techStack
     */
    public function __construct(
        public ?int $gehaltMin = null,
        public ?int $gehaltMax = null,
        public ?Arbeitsmodell $arbeitsmodell = null,
        public array $techStack = [],
        public ?string $seniority = null,
    ) {
    }

    public function istLeer(): bool
    {
        return null === $this->gehaltMin && null === $this->gehaltMax && null === $this->arbeitsmodell && [] === $this->techStack && null === $this->seniority;
    }

    /**
     * @return Gespeichert
     */
    public function zumSpeichern(): array
    {
        return [
            'gehalt_min' => $this->gehaltMin,
            'gehalt_max' => $this->gehaltMax,
            'arbeitsmodell' => $this->arbeitsmodell?->value,
            'tech_stack' => $this->techStack,
            'seniority' => $this->seniority,
        ];
    }

    /**
     * Liest gespeicherte Angaben wieder ein (Spalte `bewertung.aus_text`). Sie wurden beim Speichern geprüft.
     *
     * @param array<mixed> $gespeichert
     */
    public static function ausGespeichert(array $gespeichert): self
    {
        $zahl = static fn (mixed $wert): ?int => \is_int($wert) ? $wert : null;
        $text = static fn (mixed $wert): ?string => \is_string($wert) ? $wert : null;
        $techStack = $gespeichert['tech_stack'] ?? [];

        return new self(
            $zahl($gespeichert['gehalt_min'] ?? null),
            $zahl($gespeichert['gehalt_max'] ?? null),
            Arbeitsmodell::tryFrom($text($gespeichert['arbeitsmodell'] ?? null) ?? ''),
            \is_array($techStack) ? array_values(array_filter($techStack, \is_string(...))) : [],
            $text($gespeichert['seniority'] ?? null),
        );
    }
}
