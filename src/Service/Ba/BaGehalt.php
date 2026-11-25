<?php

declare(strict_types=1);

namespace App\Service\Ba;

use App\Service\Gehalt\Gehalt;

/**
 * Liest das Gehalt aus den strukturierten Vergütungsfeldern einer BA-Anzeige
 * (`verguetungsangabe`, `artDerVerguetung`, `gehaltsspanneVon/Bis`, `festgehalt`; siehe `docs/quellen.md`).
 * Kein Regex, kein LLM (ADR 0002). Alles, was nicht eindeutig ist, ergibt null (unbekannt).
 */
final class BaGehalt
{
    /** Stundenlohn aufs Jahr: 40 Stunden × 52 Wochen (Konzept § 4.3) */
    public const int STUNDEN_PRO_JAHR = 40 * 52;

    /** Größter Wert, den die Spalten `gehalt_min`/`gehalt_max` (PostgreSQL INT) fassen */
    private const int HOECHSTWERT = 2_147_483_647;

    /**
     * @param array<mixed> $anzeige Anzeige aus Suche oder Details der BA (weitere Felder werden ignoriert)
     */
    public function lesen(array $anzeige): ?Gehalt
    {
        $faktor = match ($anzeige['verguetungsangabe'] ?? null) {
            'JAHRESGEHALT' => 1,
            'STUNDENLOHN' => self::STUNDEN_PRO_JAHR,
            // KEINE_ANGABEN, fehlend oder unbekannt (z. B. ein künftiges MONATSGEHALT)
            default => null,
        };
        if (null === $faktor) {
            return null;
        }

        [$von, $bis] = match ($anzeige['artDerVerguetung'] ?? null) {
            'GEHALTSSPANNE' => [$anzeige['gehaltsspanneVon'] ?? null, $anzeige['gehaltsspanneBis'] ?? null],
            'FESTGEHALT' => [$anzeige['festgehalt'] ?? null, $anzeige['festgehalt'] ?? null],
            default => [null, null],
        };

        $min = $this->jahresbetrag($von, $faktor);
        $max = $this->jahresbetrag($bis, $faktor);
        if (null === $min || null === $max || $min > $max) {
            return null;
        }

        return new Gehalt($min, $max, self::STUNDEN_PRO_JAHR === $faktor);
    }

    /**
     * Betrag in Euro (ganze Zahl oder Kommazahl) × Faktor, auf ganze Euro gerundet; null, wenn er fehlt oder nicht positiv ist.
     */
    private function jahresbetrag(mixed $betrag, int $faktor): ?int
    {
        if (!\is_int($betrag) && !\is_float($betrag)) {
            return null;
        }

        $jahr = round($betrag * $faktor);
        if (!is_finite($jahr) || $jahr < 1 || $jahr > self::HOECHSTWERT) {
            return null;
        }

        return (int) $jahr;
    }
}
