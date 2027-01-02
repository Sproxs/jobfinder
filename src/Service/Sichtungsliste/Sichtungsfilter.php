<?php

declare(strict_types=1);

namespace App\Service\Sichtungsliste;

use App\Service\Trefferliste\Trefferfilter;

/**
 * Filter der Sichtungen (Konzept § 4.7 Punkt 3): das Suchprofil, an dem die Stelle gescheitert ist, und seit #347 die
 * Suche in Titel, Firma und Ort wie in der Trefferliste (Trefferfilter::suche()), aber ohne Tech-Stack.
 */
final readonly class Sichtungsfilter
{
    /** Parameter, die Filter sind (als Chip entfernbar) */
    public const array FILTER = ['suche', 'suchprofil'];

    /**
     * @param int|null $suchprofilId null = alle Suchprofile
     * @param string   $suche        gekürzt, Leerraum zusammengefasst; '' = keine Suche
     */
    public function __construct(
        public ?int $suchprofilId = null,
        public string $suche = '',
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

        return new self(
            ctype_digit($suchprofil) && \in_array((int) $suchprofil, $eigeneSuchprofile, true) ? (int) $suchprofil : null,
            Trefferfilter::suche($parameter),
        );
    }

    /**
     * @return list<string>
     */
    public function suchwoerter(): array
    {
        return Trefferfilter::woerter($this->suche);
    }

    public function hatFilter(): bool
    {
        return null !== $this->suchprofilId || '' !== $this->suche;
    }

    /**
     * Derselbe Filter, wie ihn das alte Design kennt (#347): ohne Suche.
     */
    public function fuerAltesDesign(): self
    {
        return new self($this->suchprofilId);
    }

    /**
     * Derselbe Filter ohne den Filter mit diesem Parameter (ein Wert aus FILTER).
     */
    public function ohne(string $parameter): self
    {
        return new self('suchprofil' === $parameter ? null : $this->suchprofilId, 'suche' === $parameter ? '' : $this->suche);
    }

    /**
     * Die Filter als Parameter für Links und Formulare, ohne Standardwerte.
     *
     * @return array<string, string>
     */
    public function parameter(): array
    {
        $parameter = [];
        if (null !== $this->suchprofilId) {
            $parameter['suchprofil'] = (string) $this->suchprofilId;
        }
        if ('' !== $this->suche) {
            $parameter['suche'] = $this->suche;
        }

        return $parameter;
    }
}
