<?php

declare(strict_types=1);

namespace App\Service\Ba;

use App\Service\Testdaten\Anonymisierung;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Filesystem\Filesystem;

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

    private const JSON_FLAGS = \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_PRESERVE_ZERO_FRACTION;

    private readonly Filesystem $dateisystem;

    public function __construct(
        private readonly BaJobsuche $jobsuche,
        private readonly Anonymisierung $anonymisierung,
        private readonly ClockInterface $uhr,
    ) {
        $this->dateisystem = new Filesystem();
    }

    public function ausfuehren(string $zielverzeichnis): BaProbeErgebnis
    {
        $this->letztenLaufEntfernen($zielverzeichnis);

        $dateien = [];
        $referenznummern = [];
        foreach (self::suchen() as $name => [$version, $parameter]) {
            $antwort = $this->jobsuche->suche($parameter, $version);
            $dateien[] = $this->speichern($zielverzeichnis, $name, $antwort);
            array_push($referenznummern, ...self::referenznummern($antwort));
        }

        $details = \array_slice(array_values(array_unique($referenznummern)), 0, self::ANZAHL_DETAILS);
        foreach ($details as $referenznummer) {
            $name = 'details-'.preg_replace('/[^A-Za-z0-9-]/', '_', $referenznummer);
            $dateien[] = $this->speichern($zielverzeichnis, $name, $this->jobsuche->details($referenznummer));
        }
        $dateien[] = $this->speichern($zielverzeichnis, 'details-unbekannt', $this->jobsuche->details(self::UNBEKANNTE_REFERENZNUMMER));

        $anzahlVerguetungswerte = $this->verguetungSammeln($zielverzeichnis);

        $this->dateisystem->dumpFile($zielverzeichnis.'/'.self::VERZEICHNIS, json_encode([
            'abgerufenAm' => $this->uhr->now()->format('Y-m-d'),
            'basisUrl' => 'https://rest.arbeitsagentur.de/jobboerse/jobsuche-service/pc/',
            'dateien' => $dateien,
            'auswertungen' => [self::VERGUETUNG],
        ], self::JSON_FLAGS)."\n");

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
     * @return array{datei: string, pfad: string, status: int, contentType: ?string}
     */
    private function speichern(string $zielverzeichnis, string $name, BaAntwort $antwort): array
    {
        $json = $antwort->istJson() ? $this->dekodieren($antwort->inhalt) : null;
        if (null !== $json) {
            $datei = $name.'.json';
            $inhalt = json_encode($this->anonymisierung->daten($json), self::JSON_FLAGS)."\n";
        } else {
            $datei = $name.'.txt';
            $inhalt = $this->anonymisierung->text($antwort->inhalt);
        }

        $this->dateisystem->dumpFile($zielverzeichnis.'/'.$datei, $inhalt);

        return ['datei' => $datei, 'pfad' => $antwort->pfad, 'status' => $antwort->status, 'contentType' => $antwort->contentType];
    }

    /**
     * Dekodiert mit Objekten statt Arrays, damit `{}` beim erneuten Kodieren nicht zu `[]` wird.
     */
    private function dekodieren(string $inhalt): mixed
    {
        try {
            return json_decode($inhalt, false, flags: \JSON_THROW_ON_ERROR | \JSON_BIGINT_AS_STRING);
        } catch (\JsonException) {
            return null;
        }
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

        $this->dateisystem->dumpFile($zielverzeichnis.'/'.self::VERGUETUNG, json_encode([
            'felder' => self::VERGUETUNG_FELDER,
            'abfragen' => $abfragen,
            'werte' => $werte,
        ], self::JSON_FLAGS)."\n");

        return \count($werte);
    }

    /**
     * Löscht die Dateien, die der letzte Lauf laut abrufe.json angelegt hat. Andere Dateien bleiben.
     */
    private function letztenLaufEntfernen(string $zielverzeichnis): void
    {
        $verzeichnis = $zielverzeichnis.'/'.self::VERZEICHNIS;
        if (!is_file($verzeichnis)) {
            return;
        }

        try {
            $letzterLauf = json_decode((string) file_get_contents($verzeichnis), true, flags: \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return;
        }
        if (!\is_array($letzterLauf)) {
            return;
        }

        $dateien = [self::VERZEICHNIS];
        foreach ([...(array) ($letzterLauf['dateien'] ?? []), ...(array) ($letzterLauf['auswertungen'] ?? [])] as $eintrag) {
            $datei = \is_array($eintrag) ? ($eintrag['datei'] ?? null) : $eintrag;
            if (\is_string($datei) && basename($datei) === $datei) {
                $dateien[] = $datei;
            }
        }

        foreach ($dateien as $datei) {
            $this->dateisystem->remove($zielverzeichnis.'/'.$datei);
        }
    }
}
