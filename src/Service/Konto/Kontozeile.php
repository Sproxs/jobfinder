<?php

declare(strict_types=1);

namespace App\Service\Konto;

use App\Service\Llm\ApiKeyZustand;

/**
 * Ein Konto in der Kontenliste des Admins (#195). Enthält nur den Zustand des API-Keys, nie den Key oder Teile davon.
 */
final readonly class Kontozeile
{
    public function __construct(
        public string $email,
        public \DateTimeImmutable $registriertAm,
        /** Kalendertag in Europe/Berlin; null = unbekannt */
        public ?\DateTimeImmutable $zuletztAktiv,
        public bool $istAdmin,
        public ApiKeyZustand $apiKey,
        /** LLM-Calls heute (Kalendertag in Europe/Berlin, alle Zwecke) */
        public int $callsHeute,
        /** LLM-Calls heute und an den 29 Kalendertagen davor */
        public int $callsDreissigTage,
    ) {
    }
}
