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
     * Schema, Host, Port und Pfad eines Links, ohne Zugangsdaten, Query-String und Fragment: so kommt er ins Log.
     */
    public static function ohneQuery(string $url): string
    {
        $teile = parse_url($url);
        if (!\is_array($teile) || !isset($teile['scheme'], $teile['host'])) {
            return '';
        }

        return strtolower($teile['scheme']).'://'.$teile['host'].(isset($teile['port']) ? ':'.$teile['port'] : '').($teile['path'] ?? '');
    }
}
