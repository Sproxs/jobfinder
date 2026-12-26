<?php

declare(strict_types=1);

namespace App\Service\Llm;

use App\Entity\Jobsuchender;
use App\Entity\KiFreigabe;
use App\Entity\KiFreigabeStand;
use App\Entity\KiFunktion;

/**
 * Über welchen API-Key die LLM-Calls eines Jobsuchenden für eine Funktion gerade laufen (ADR 0006, ADR 0008, #287):
 * 1. sein gültiger eigener Key, sonst 2. bei aktiver KI-Freigabe dieser Funktion der gültige Key des freigebenden
 * Admins, sonst keiner. Nennt nie einen Key.
 */
final readonly class LlmWeg
{
    public function __construct(
        /** Zustand des eigenen Keys, unabhängig von der Freigabe */
        public ApiKeyZustand $eigenerKey,
        /** Zustand der Freigabe für die Funktion (ohne Funktion: der ganzen Freigabe) */
        public KiFreigabeStand $freigabeStand,
        /** Die nicht beendete KI-Freigabe des Jobsuchenden; null ohne */
        public ?KiFreigabe $freigabe,
        /** Wessen Key den Call bezahlt: der Jobsuchende selbst oder der Admin; null = kein Call */
        public ?Jobsuchender $keyInhaber,
        /**
         * Ab wann Treffer automatisch bewertet und nachgeholt werden (K7): beim eigenen Key „hinterlegt am“, über die
         * Freigabe „zugestimmt am“ der Funktion; null = kein Call.
         */
        public ?\DateTimeImmutable $ab,
        /** Wofür der Weg gilt; null = jede aktive Funktion (Testanfrage) */
        public ?KiFunktion $funktion = null,
    ) {
    }

    public static function eigenerKey(ApiKeyZustand $eigenerKey, KiFreigabeStand $freigabeStand, ?KiFreigabe $freigabe, Jobsuchender $jobsuchender, ?KiFunktion $funktion = null): self
    {
        return new self($eigenerKey, $freigabeStand, $freigabe, $jobsuchender, $jobsuchender->getApiKeyHinterlegtAm(), $funktion);
    }

    public static function ueberFreigabe(ApiKeyZustand $eigenerKey, KiFreigabe $freigabe, ?KiFunktion $funktion = null): self
    {
        if (null !== $funktion) {
            $ab = $freigabe->zugestimmtAmFuer($funktion);
        } else {
            $zeitpunkte = array_filter(array_map($freigabe->zugestimmtAmFuer(...), $freigabe->zugestimmteFunktionen()));
            $ab = [] === $zeitpunkte ? null : min($zeitpunkte);
        }

        return new self($eigenerKey, KiFreigabeStand::Aktiv, $freigabe, $freigabe->getAdmin(), $ab, $funktion);
    }

    public static function keiner(ApiKeyZustand $eigenerKey, KiFreigabeStand $freigabeStand, ?KiFreigabe $freigabe, ?KiFunktion $funktion = null): self
    {
        return new self($eigenerKey, $freigabeStand, $freigabe, null, null, $funktion);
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
     * Ob der Jobsuchende eine KI-Freigabe hat, in der genau diese Funktion nicht freigegeben ist (#287).
     */
    public function istNichtFreigegeben(): bool
    {
        return null !== $this->freigabe && null !== $this->funktion && !$this->freigabe->hatFunktion($this->funktion);
    }

    /**
     * Hinweis für den Jobsuchenden, warum die Funktion nicht läuft; leer, wenn Calls möglich sind.
     */
    public function hinweis(): string
    {
        if ($this->istBereit()) {
            return '';
        }
        if (KiFreigabeStand::Ruht === $this->freigabeStand) {
            return KiFunktion::Anschreiben === $this->funktion
                ? 'KI über den Betreiber ruht: Der API-Key des Betreibers fehlt oder ist ungültig. Bis er wieder gilt, gehen über den Betreiber keine Anschreiben; du kannst in den Einstellungen einen eigenen API-Key hinterlegen.'
                : 'KI über den Betreiber ruht: Der API-Key des Betreibers fehlt oder ist ungültig. Bis er wieder gilt, wird nicht bewertet; du kannst in den Einstellungen einen eigenen API-Key hinterlegen.';
        }
        if (KiFunktion::Anschreiben === $this->funktion && KiFreigabeStand::WartetAufZustimmung === $this->freigabeStand) {
            return 'Anschreiben über den Betreiber warten auf deine Zustimmung: Stimme in den Einstellungen zu, oder hinterlege dort einen eigenen API-Key.';
        }
        if ($this->istNichtFreigegeben()) {
            return match ($this->funktion) {
                KiFunktion::Vorausfuellen => 'Vorausfüllen ist in deiner KI-Freigabe nicht freigegeben: Fülle das Formular von Hand aus, oder hinterlege in den Einstellungen einen eigenen API-Key.',
                KiFunktion::Anschreiben => Llm::ANSCHREIBEN_NICHT_FREIGEGEBEN,
                default => 'Bewerten ist in deiner KI-Freigabe nicht freigegeben: Über den Betreiber wird nicht bewertet. Du kannst in den Einstellungen einen eigenen API-Key hinterlegen.',
            };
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
        if ($this->istNichtFreigegeben()) {
            return 'Bewertung aus: nicht freigegeben';
        }

        return $this->eigenerKey->bewertungAus();
    }
}
