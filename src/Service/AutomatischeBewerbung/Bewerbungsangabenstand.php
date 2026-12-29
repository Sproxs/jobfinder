<?php

declare(strict_types=1);

namespace App\Service\AutomatischeBewerbung;

/**
 * Gehaltswunsch und Startdatum entschlüsselt, für Einstellungen und Mailtext (#302).
 */
final readonly class Bewerbungsangabenstand
{
    public function __construct(
        /** null = keiner hinterlegt oder nicht entschlüsselbar */
        public ?string $gehaltswunsch,
        /** null = keins hinterlegt oder nicht entschlüsselbar */
        public ?string $startdatum,
        /** false, wenn eine hinterlegte Angabe sich nicht entschlüsseln lässt (etwa nach einem neuen LLM_KEY_SCHLUESSEL) */
        public bool $entschluesselbar = true,
    ) {
    }
}
