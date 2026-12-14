<?php

declare(strict_types=1);

namespace App\Service\Llm;

use App\Entity\Jobsuchender;
use App\Entity\KiFreigabe;
use App\Entity\KiFreigabeStand;

/**
 * Über welchen API-Key die LLM-Calls eines Jobsuchenden gerade laufen (ADR 0006, ADR 0008): 1. sein gültiger eigener
 * Key, sonst 2. bei aktiver KI-Freigabe der gültige Key des freigebenden Admins, sonst keiner. Nennt nie einen Key.
 */
final readonly class LlmWeg
{
    public function __construct(
        /** Zustand des eigenen Keys, unabhängig von der Freigabe */
        public ApiKeyZustand $eigenerKey,
        public KiFreigabeStand $freigabeStand,
        /** Die nicht beendete KI-Freigabe des Jobsuchenden; null ohne */
        public ?KiFreigabe $freigabe,
        /** Wessen Key den Call bezahlt: der Jobsuchende selbst oder der Admin; null = kein Call */
        public ?Jobsuchender $keyInhaber,
        /**
         * Ab wann Treffer automatisch bewertet und nachgeholt werden (K7): beim eigenen Key „hinterlegt am“, über die
         * Freigabe „zugestimmt am“; null = kein Call.
         */
        public ?\DateTimeImmutable $ab,
    ) {
    }

    public static function eigenerKey(ApiKeyZustand $eigenerKey, KiFreigabeStand $freigabeStand, ?KiFreigabe $freigabe, Jobsuchender $jobsuchender): self
    {
        return new self($eigenerKey, $freigabeStand, $freigabe, $jobsuchender, $jobsuchender->getApiKeyHinterlegtAm());
    }

    public static function ueberFreigabe(ApiKeyZustand $eigenerKey, KiFreigabe $freigabe): self
    {
        return new self($eigenerKey, KiFreigabeStand::Aktiv, $freigabe, $freigabe->getAdmin(), $freigabe->getZugestimmtAm());
    }

    public static function keiner(ApiKeyZustand $eigenerKey, KiFreigabeStand $freigabeStand, ?KiFreigabe $freigabe): self
    {
        return new self($eigenerKey, $freigabeStand, $freigabe, null, null);
    }

    /**
     * Ob für den Jobsuchenden Calls möglich sind.
     */
    public function istBereit(): bool
    {
        return null !== $this->keyInhaber;
    }

    /**
     * Ob die Calls über den Key des Admins laufen.
     */
    public function istUeberFreigabe(): bool
    {
        return null !== $this->keyInhaber && !$this->eigenerKey->istBereit();
    }

    /**
     * Hinweis für den Jobsuchenden, warum nicht bewertet wird; leer, wenn Calls möglich sind.
     */
    public function hinweis(): string
    {
        if ($this->istBereit()) {
            return '';
        }
        if (KiFreigabeStand::Ruht === $this->freigabeStand) {
            return 'KI über den Betreiber ruht: Der API-Key des Betreibers fehlt oder ist ungültig. Bis er wieder gilt, wird nicht bewertet; du kannst in den Einstellungen einen eigenen API-Key hinterlegen.';
        }

        return $this->eigenerKey->hinweis();
    }

    /**
     * Kurzer Hinweis an Stelle von „noch nicht bewertet“ in Trefferliste und Detailansicht; null, wenn bewertet wird.
     */
    public function bewertungAus(): ?string
    {
        if ($this->istBereit()) {
            return null;
        }
        if (KiFreigabeStand::Ruht === $this->freigabeStand) {
            return 'Bewertung aus: Key des Betreibers fehlt';
        }

        return $this->eigenerKey->bewertungAus();
    }
}
