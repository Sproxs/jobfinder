<?php

declare(strict_types=1);

namespace App\Tests;

/**
 * BA-Jobsuche ohne Netz, die Suche und Details aus den gespeicherten echten Antworten in
 * `tests/Fixtures/ba/` beantwortet.
 *
 * Die Suche entscheidet nach dem Keyword (`was`): Für jedes Keyword in `$suchen` gibt es eine Fixture
 * oder eine eigene Antwort (Status, Inhalt, Content-Type); `Absturz` wirft eine Ausnahme, wie ein
 * unerwarteter Fehler im Code. Unbekannte Keywords liefern die leere Suche. Details gibt es für die
 * Referenznummern mit gespeicherter Fixture, alle anderen bekommen 404.
 */
final class BaFixturesAttrappe
{
    public const string FIXTURES = __DIR__.'/Fixtures/ba/';

    /** Referenznummern aus `suche-v6-normal.json` mit gespeicherten Details */
    public const array MIT_DETAILS = [
        '10001-1004048536-S',
        '10001-1004064778-S',
        '16947-979710724-S',
        '18700-103790X356472-S',
        '19157-6sa2fhdmcq-S',
        '20208-7893b1db22ca47d1859-S',
    ];

    /** Keyword, bei dem die Suche eine Ausnahme wirft */
    public const string ABSTURZ = 'Absturz';

    /**
     * @param array<string, string|array{int, string, ?string}> $suchen Keyword → Fixture-Datei oder Antwort
     */
    public static function jobsuche(array $suchen = ['PHP' => 'suche-v6-normal.json']): BaJobsucheAttrappe
    {
        return new BaJobsucheAttrappe(self::antworten($suchen));
    }

    /**
     * Die Antworten von jobsuche() als Funktion, z. B. für eine Attrappe, deren Antworten ein Test austauscht.
     *
     * @param array<string, string|array{int, string, ?string}> $suchen Keyword → Fixture-Datei oder Antwort
     *
     * @return \Closure(string): array{int, string, ?string}
     */
    public static function antworten(array $suchen = ['PHP' => 'suche-v6-normal.json']): \Closure
    {
        return static function (string $pfad) use ($suchen): array {
            if (str_starts_with($pfad, 'v4/jobdetails/')) {
                $nummer = base64_decode(substr($pfad, \strlen('v4/jobdetails/')), true);
                if (\in_array($nummer, self::MIT_DETAILS, true)) {
                    return [200, self::datei('details-'.$nummer.'.json'), 'application/json'];
                }

                return [404, self::datei('details-unbekannt.json'), 'application/json'];
            }

            parse_str((string) parse_url($pfad, \PHP_URL_QUERY), $parameter);
            $was = \is_string($parameter['was'] ?? null) ? $parameter['was'] : '';
            if (self::ABSTURZ === $was) {
                throw new \RuntimeException('Absichtlicher Absturz der Suche');
            }
            $antwort = $suchen[$was] ?? 'suche-v6-leer.json';
            if (\is_array($antwort)) {
                return $antwort;
            }
            // Die Fixtures sind jeweils eine einzige Seite; weitere Seiten wären leer.
            if ('1' !== ($parameter['page'] ?? null)) {
                return [200, self::datei('suche-v6-leer.json'), 'application/json'];
            }

            return [200, self::datei($antwort), 'application/json'];
        };
    }

    /**
     * Suchantwort mit genau den Anzeigen aus `suche-v6-normal.json`, deren Referenznummern genannt sind
     * (in deren Reihenfolge). `maxErgebnisse` ist ohne Angabe die Zahl dieser Anzeigen.
     *
     * @param list<string> $referenznummern
     *
     * @return array{int, string, string}
     */
    public static function sucheMit(array $referenznummern, ?int $maxErgebnisse = null): array
    {
        $suche = json_decode(self::datei('suche-v6-normal.json'), true, flags: \JSON_THROW_ON_ERROR);
        if (!\is_array($suche) || !\is_array($suche['ergebnisliste'] ?? null)) {
            throw new \RuntimeException('suche-v6-normal.json hat keine ergebnisliste');
        }
        $nachNummer = [];
        foreach ($suche['ergebnisliste'] as $eintrag) {
            if (\is_array($eintrag) && \is_string($eintrag['referenznummer'] ?? null)) {
                $nachNummer[$eintrag['referenznummer']] = $eintrag;
            }
        }
        $liste = array_map(
            static fn (string $nummer): array => $nachNummer[$nummer] ?? throw new \RuntimeException('Nicht in suche-v6-normal.json: '.$nummer),
            $referenznummern,
        );

        $antwort = ['maxErgebnisse' => $maxErgebnisse ?? \count($liste), 'page' => 1, 'size' => 100];
        // Wie bei der BA: Ohne Treffer fehlt die ergebnisliste ganz.
        if ([] !== $liste) {
            $antwort['ergebnisliste'] = $liste;
        }

        return [200, json_encode($antwort, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES), 'application/json'];
    }

    public static function datei(string $name): string
    {
        $inhalt = file_get_contents(self::FIXTURES.$name);
        if (false === $inhalt) {
            throw new \RuntimeException('Fixture fehlt: '.$name);
        }

        return $inhalt;
    }
}
