<?php

declare(strict_types=1);

namespace App\Service\StelleHinzufuegen;

/**
 * Prüft einen Link für „Stelle per URL“: vollständige http- oder https-URL mit Host, ohne Leerraum und Steuerzeichen,
 * höchstens 2.000 Zeichen wie der Link einer manuellen Anzeige.
 */
final class HttpUrl
{
    public const int MAX_LAENGE = 2000;

    public static function istGueltig(string $url): bool
    {
        if ('' === $url || \strlen($url) > self::MAX_LAENGE || 1 === preg_match('/[\s\x00-\x1F\x7F]/', $url)) {
            return false;
        }
        $teile = parse_url($url);

        return \is_array($teile)
            && \in_array(strtolower($teile['scheme'] ?? ''), ['http', 'https'], true)
            && '' !== ($teile['host'] ?? '');
    }

    /**
     * Nur der Host eines Links, klein geschrieben, ohne Schema, Zugangsdaten, Port, Pfad, Query-String und Fragment:
     * mehr kommt von einem Link nicht ins Log.
     */
    public static function host(string $url): string
    {
        $host = parse_url($url, \PHP_URL_HOST);

        return \is_string($host) ? strtolower($host) : '';
    }
}
