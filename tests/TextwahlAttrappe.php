<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\LlmZweck;
use App\Entity\Sichtung;
use App\Service\Bewerbungsadresse\Adressauswahl;
use App\Service\Bewerbungsadresse\Textwahl;
use App\Service\Llm\LlmAnfrage;

/**
 * Lesen des Anzeigentexts ohne LLM (#326): gibt die eingestellte Auswahl zurück und merkt sich jeden Aufruf. Ohne
 * Auswahl ist kein Lesen nötig, also wie vor #326.
 */
final class TextwahlAttrappe implements Textwahl
{
    /** @var list<array{Sichtung, bool}> */
    public array $aufrufe = [];

    public function __construct(
        public ?Adressauswahl $auswahl = null,
        /** Ob ein Lesen nur wegen der Ansprechpartner beginnen darf (halbes Tageslimit, #331) */
        public bool $nurWegenAnsprechpartnernErlaubt = true,
        /** Läuft bei jedem Aufruf von waehlen() vor der Antwort, etwa um festzuhalten, was schon geschehen ist */
        public ?\Closure $beimWaehlen = null,
    ) {
    }

    public function nurWegenAnsprechpartnernErlaubt(Sichtung $sichtung, bool $ueberApiKey = false): bool
    {
        return $this->nurWegenAnsprechpartnernErlaubt;
    }

    public function waehlen(Sichtung $sichtung, ?Adressauswahl $bisher = null, bool $ueberApiKey = false): Adressauswahl
    {
        $this->aufrufe[] = [$sichtung, $ueberApiKey];
        if (null !== $this->beimWaehlen) {
            ($this->beimWaehlen)($sichtung);
        }

        return $this->auswahl ?? Adressauswahl::regeln();
    }

    public function anfrage(Sichtung $sichtung): ?LlmAnfrage
    {
        return null === $this->auswahl ? null : new LlmAnfrage('Attrappe', 'Attrappe', [], LlmZweck::BewerbungsadresseText, $sichtung->getJobsuchender(), 1);
    }

    public function auswerten(Sichtung $sichtung, array $daten): Adressauswahl
    {
        return $this->auswahl ?? Adressauswahl::regeln();
    }
}
