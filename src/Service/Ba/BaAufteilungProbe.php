<?php

declare(strict_types=1);

namespace App\Service\Ba;

use App\Service\Testdaten\Anonymisierung;
use Symfony\Component\Clock\ClockInterface;

/**
 * Prüft live, ob sich eine BA-Abfrage mit mehr als 10.000 Treffern nach den Facetten aus BaAufteilung::FACETTEN
 * aufteilen lässt (docs/quellen.md „Facetten zum Aufteilen“), und legt die Antworten anonymisiert als Testdaten ab.
 *
 * Für jede Facette wird jeder Wert der ersten Seite als Teilabfrage (`<facette>=<wert>`) abgefragt. Eine Facette
 * teilt genau, wenn jede Teilabfrage so viele Treffer meldet, wie die Facette zählt, und alle zusammen
 * `maxErgebnisse` ergeben. Dazu kommt eine kombinierte Teilabfrage (größter Wert der ersten Facette, darin der
 * größte der zweiten), wie sie beim Zerlegen einer zu großen Teilabfrage entsteht.
 *
 * Im Zielverzeichnis entstehen `gesamt.json`, `teil-<facette>-<n>.json`, `kombiniert.json` (jeweils `size=1`)
 * und `aufteilung.json` mit Trefferzahlen, Vergleich und Verzeichnis der Dateien.
 */
final class BaAufteilungProbe
{
    public const string BERICHT = 'aufteilung.json';

    private readonly BaAntwortAblage $ablage;

    public function __construct(
        private readonly BaJobsuche $jobsuche,
        Anonymisierung $anonymisierung,
        private readonly ClockInterface $uhr,
    ) {
        $this->ablage = new BaAntwortAblage($anonymisierung);
    }

    public function ausfuehren(string $zielverzeichnis, string $was): BaAufteilungProbeErgebnis
    {
        $this->ablage->letztenLaufEntfernen($zielverzeichnis, self::BERICHT);
        $basis = ['was' => $was, 'angebotsart' => 1, 'size' => 1];
        $dateien = [];
        $warnungen = [];

        $gesamt = $this->jobsuche->suche($basis);
        $dateien[] = $this->ablage->speichern($zielverzeichnis, 'gesamt', $gesamt);
        [$maxErgebnisse, $facettenGesamt] = self::lesen($gesamt);
        if (null === $maxErgebnisse) {
            $warnungen[] = \sprintf('Gesamtabfrage: HTTP %d', $gesamt->status);
        } elseif ($maxErgebnisse <= BaSuche::MAX_ANZEIGEN_PRO_ABFRAGE) {
            $warnungen[] = \sprintf('Die Abfrage hat nur %d Treffer; für die Prüfung braucht es mehr als 10.000 (Option --was).', $maxErgebnisse);
        }

        $bericht = [];
        $zusammenfassung = [];
        $antwortenDerErstenFacette = [];
        foreach (BaAufteilung::FACETTEN as $facette) {
            $werte = [];
            $summeFacette = 0;
            $summeTeilabfragen = 0;
            $alleGleich = true;
            foreach ($facettenGesamt[$facette] ?? [] as $i => $wert) {
                $filter = [$facette => $wert['wert']];
                $antwort = $this->jobsuche->suche($basis + $filter);
                $datei = $this->ablage->speichern($zielverzeichnis, \sprintf('teil-%s-%d', $facette, $i + 1), $antwort);
                $dateien[] = $datei;
                [$treffer, $facettenTeil] = self::lesen($antwort);
                if (null === $treffer) {
                    $warnungen[] = \sprintf('Teilabfrage %s=%s: HTTP %d', $facette, $wert['wert'], $antwort->status);
                }
                if (BaAufteilung::FACETTEN[0] === $facette) {
                    $antwortenDerErstenFacette[] = [$wert, $facettenTeil];
                }

                $summeFacette += $wert['anzahl'];
                $summeTeilabfragen += $treffer ?? 0;
                $alleGleich = $alleGleich && $treffer === $wert['anzahl'];
                $werte[] = ['wert' => $wert['wert'], 'facette' => $wert['anzahl'], 'teilabfrage' => $treffer, 'datei' => $datei['datei']];
            }

            $teiltGenau = [] !== $werte && $alleGleich && $summeFacette === $maxErgebnisse && $summeTeilabfragen === $maxErgebnisse;
            $bericht[$facette] = ['summeFacette' => $summeFacette, 'summeTeilabfragen' => $summeTeilabfragen, 'teiltGenau' => $teiltGenau, 'werte' => $werte];
            $zusammenfassung[$facette] = [$summeFacette, $summeTeilabfragen, $teiltGenau];
        }

        $kombiniert = $this->kombiniert($zielverzeichnis, $basis, $antwortenDerErstenFacette, $dateien, $warnungen);

        $this->ablage->auswertungSpeichern($zielverzeichnis, self::BERICHT, [
            'abgerufenAm' => $this->uhr->now()->format('Y-m-d'),
            'basisUrl' => 'https://rest.arbeitsagentur.de/jobboerse/jobsuche-service/pc/',
            'was' => $was,
            'maxErgebnisse' => $maxErgebnisse,
            'facetten' => $bericht,
            'kombiniert' => $kombiniert,
            'dateien' => $dateien,
        ]);

        return new BaAufteilungProbeErgebnis($maxErgebnisse, $zusammenfassung, $warnungen);
    }

    /**
     * Größter Wert der ersten Facette, darin der größte Wert der zweiten (laut Facetten der Teilabfrage).
     *
     * @param array<string, string|int>                                                                            $basis
     * @param list<array{array{wert: string, anzahl: int}, array<string, list<array{wert: string, anzahl: int}>>}> $antworten
     * @param list<array{datei: string, pfad: string, status: int, contentType: ?string}>                          $dateien
     * @param list<string>                                                                                         $warnungen
     *
     * @return array{filter: array<string, string>, facette: int, teilabfrage: ?int, datei: string}|null
     */
    private function kombiniert(string $zielverzeichnis, array $basis, array $antworten, array &$dateien, array &$warnungen): ?array
    {
        usort($antworten, static fn (array $a, array $b): int => $b[0]['anzahl'] <=> $a[0]['anzahl']);
        $groesste = $antworten[0] ?? null;
        if (null === $groesste) {
            return null;
        }
        [$wert, $facettenTeil] = $groesste;
        $zweite = BaAufteilung::FACETTEN[1];
        $werteZweite = $facettenTeil[$zweite] ?? [];
        usort($werteZweite, static fn (array $a, array $b): int => $b['anzahl'] <=> $a['anzahl']);
        $wertZweite = $werteZweite[0] ?? null;
        if (null === $wertZweite) {
            return null;
        }

        $filter = [BaAufteilung::FACETTEN[0] => $wert['wert'], $zweite => $wertZweite['wert']];
        $antwort = $this->jobsuche->suche($basis + $filter);
        $datei = $this->ablage->speichern($zielverzeichnis, 'kombiniert', $antwort);
        $dateien[] = $datei;
        [$treffer] = self::lesen($antwort);
        if (null === $treffer) {
            $warnungen[] = \sprintf('Kombinierte Teilabfrage: HTTP %d', $antwort->status);
        }

        return ['filter' => $filter, 'facette' => $wertZweite['anzahl'], 'teilabfrage' => $treffer, 'datei' => $datei['datei']];
    }

    /**
     * @return array{?int, array<string, list<array{wert: string, anzahl: int}>>} Trefferzahl (null bei Fehler) und Facetten
     */
    private static function lesen(BaAntwort $antwort): array
    {
        if (200 !== $antwort->status || !$antwort->istJson()) {
            return [null, []];
        }
        try {
            $daten = json_decode($antwort->inhalt, true, flags: \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [null, []];
        }
        if (!\is_array($daten)) {
            return [null, []];
        }
        $max = $daten['maxErgebnisse'] ?? null;

        return [\is_int($max) ? $max : null, BaFacetten::lesen($daten['facetten'] ?? null)];
    }
}
