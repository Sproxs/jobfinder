<?php

declare(strict_types=1);

namespace App\Service\Adzuna;

use App\Service\Ba\BaAbfrage;

/**
 * Eine Abfrage an die Suche von Adzuna für den Messbefehl (Konzept § 4.3, #235), gebaut wie eine BA-Abfrage:
 * Keyword als `what`, Wohnort als `where` und Umkreis als `distance` (km); ohne Ort deutschlandweit („nur remote“
 * oder kein gefundener Wohnort). Immer nur die erste Seite mit 50 Anzeigen der letzten 30 Tage.
 */
final readonly class AdzunaAbfrage
{
    public const int MAX_TAGE_ALT = 30;
    public const int ERGEBNISSE_JE_SEITE = 50;

    public function __construct(
        public string $was,
        public ?string $wo,
        public ?int $umkreisKm,
    ) {
        if ('' === trim($was)) {
            throw new \InvalidArgumentException('Eine Adzuna-Abfrage braucht ein Keyword.');
        }
        if ((null === $wo) !== (null === $umkreisKm)) {
            throw new \InvalidArgumentException('Ort und Umkreis gibt es in einer Adzuna-Abfrage nur zusammen.');
        }
    }

    /**
     * Ein Vermittlerausschluss hat bei Adzuna keinen Parameter und fällt weg.
     */
    public static function ausBaAbfrage(BaAbfrage $abfrage): self
    {
        return new self($abfrage->was, $abfrage->wo, $abfrage->umkreisKm);
    }

    /**
     * Suchparameter ohne Zugangsdaten.
     *
     * @return array<string, string|int>
     */
    public function parameter(): array
    {
        $parameter = ['what' => $this->was];
        if (null !== $this->wo && null !== $this->umkreisKm) {
            $parameter['where'] = $this->wo;
            $parameter['distance'] = $this->umkreisKm;
        }
        $parameter['max_days_old'] = self::MAX_TAGE_ALT;
        $parameter['results_per_page'] = self::ERGEBNISSE_JE_SEITE;

        return $parameter;
    }

    /**
     * Gleich für Abfragen, die bei Adzuna dasselbe liefern; Groß/Kleinschreibung von Keyword und Ort zählt nicht.
     */
    public function schluessel(): string
    {
        return implode("\n", [mb_strtolower($this->was), null === $this->wo ? '' : mb_strtolower($this->wo), (string) $this->umkreisKm]);
    }

    /**
     * z. B. „PHP“ in München (25 km).
     */
    public function bezeichnung(): string
    {
        return '„'.$this->was.'“ '.(null === $this->wo ? 'deutschlandweit' : \sprintf('in %s (%d km)', $this->wo, $this->umkreisKm));
    }
}
