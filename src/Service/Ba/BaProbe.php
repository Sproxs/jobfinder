<?php

declare(strict_types=1);

namespace App\Service\Ba;

use App\Service\Testdaten\Anonymisierung;
use Symfony\Component\Clock\ClockInterface;

/**
 * Ruft eine feste Auswahl von Suchen und Details bei der BA ab und legt die Antworten anonymisiert
 * als Testdaten ab (siehe docs/quellen.md). Grundlage für die Adapter-Tests.
 *
 * Im Zielverzeichnis entstehen:
 * - eine Datei pro Abruf: `<name>.json` bei JSON-Antworten (neu formatiert, sonst unverändert), sonst `<name>.txt` roh
 * - `verguetung.json`: alle verschiedenen Vergütungsangaben aus mehreren großen Suchen, mit Häufigkeit
 * - `abrufe.json`: Verzeichnis aller Dateien mit Pfad, HTTP-Status und Content-Type
 */
final class BaProbe
{
    public const MIN_DETAILS = 5;
    public const MIN_VERGUETUNGSWERTE = 20;

    private const ANZAHL_DETAILS = 6;
    private const UNBEKANNTE_REFERENZNUMMER = '10000-0000000000-S';
    private const VERZEICHNIS = 'abrufe.json';
    private const VERGUETUNG = 'verguetung.json';

    private const BASIS = ['was' => 'PHP', 'wo' => 'München', 'umkreis' => 25, 'angebotsart' => 1, 'size' => 25];

    /** Suchbegriffe aus verschiedenen Branchen, damit möglichst viele Formate der Vergütung vorkommen. */
    private const VERGUETUNG_SUCHBEGRIFFE = ['Entwickler', 'Pflegefachkraft', 'Lagerhelfer', 'Sachbearbeiter', 'Verkäufer'];

    /** Felder der Suchergebnisse, die zur Vergütung gehören (Reihenfolge = Reihenfolge in verguetung.json). */
    private const VERGUETUNG_FELDER = ['verguetungsangabe', 'artDerVerguetung', 'gehaltsspanneVon', 'gehaltsspanneBis', 'festgehalt'];

    private readonly BaAntwortAblage $ablage;

    public function __construct(
        private readonly BaJobsuche $jobsuche,
        Anonymisierung $anonymisierung,
        private readonly ClockInterface $uhr,
    ) {
        $this->ablage = new BaAntwortAblage($anonymisierung);
    }

    public function ausfuehren(string $zielverzeichnis): BaProbeErgebnis
    {
        $this->ablage->letztenLaufEntfernen($zielverzeichnis, self::VERZEICHNIS);

        $dateien = [];
        $referenznummern = [];
        foreach (self::suchen() as $name => [$version, $parameter]) {
            $antwort = $this->jobsuche->suche($parameter, $version);
            $dateien[] = $this->ablage->speichern($zielverzeichnis, $name, $antwort);
            array_push($referenznummern, ...self::referenznummern($antwort));
        }

        $details = \array_slice(array_values(array_unique($referenznummern)), 0, self::ANZAHL_DETAILS);
        foreach ($details as $referenznummer) {
            $name = 'details-'.preg_replace('/[^A-Za-z0-9-]/', '_', $referenznummer);
            $dateien[] = $this->ablage->speichern($zielverzeichnis, $name, $this->jobsuche->details($referenznummer));
        }
        $dateien[] = $this->ablage->speichern($zielverzeichnis, 'details-unbekannt', $this->jobsuche->details(self::UNBEKANNTE_REFERENZNUMMER));

        $anzahlVerguetungswerte = $this->verguetungSammeln($zielverzeichnis);

        $this->ablage->auswertungSpeichern($zielverzeichnis, self::VERZEICHNIS, [
            'abgerufenAm' => $this->uhr->now()->format('Y-m-d'),
            'basisUrl' => 'https://rest.arbeitsagentur.de/jobboerse/jobsuche-service/pc/',
            'dateien' => $dateien,
            'auswertungen' => [self::VERGUETUNG],
        ]);

        $warnungen = [];
        if (\count($details) < self::MIN_DETAILS) {
            $warnungen[] = \sprintf('Nur %d Detail-Abrufe, erwartet mindestens %d.', \count($details), self::MIN_DETAILS);
        }
        if ($anzahlVerguetungswerte < self::MIN_VERGUETUNGSWERTE) {
            $warnungen[] = \sprintf('Nur %d verschiedene Vergütungsangaben gefunden, erwartet mindestens %d.', $anzahlVerguetungswerte, self::MIN_VERGUETUNGSWERTE);
        }

        return new BaProbeErgebnis($dateien, \count($details), $anzahlVerguetungswerte, $warnungen);
    }

    /**
     * @return array<string, array{string, array<string, string|int>}>
     */
    private static function suchen(): array
    {
        return [
            'suche-v6-normal' => ['v6', [...self::BASIS, 'veroeffentlichtseit' => 28]],
            'suche-v4-normal' => ['v4', [...self::BASIS, 'veroeffentlichtseit' => 28]],
            'suche-v6-homeoffice' => ['v6', [...self::BASIS, 'arbeitszeit' => 'ho']],
            'suche-v6-ohne-vermittler' => ['v6', [...self::BASIS, 'zeitarbeit' => 'false', 'pav' => 'false']],
            'suche-v6-ohne-datumsgrenze' => ['v6', self::BASIS],
            'suche-v6-leer' => ['v6', ['was' => 'xqzvbnmlkj', 'angebotsart' => 1, 'size' => 25]],
            'suche-v6-seite-hinter-ende' => ['v6', [...self::BASIS, 'page' => 99]],
            'fehler-size-zu-gross' => ['v6', ['was' => 'PHP', 'size' => 1000]],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function anzeigen(BaAntwort $antwort): array
    {
        if (200 !== $antwort->status || !$antwort->istJson()) {
            return [];
        }

        try {
            $daten = json_decode($antwort->inhalt, true, flags: \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        $liste = \is_array($daten) ? ($daten['ergebnisliste'] ?? []) : [];
        if (!\is_array($liste)) {
            return [];
        }

        $anzeigen = [];
        foreach ($liste as $anzeige) {
            if (!\is_array($anzeige)) {
                continue;
            }
            $felder = [];
            foreach ($anzeige as $feld => $wert) {
                $felder[(string) $feld] = $wert;
            }
            $anzeigen[] = $felder;
        }

        return $anzeigen;
    }

    /**
     * @return list<string>
     */
    private static function referenznummern(BaAntwort $antwort): array
    {
        $referenznummern = [];
        foreach (self::anzeigen($antwort) as $anzeige) {
            $referenznummer = $anzeige['referenznummer'] ?? null;
            if (\is_string($referenznummer) && '' !== $referenznummer) {
                $referenznummern[] = $referenznummer;
            }
        }

        return $referenznummern;
    }

    private function verguetungSammeln(string $zielverzeichnis): int
    {
        $abfragen = [];
        /** @var array<string, array{anzahl: int, angaben: array<string, mixed>}> $werte */
        $werte = [];
        foreach (self::VERGUETUNG_SUCHBEGRIFFE as $suchbegriff) {
            $antwort = $this->jobsuche->suche(['was' => $suchbegriff, 'angebotsart' => 1, 'size' => 100]);
            $abfragen[] = ['pfad' => $antwort->pfad, 'status' => $antwort->status];

            foreach (self::anzeigen($antwort) as $anzeige) {
                $angaben = [];
                foreach (self::VERGUETUNG_FELDER as $feld) {
                    if (null !== ($anzeige[$feld] ?? null)) {
                        $angaben[$feld] = $anzeige[$feld];
                    }
                }
                $schluessel = json_encode($angaben, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION);
                $werte[$schluessel] ??= ['anzahl' => 0, 'angaben' => $angaben];
                ++$werte[$schluessel]['anzahl'];
            }
        }

        $werte = array_values($werte);
        // Häufigste zuerst; bei Gleichstand bleibt die Reihenfolge des ersten Auftretens (usort ist stabil).
        usort($werte, static fn (array $a, array $b): int => $b['anzahl'] <=> $a['anzahl']);

        $this->ablage->auswertungSpeichern($zielverzeichnis, self::VERGUETUNG, [
            'felder' => self::VERGUETUNG_FELDER,
            'abfragen' => $abfragen,
            'werte' => $werte,
        ]);

        return \count($werte);
    }
}
