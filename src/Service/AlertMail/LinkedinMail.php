<?php

declare(strict_types=1);

namespace App\Service\AlertMail;

/**
 * Liest die Stellen aus dem Text einer LinkedIn-Mail (Konzept § 4.3, #251), geprüft an Empfehlungsmails
 * (`X-LinkedIn-Template` `email_jobs_*`). Im Textteil steht jede Stelle als Block aus Titel, Firma und Ort, manchmal
 * gefolgt von „Mit Lebenslauf und Profil bewerben“, und endet mit `Jobangebot ansehen: <Link>`.
 *
 * Der Link wird auf die reine Adresse der Stelle gekürzt (`https://www.linkedin.com/jobs/view/<ID>/`); alles andere
 * (Tracking, Kennungen des Kontos beim Portal) fällt weg. Ein Link auf einen anderen Host als LinkedIn oder ohne ID
 * einer Stelle verwirft den Block. Der Server ruft keinen Link ab.
 *
 * Ein Block zählt nur mit genau drei Zeilen (Titel, Firma, Ort) und einem Ort bis MAX_ORT_ZEICHEN; ein anderer fällt
 * weg. Ein längerer Ort passt nicht in `StellenOrt.label` und würde beim Speichern die ganze Mail scheitern lassen, die
 * dann alle 30 Minuten erneut scheiterte. Erkennt die Mail sonst keine Stelle, landet sie unter „nicht erkannt“.
 */
final class LinkedinMail
{
    /** Länge der Spalte `StellenOrt.label`, in Zeichen */
    public const int MAX_ORT_ZEICHEN = 255;

    private const string LINK_ZEILE = '/^Jobangebot ansehen:\s*(\S+)\s*$/u';

    /** Zeilen in einem Block, die nicht zu Titel, Firma oder Ort gehören */
    private const array ZUSATZZEILEN = ['Mit Lebenslauf und Profil bewerben'];

    /**
     * Ob eine Mail von LinkedIn kommt, nach der Domain des Absenders.
     */
    public static function istVon(string $absender): bool
    {
        return 1 === preg_match('/@(?:[a-z0-9-]+\.)*linkedin\.com$/', mb_strtolower(trim($absender)));
    }

    /**
     * @return list<AngabenAusMail> die Stellen in der Reihenfolge der Mail, jede höchstens einmal
     */
    public static function stellen(string $text): array
    {
        $zeilen = preg_split('/\R/u', $text) ?: [];
        $stellen = [];
        foreach ($zeilen as $i => $zeile) {
            if (1 !== preg_match(self::LINK_ZEILE, trim($zeile), $treffer)) {
                continue;
            }
            $externeId = self::stellenId($treffer[1]);
            if (null === $externeId || isset($stellen[$externeId])) {
                continue;
            }
            $block = self::blockDavor($zeilen, $i);
            if (3 !== \count($block)) {
                continue;
            }
            [$titel, $firma, $ort] = $block;
            if (mb_strlen($ort) > self::MAX_ORT_ZEICHEN) {
                continue;
            }
            $stellen[$externeId] = new AngabenAusMail($titel, $firma, $ort, 'https://www.linkedin.com/jobs/view/'.$externeId.'/', $externeId);
        }

        return array_values($stellen);
    }

    /**
     * Die ID der Stelle aus einem Link wie `https://www.linkedin.com/comm/jobs/view/123/?trackingId=…`; null, wenn der
     * Link nicht per https auf LinkedIn auf eine Stelle zeigt.
     */
    private static function stellenId(string $link): ?string
    {
        $teile = parse_url($link);
        if (false === $teile || 'https' !== ($teile['scheme'] ?? null) || isset($teile['user']) || isset($teile['port'])) {
            return null;
        }
        $host = mb_strtolower($teile['host'] ?? '');
        if ('linkedin.com' !== $host && !str_ends_with($host, '.linkedin.com')) {
            return null;
        }
        if (1 !== preg_match('#^(?:/comm)?/jobs/view/(\d{1,20})/?$#', $teile['path'] ?? '', $treffer)) {
            return null;
        }

        return $treffer[1];
    }

    /**
     * Die nicht leeren Zeilen direkt vor der Link-Zeile bis zur nächsten leeren, ohne Zusatzzeilen.
     *
     * @param array<int, string> $zeilen
     *
     * @return list<string>
     */
    private static function blockDavor(array $zeilen, int $linkZeile): array
    {
        $block = [];
        for ($i = $linkZeile - 1; $i >= 0; --$i) {
            $zeile = trim($zeilen[$i]);
            if ('' === $zeile) {
                break;
            }
            if (!\in_array($zeile, self::ZUSATZZEILEN, true)) {
                array_unshift($block, $zeile);
            }
        }

        return $block;
    }
}
