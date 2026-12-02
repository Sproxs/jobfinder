<?php

declare(strict_types=1);

namespace App\Service\Sichtungsliste;

/**
 * Filter der Sichtungen (Konzept § 4.7 Punkt 3): das Suchprofil, an dem die Stelle gescheitert ist.
 */
final readonly class Sichtungsfilter
{
    /**
     * @param int|null $suchprofilId null = alle Suchprofile
     */
    public function __construct(
        public ?int $suchprofilId = null,
    ) {
    }

    /**
     * Liest die Filter aus den Parametern einer Anfrage. Unbekannte Werte gelten wie fehlende; ein Suchprofil
     * zählt nur, wenn es zu den eigenen gehört.
     *
     * @param array<array-key, mixed> $parameter
     * @param list<int>               $eigeneSuchprofile IDs der Suchprofile des Jobsuchenden
     */
    public static function ausParametern(array $parameter, array $eigeneSuchprofile): self
    {
        $suchprofil = $parameter['suchprofil'] ?? '';
        $suchprofil = \is_string($suchprofil) ? trim($suchprofil) : '';

        return new self(ctype_digit($suchprofil) && \in_array((int) $suchprofil, $eigeneSuchprofile, true) ? (int) $suchprofil : null);
    }

    /**
     * Die Filter als Parameter für Links und Formulare, ohne Standardwerte.
     *
     * @return array<string, string>
     */
    public function parameter(): array
    {
        return null === $this->suchprofilId ? [] : ['suchprofil' => (string) $this->suchprofilId];
    }
}
