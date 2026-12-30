<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\Sichtung;
use App\Service\Bewerbungsadresse\Adressauswahl;
use App\Service\Bewerbungsadresse\Adresswahl;
use App\Service\Bewerbungsadresse\Originalanzeige;
use App\Service\Llm\LlmAnfrage;

/**
 * Auswahl der Bewerbungsadresse ohne LLM (Korrektur zu #300): gibt die eingestellte Auswahl zurück und merkt sich jeden
 * Aufruf. Standard ist „nach den Regeln“, also wie vor der Korrektur.
 */
final class AdresswahlAttrappe implements Adresswahl
{
    /** @var list<array{Sichtung, Originalanzeige, bool}> */
    public array $aufrufe = [];

    public function __construct(
        public ?Adressauswahl $auswahl = null,
    ) {
    }

    public function waehlen(Sichtung $sichtung, Originalanzeige $originalanzeige, bool $ueberApiKey = false): Adressauswahl
    {
        $this->aufrufe[] = [$sichtung, $originalanzeige, $ueberApiKey];

        return $this->auswahl ?? Adressauswahl::regeln();
    }

    public function anfrage(Sichtung $sichtung, Originalanzeige $originalanzeige): ?LlmAnfrage
    {
        return null;
    }

    public function auswerten(Originalanzeige $originalanzeige, array $daten): Adressauswahl
    {
        return $this->auswahl ?? Adressauswahl::regeln();
    }
}
