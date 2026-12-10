<?php

declare(strict_types=1);

namespace App\Service\StelleHinzufuegen;

/**
 * Die Antwort des LLM auf „Vorausfüllen“ (Konzept § 4.3 „Manuell“) und das JSON-Schema, nach dem es antwortet
 * (strukturierte Ausgabe, ADR 0005).
 *
 * pruefen() verlangt genau die Felder Firma, Titel, Orte und Beschreibung, alle als Texte bzw. Liste von Texten.
 * Ränder werden abgeschnitten, leere und doppelte Orte (ohne Groß/Kleinschreibung) fallen weg, mehr als
 * MAX_ORTE Orte werden gekürzt. Ob Firma und Titel gefüllt sind, prüft erst das Formular: Der Jobsuchende
 * korrigiert die Angaben ohnehin.
 */
final readonly class Vorausfuellantwort
{
    /** So viele Orte übernimmt eine Stelle höchstens; jeder wird beim Bestätigen geocodiert */
    public const int MAX_ORTE = 10;

    /** @var list<string> */
    private const array FELDER = ['firma', 'titel', 'orte', 'beschreibung'];

    /**
     * @var array<string, mixed>
     */
    public const array SCHEMA = [
        'type' => 'object',
        'additionalProperties' => false,
        'required' => self::FELDER,
        'properties' => [
            'firma' => [
                'type' => 'string',
                'description' => 'Firma, die die Stelle ausschreibt, wie in der Anzeige genannt; leer, wenn keine genannt ist',
            ],
            'titel' => [
                'type' => 'string',
                'description' => 'Titel der Stelle, wie in der Anzeige genannt; leer, wenn keiner genannt ist',
            ],
            'orte' => [
                'type' => 'array',
                'items' => ['type' => 'string'],
                'description' => 'Arbeitsorte in Deutschland, je einer als „PLZ Ort“ oder nur der Ort; leer, wenn keiner genannt ist',
            ],
            'beschreibung' => [
                'type' => 'string',
                'description' => 'Text der Anzeige ohne Beiwerk, im Wortlaut, als Markdown',
            ],
        ],
    ];

    /**
     * @param array<mixed> $daten die Antwort des LLM als JSON-Objekt
     *
     * @throws UngueltigeVorausfuellantwort
     */
    public static function pruefen(array $daten): StellenAngaben
    {
        $unbekannt = array_diff(array_map(strval(...), array_keys($daten)), self::FELDER);
        if ([] !== $unbekannt) {
            throw new UngueltigeVorausfuellantwort(\sprintf('Unbekannte Felder: %s', implode(', ', $unbekannt)));
        }

        $orte = $daten['orte'] ?? null;
        if (!\is_array($orte) || !array_is_list($orte)) {
            throw new UngueltigeVorausfuellantwort('„orte“ fehlt oder ist keine Liste.');
        }

        return new StellenAngaben(
            self::text($daten, 'firma'),
            self::text($daten, 'titel'),
            self::orte($orte),
            self::text($daten, 'beschreibung'),
            null,
        );
    }

    /**
     * @param array<mixed> $daten
     */
    private static function text(array $daten, string $feld): string
    {
        $wert = $daten[$feld] ?? null;
        if (!\is_string($wert)) {
            throw new UngueltigeVorausfuellantwort(\sprintf('„%s“ fehlt oder ist kein Text.', $feld));
        }

        return trim($wert);
    }

    /**
     * @param list<mixed> $orte
     *
     * @return list<string>
     */
    private static function orte(array $orte): array
    {
        $ergebnis = [];
        foreach ($orte as $ort) {
            if (!\is_string($ort)) {
                throw new UngueltigeVorausfuellantwort('Ein Ort ist kein Text.');
            }
            $ort = trim((string) preg_replace('/\s+/u', ' ', $ort));
            if ('' !== $ort) {
                $ergebnis[mb_strtolower($ort)] ??= $ort;
            }
        }

        return \array_slice(array_values($ergebnis), 0, self::MAX_ORTE);
    }
}
