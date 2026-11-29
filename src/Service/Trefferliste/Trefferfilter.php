<?php

declare(strict_types=1);

namespace App\Service\Trefferliste;

use App\Entity\Arbeitsmodell;
use App\Entity\Bewerbungsstand;

/**
 * Filter der Trefferliste (Konzept § 4.7 Punkt 1): Suchprofil, Bewerbungsstand (Standard „Neu“), Arbeitsmodell
 * und „nicht mehr ausgeschrieben“ einblenden. Ohne Einblenden fehlen nicht mehr ausgeschriebene Treffer bei
 * „Neu“ oder „Interessant“; ab „Beworben“ sind sie immer zu sehen.
 */
final readonly class Trefferfilter
{
    /** Wert des Felds `stand` für „alle Stände“ */
    public const string ALLE_STAENDE = 'alle';

    /**
     * @param int|null             $suchprofilId  null = alle Suchprofile
     * @param Bewerbungsstand|null $stand         null = alle Stände
     * @param Arbeitsmodell|null   $arbeitsmodell null = alle Arbeitsmodelle
     */
    public function __construct(
        public ?int $suchprofilId = null,
        public ?Bewerbungsstand $stand = Bewerbungsstand::Neu,
        public ?Arbeitsmodell $arbeitsmodell = null,
        public bool $nichtMehrAusgeschriebeneEinblenden = false,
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
        $suchprofil = self::text($parameter, 'suchprofil');
        $suchprofilId = ctype_digit($suchprofil) && \in_array((int) $suchprofil, $eigeneSuchprofile, true) ? (int) $suchprofil : null;

        $stand = self::text($parameter, 'stand');
        $bewerbungsstand = self::ALLE_STAENDE === $stand ? null : (Bewerbungsstand::tryFrom($stand) ?? Bewerbungsstand::Neu);

        return new self(
            $suchprofilId,
            $bewerbungsstand,
            Arbeitsmodell::tryFrom(self::text($parameter, 'arbeitsmodell')),
            '1' === self::text($parameter, 'nicht_mehr_ausgeschrieben'),
        );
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
        if (Bewerbungsstand::Neu !== $this->stand) {
            $parameter['stand'] = $this->stand->value ?? self::ALLE_STAENDE;
        }
        if (null !== $this->arbeitsmodell) {
            $parameter['arbeitsmodell'] = $this->arbeitsmodell->value;
        }
        if ($this->nichtMehrAusgeschriebeneEinblenden) {
            $parameter['nicht_mehr_ausgeschrieben'] = '1';
        }

        return $parameter;
    }

    /**
     * @param array<array-key, mixed> $parameter
     */
    private static function text(array $parameter, string $name): string
    {
        $wert = $parameter[$name] ?? '';

        return \is_string($wert) ? trim($wert) : '';
    }
}
