<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

/**
 * Liest eine robots.txt nach RFC 9309 (#300, Konzept § 4.12): Es gelten die Gruppen, deren User-agent der Produktname
 * des Jobfinders ist (ohne Groß- und Kleinschreibung), sonst die Gruppen für „*“. Von deren Regeln gilt die längste, die
 * zum Pfad samt Query passt; bei gleicher Länge Allow. „*“ steht für beliebig viele Zeichen, „$“ am Ende für das Ende
 * des Pfads. Ohne passende Regel ist alles erlaubt.
 */
final class RobotsTxt
{
    public static function erlaubt(string $inhalt, string $produkt, string $pfad): bool
    {
        $regeln = self::regeln($inhalt, strtolower($produkt));
        $pfad = self::kodiert($pfad);

        $beste = null;
        $besteLaenge = -1;
        foreach ($regeln as [$erlaubt, $muster]) {
            if (!self::passt($muster, $pfad)) {
                continue;
            }
            $laenge = \strlen($muster);
            if ($laenge > $besteLaenge || ($laenge === $besteLaenge && $erlaubt)) {
                $beste = $erlaubt;
                $besteLaenge = $laenge;
            }
        }

        return $beste ?? true;
    }

    /**
     * Pfad samt Query einer URL, ohne Fragment; „/“ bei leerem Pfad.
     */
    public static function pfad(string $url): string
    {
        $pfad = parse_url($url, \PHP_URL_PATH);
        $query = parse_url($url, \PHP_URL_QUERY);
        $pfad = \is_string($pfad) && '' !== $pfad ? $pfad : '/';

        return \is_string($query) && '' !== $query ? $pfad.'?'.$query : $pfad;
    }

    /**
     * Adresse der robots.txt zum Host der URL; null, wenn die URL kein http oder https ist.
     */
    public static function adresse(string $url): ?string
    {
        $teile = parse_url($url);
        $schema = strtolower((string) ($teile['scheme'] ?? ''));
        $host = strtolower((string) ($teile['host'] ?? ''));
        if (!\in_array($schema, ['http', 'https'], true) || '' === $host) {
            return null;
        }
        $port = isset($teile['port']) ? ':'.$teile['port'] : '';

        return $schema.'://'.$host.$port.'/robots.txt';
    }

    /**
     * Die Regeln der Gruppen für den Produktnamen, sonst für „*“.
     *
     * @return list<array{bool, string}> je Regel: erlaubt, Muster (prozentkodiert)
     */
    private static function regeln(string $inhalt, string $produkt): array
    {
        $inhalt = preg_replace('/^\x{FEFF}/u', '', $inhalt) ?? $inhalt;
        $eigene = [];
        $alle = [];
        $agenten = [];
        $inRegeln = false;
        $eigeneGefunden = false;

        foreach (preg_split('/\r\n|\r|\n/', $inhalt) ?: [] as $zeile) {
            $zeile = trim(explode('#', $zeile, 2)[0]);
            if (!str_contains($zeile, ':')) {
                continue;
            }
            [$feld, $wert] = array_map(trim(...), explode(':', $zeile, 2));
            $feld = strtolower($feld);

            if ('user-agent' === $feld) {
                if ($inRegeln) {
                    $agenten = [];
                    $inRegeln = false;
                }
                $agent = strtolower($wert);
                $agenten[] = $agent;
                if ($agent === $produkt) {
                    $eigeneGefunden = true;
                }

                continue;
            }
            if (!\in_array($feld, ['allow', 'disallow'], true)) {
                continue;
            }
            $inRegeln = true;
            if ([] === $agenten || '' === $wert) {
                // Regeln vor jeder Gruppe gelten nicht; ein leeres Disallow erlaubt alles.
                continue;
            }
            $regel = ['allow' === $feld, self::kodiert($wert)];
            if (\in_array($produkt, $agenten, true)) {
                $eigene[] = $regel;
            }
            if (\in_array('*', $agenten, true)) {
                $alle[] = $regel;
            }
        }

        return $eigeneGefunden ? $eigene : $alle;
    }

    private static function passt(string $muster, string $pfad): bool
    {
        $amEnde = str_ends_with($muster, '$');
        if ($amEnde) {
            $muster = substr($muster, 0, -1);
        }
        $regex = implode('.*', array_map(static fn (string $teil): string => preg_quote($teil, '#'), explode('*', $muster)));

        return 1 === preg_match('#^'.$regex.($amEnde ? '$' : '').'#s', $pfad);
    }

    /**
     * Prozentkodiert Zeichen außerhalb von ASCII, damit „/stellen/ü“ und „/stellen/%C3%BC“ gleich verglichen werden;
     * vorhandene Kodierungen schreibt es groß.
     */
    private static function kodiert(string $pfad): string
    {
        $pfad = preg_replace_callback('/%[0-9a-f]{2}/i', static fn (array $t): string => strtoupper($t[0]), $pfad) ?? $pfad;

        return preg_replace_callback('/[^\x21-\x7E]/', static fn (array $t): string => '%'.strtoupper(bin2hex($t[0])), $pfad) ?? $pfad;
    }
}
