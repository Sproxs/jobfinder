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
 * Geprüft auch an echten Job-Alerts (`X-LinkedIn-Template` `email_job_alert_digest_*`, #292): Dort stehen vor der ersten
 * Stelle ohne Leerzeile die Anrede („Hallo …,“) und eine Einleitung („… stellt eine:n … ein. Dies basiert auf Ihrer
 * Benachrichtigung …“); beide fallen weg. Nach dem Ort kann nach einer Leerzeile „Dieses Unternehmen ist aktiv auf
 * Personalsuche.“ folgen; die Zeile fällt wie „Mit Lebenslauf und Profil bewerben“ weg.
 *
 * Ein Block zählt nur mit genau drei Zeilen (Titel, Firma, Ort) und einem Ort bis MAX_ORT_ZEICHEN; ein anderer fällt
 * weg und zählt als nicht gelesen (GeleseneStellen). Ein längerer Ort passt nicht in `StellenOrt.label` und würde beim
 * Speichern die ganze Mail scheitern lassen, die dann alle 30 Minuten erneut scheiterte. Als Stelle zählt jede Zeile
 * „Jobangebot ansehen:“ mit dem Link auf eine Stelle bei LinkedIn; Suchlinks, Links auf andere Hosts und dieselbe
 * Stelle ein zweites Mal zählen nicht. Erkennt die Mail keine Stelle, landet sie unter „nicht erkannt“, liest der
 * Parser nur einen Teil, zusätzlich zu den gelesenen Stellen (AlertPostfachLauf).
 */
final class LinkedinMail
{
    /** Länge der Spalte `StellenOrt.label`, in Zeichen */
    public const int MAX_ORT_ZEICHEN = 255;

    private const string LINK_ZEILE = '/^Jobangebot ansehen:\s*(\S+)\s*$/u';

    /** Zeilen in einem Block, die nicht zu Titel, Firma oder Ort gehören */
    private const array ZUSATZZEILEN = ['Mit Lebenslauf und Profil bewerben', 'Dieses Unternehmen ist aktiv auf Personalsuche.'];

    /** Anrede vor der ersten Stelle eines Job-Alerts, z. B. „Hallo Alex Beispiel,“ */
    private const string ANREDE = '/^(?:Hallo|Guten Tag)\b.*,$/u';

    /** Einleitung nach der Anrede, z. B. „Firma stellt eine:n Titel ein. Dies basiert auf Ihrer Benachrichtigung …“ */
    private const string EINLEITUNG = '/\bstellt eine:n\b|\bDies basiert auf Ihrer Benachrichtigung\b/u';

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
        return self::lesen($text)->stellen;
    }

    /**
     * Die Stellen der Mail und wie viele davon sich nicht lesen ließen.
     */
    public static function lesen(string $text): GeleseneStellen
    {
        $zeilen = preg_split('/\R/u', $text) ?: [];
        $stellen = [];
        $nichtGelesen = [];
        foreach ($zeilen as $i => $zeile) {
            if (1 !== preg_match(self::LINK_ZEILE, trim($zeile), $treffer)) {
                continue;
            }
            $externeId = self::stellenId($treffer[1]);
            if (null === $externeId || isset($stellen[$externeId])) {
                continue;
            }
            $angaben = self::angaben(self::blockDavor($zeilen, $i), $externeId);
            if (null === $angaben) {
                $nichtGelesen[$externeId] = true;
                continue;
            }
            unset($nichtGelesen[$externeId]);
            $stellen[$externeId] = $angaben;
        }

        return new GeleseneStellen(array_values($stellen), \count($nichtGelesen));
    }

    /**
     * Die Stelle aus einem Block; null, wenn er nicht aus Titel, Firma und Ort besteht oder der Ort zu lang ist.
     *
     * @param list<string> $block
     */
    private static function angaben(array $block, string $externeId): ?AngabenAusMail
    {
        if (\count($block) > 3 && 1 === preg_match(self::ANREDE, $block[0])) {
            array_shift($block);
            if (\count($block) > 3 && 1 === preg_match(self::EINLEITUNG, $block[0])) {
                array_shift($block);
            }
        }
        if (3 !== \count($block)) {
            return null;
        }
        [$titel, $firma, $ort] = $block;
        if (mb_strlen($ort) > self::MAX_ORT_ZEICHEN) {
            return null;
        }

        return new AngabenAusMail($titel, $firma, $ort, 'https://www.linkedin.com/jobs/view/'.$externeId.'/', $externeId);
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
     * Die nicht leeren Zeilen direkt vor der Link-Zeile bis zur nächsten leeren, ohne Zusatzzeilen. Leere Zeilen
     * zwischen einer Zusatzzeile und dem Ort beenden den Block nicht.
     *
     * @param array<int, string> $zeilen
     *
     * @return list<string>
     */
    private static function blockDavor(array $zeilen, int $linkZeile): array
    {
        $block = [];
        $zusatz = false;
        for ($i = $linkZeile - 1; $i >= 0; --$i) {
            $zeile = trim($zeilen[$i]);
            if (\in_array($zeile, self::ZUSATZZEILEN, true)) {
                $zusatz = true;
                continue;
            }
            if ('' === $zeile) {
                if ([] === $block && $zusatz) {
                    continue;
                }
                break;
            }
            array_unshift($block, $zeile);
        }

        return $block;
    }
}
