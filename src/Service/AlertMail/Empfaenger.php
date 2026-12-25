<?php

declare(strict_types=1);

namespace App\Service\AlertMail;

/**
 * Liest aus den Kopfzeilen einer Mail, an welche Adressen sie im Postfach zugestellt wurde (#248): `X-Original-To`,
 * vom Mailserver gesetzt. Nach einer Weiterleitung aus Gmail nennen `To` und `Delivered-To` die Alert-Adresse nicht,
 * `X-Original-To` schon; deshalb zählt nur diese Kopfzeile.
 */
final class Empfaenger
{
    private const string KOPFZEILE = 'x-original-to';

    /**
     * Die Adressen aus allen `X-Original-To`-Zeilen, klein geschrieben, ohne Namen und spitze Klammern, ohne
     * Doppelte, in der Reihenfolge der Zeilen.
     *
     * @return list<string>
     */
    public static function ausKopf(string $kopf): array
    {
        // Gefaltete Zeilen (Fortsetzung mit Leerraum am Anfang) zusammenfügen
        $kopf = preg_replace('/\r?\n[ \t]+/', ' ', $kopf) ?? $kopf;
        $adressen = [];
        foreach (preg_split('/\r?\n/', $kopf) ?: [] as $zeile) {
            $doppelpunkt = strpos($zeile, ':');
            if (false === $doppelpunkt || self::KOPFZEILE !== strtolower(trim(substr($zeile, 0, $doppelpunkt)))) {
                continue;
            }
            foreach (explode(',', substr($zeile, $doppelpunkt + 1)) as $teil) {
                $adresse = self::adresse($teil);
                if (null !== $adresse && !\in_array($adresse, $adressen, true)) {
                    $adressen[] = $adresse;
                }
            }
        }

        return $adressen;
    }

    private static function adresse(string $teil): ?string
    {
        if (1 === preg_match('/<([^<>]*)>/', $teil, $treffer)) {
            $teil = $treffer[1];
        }
        $adresse = mb_strtolower(trim($teil));

        return 1 === preg_match('/^[^\s@<>",;]+@[^\s@<>",;]+$/u', $adresse) ? $adresse : null;
    }
}
