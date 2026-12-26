<?php

declare(strict_types=1);

namespace App\Service\Konto;

use App\Service\Llm\ApiKeyZustand;
use App\Service\Llm\LlmWeg;
use App\Service\Status\LlmVerbrauchstabelle;

/**
 * Übersicht zum eigenen Konto in den Einstellungen (Konzept § 4.1, ADR 0007, E4): welche API-Aufrufe für den
 * Jobsuchenden stattfinden. Enthält nur seine eigenen LLM-Calls und die Quellenläufe seiner eigenen Abfragen.
 */
final readonly class Kontouebersicht
{
    /**
     * @param list<EigenerQuellenLauf> $quellenlaeufe neueste zuerst
     */
    public function __construct(
        /** Zustand des eigenen Keys */
        public ApiKeyZustand $apiKey,
        /** Eigener Wert, sonst LLM_TAGESLIMIT (für Calls mit dem eigenen Key) */
        public int $tageslimit,
        /** Eigene Calls heute (Kalendertag Europe/Berlin, alle Zwecke außer Anschreiben) */
        public int $callsHeute,
        /** Eigene Calls und Tokens heute und in den letzten 30 Tagen je Zweck und Modell */
        public LlmVerbrauchstabelle $llmVerbrauch,
        /** Ob aus den eigenen aktiven Suchprofilen überhaupt eine Abfrage entsteht */
        public bool $hatAbfragen,
        public array $quellenlaeufe,
        /** Über welchen Key die Calls gerade laufen (eigener, KI-Freigabe oder keiner) */
        public LlmWeg $weg,
        /** Eigene Calls heute über den Key eines Admins (KI-Freigabe) */
        public int $callsUeberAdminHeute = 0,
        /**
         * Tageslimit für Anschreiben des Wegs: über die KI-Freigabe deren Tageslimit für Anschreiben (#288), sonst der
         * eigene Wert bzw. LLM_TAGESLIMIT_ANSCHREIBEN.
         */
        public int $tageslimitAnschreiben = 20,
        /** Eigene Calls für Anschreiben heute, die dagegen zählen: über die Freigabe nur die über den Key eines Admins */
        public int $callsAnschreibenHeute = 0,
        /** LLM_MODELL_ANSCHREIBEN */
        public string $modellAnschreiben = '',
        /** Ob Anschreiben über das Anthropic-Konto des Betreibers laufen (#288) */
        public bool $anschreibenUeberBetreiber = false,
    ) {
    }

    public function tageslimitAnschreibenErreicht(): bool
    {
        return $this->callsAnschreibenHeute >= $this->tageslimitAnschreiben;
    }

    public function tageslimitErreicht(): bool
    {
        if ($this->weg->istUeberFreigabe() && null !== $this->weg->freigabe) {
            return $this->callsUeberAdminHeute >= $this->weg->freigabe->wirksamesTageslimit();
        }

        return $this->callsHeute >= $this->tageslimit;
    }
}
