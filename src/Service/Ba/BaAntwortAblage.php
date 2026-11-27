<?php

declare(strict_types=1);

namespace App\Service\Ba;

use App\Service\Testdaten\Anonymisierung;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Legt echte BA-Antworten anonymisiert als Testdaten ab (für `app:ba:probe` und `app:ba:probe-aufteilung`).
 *
 * JSON-Antworten werden dekodiert, anonymisiert und neu formatiert (`<name>.json`: eingerückt, Umlaute und `/`
 * unmaskiert, `50000.0` bleibt Kommazahl, `{}` bleibt Objekt); alles andere liegt roh als `<name>.txt`.
 */
final readonly class BaAntwortAblage
{
    public const int JSON_FLAGS = \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_PRESERVE_ZERO_FRACTION;

    private Filesystem $dateisystem;

    public function __construct(private Anonymisierung $anonymisierung)
    {
        $this->dateisystem = new Filesystem();
    }

    /**
     * @return array{datei: string, pfad: string, status: int, contentType: ?string}
     */
    public function speichern(string $zielverzeichnis, string $name, BaAntwort $antwort): array
    {
        $json = $antwort->istJson() ? self::dekodieren($antwort->inhalt) : null;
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
     * Schreibt eine eigene Auswertung (z. B. `abrufe.json`) im selben Format.
     */
    public function auswertungSpeichern(string $zielverzeichnis, string $datei, mixed $daten): void
    {
        $this->dateisystem->dumpFile($zielverzeichnis.'/'.$datei, json_encode($daten, self::JSON_FLAGS)."\n");
    }

    /**
     * Löscht die Dateien, die ein früherer Lauf laut Verzeichnisdatei angelegt hat (Einträge in `dateien` und
     * `auswertungen`, nur Dateinamen ohne Verzeichnis), und die Verzeichnisdatei selbst. Andere Dateien bleiben.
     */
    public function letztenLaufEntfernen(string $zielverzeichnis, string $verzeichnisdatei): void
    {
        $verzeichnis = $zielverzeichnis.'/'.$verzeichnisdatei;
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

        $dateien = [$verzeichnisdatei];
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

    /**
     * Dekodiert mit Objekten statt Arrays, damit `{}` beim erneuten Kodieren nicht zu `[]` wird.
     */
    private static function dekodieren(string $inhalt): mixed
    {
        try {
            return json_decode($inhalt, false, flags: \JSON_THROW_ON_ERROR | \JSON_BIGINT_AS_STRING);
        } catch (\JsonException) {
            return null;
        }
    }
}
