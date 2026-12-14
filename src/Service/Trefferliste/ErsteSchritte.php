<?php

declare(strict_types=1);

namespace App\Service\Trefferliste;

use App\Service\Llm\ApiKeyZustand;

/**
 * Was ein Jobsuchender ohne jeden Treffer der Reihe nach einrichten muss, damit Treffer kommen (Trefferliste,
 * „Erste Schritte“): Kandidatenprofil mit Wohnort und Lebenslauf, ein aktives Suchprofil, optional der eigene
 * API-Key, dann der nächste reguläre Abruf.
 */
final readonly class ErsteSchritte
{
    public function __construct(
        /** Wohnort mit gefundenen Koordinaten; ohne sie gibt es weder Umkreis noch Entfernung */
        public bool $wohnortBekannt,
        /** Kandidatenprofil mit nicht leerem Lebenslauf */
        public bool $lebenslaufVorhanden,
        /** Mindestens ein Suchprofil, aktiv oder nicht */
        public bool $suchprofilVorhanden,
        /** Mindestens ein aktives Suchprofil; nur daraus entstehen Abfragen */
        public bool $aktivesSuchprofil,
        public ApiKeyZustand $apiKey,
        /** Der Heartbeat ist nicht überfällig; sonst startet auch kein regulärer Abruf */
        public bool $schedulerLaeuft,
        /** Start des nächsten regulären BA-Laufs im Takt des Schedulers; null bei unlesbarem BA_LAUF_INTERVALL */
        public ?\DateTimeImmutable $naechsterAbruf,
        /** Takt der regulären Läufe, lesbar, z. B. „alle 4 Stunden“; null bei unlesbarem BA_LAUF_INTERVALL */
        public ?string $abrufIntervall,
        /** Aktive KI-Freigabe (ADR 0008): bewertet wird auch ohne eigenen Key */
        public bool $kiFreigabeAktiv = false,
    ) {
    }

    public function kandidatenprofilErledigt(): bool
    {
        return $this->wohnortBekannt && $this->lebenslaufVorhanden;
    }

    public function suchprofilErledigt(): bool
    {
        return $this->aktivesSuchprofil;
    }

    public function apiKeyErledigt(): bool
    {
        return $this->apiKey->istBereit() || $this->kiFreigabeAktiv;
    }
}
