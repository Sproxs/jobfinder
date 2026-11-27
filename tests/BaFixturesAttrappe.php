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
        return new BaJobsucheAttrappe(static function (string $pfad) use ($suchen): array {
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
        });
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
