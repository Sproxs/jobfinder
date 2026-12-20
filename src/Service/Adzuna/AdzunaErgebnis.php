<?php

declare(strict_types=1);

namespace App\Service\Adzuna;

/**
 * Gelesene Antwort einer Suche bei Adzuna: Trefferzahl (`count`) und die Anzeigen der Seite (`results`).
 *
 * Titel und Firma kommen ohne HTML: Adzuna hebt das Suchwort mit `<strong>` hervor (docs/quellen.md).
 */
final readonly class AdzunaErgebnis
{
    /**
     * @param list<AdzunaAnzeige> $anzeigen
     */
    private function __construct(
        public int $trefferzahl,
        public array $anzeigen,
    ) {
    }

    /**
     * @throws UngueltigeAdzunaAntwort bei Fehlerstatus, ohne JSON oder ohne die erwarteten Felder
     */
    public static function ausAntwort(AdzunaAntwort $antwort): self
    {
        if ($antwort->status < 200 || $antwort->status >= 300) {
            throw new UngueltigeAdzunaAntwort(\sprintf('HTTP %d', $antwort->status));
        }

        try {
            $daten = json_decode($antwort->inhalt, true, flags: \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new UngueltigeAdzunaAntwort('Antwort ist kein JSON');
        }
        if (!\is_array($daten) || !\is_int($daten['count'] ?? null) || !\is_array($daten['results'] ?? null)) {
            throw new UngueltigeAdzunaAntwort('Antwort ohne count oder results');
        }

        $anzeigen = [];
        foreach ($daten['results'] as $eintrag) {
            if (!\is_array($eintrag)) {
                throw new UngueltigeAdzunaAntwort('Anzeige ist kein Objekt');
            }
            $anzeigen[] = self::anzeige($eintrag);
        }

        return new self($daten['count'], $anzeigen);
    }

    /**
     * @param array<mixed> $eintrag
     */
    private static function anzeige(array $eintrag): AdzunaAnzeige
    {
        $id = $eintrag['id'] ?? null;
        if (!\is_string($id) && !\is_int($id)) {
            throw new UngueltigeAdzunaAntwort('Anzeige ohne id');
        }
        $firma = \is_array($eintrag['company'] ?? null) ? ($eintrag['company']['display_name'] ?? '') : '';
        $titel = $eintrag['title'] ?? '';
        $geschaetzt = $eintrag['salary_is_predicted'] ?? '0';

        return new AdzunaAnzeige(
            (string) $id,
            self::text(\is_string($firma) ? $firma : ''),
            self::text(\is_string($titel) ? $titel : ''),
            \in_array($geschaetzt, ['1', 1, true], true),
        );
    }

    private static function text(string $html): string
    {
        return trim(html_entity_decode(strip_tags($html), \ENT_QUOTES | \ENT_HTML5, 'UTF-8'));
    }
}
