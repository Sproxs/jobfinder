<?php

declare(strict_types=1);

namespace App\Service\AlertMail;

use App\Service\Zuordnung\Normalisierung;

/**
 * Liest die Stellen aus dem Text einer StepStone-Mail (Konzept § 4.3, #252), geprüft an Job-Alerts von
 * `info@jobagent.stepstone.de`. Im Textteil steht jede Stelle als Block: Titel, Link, Firma, Ort, danach (nach
 * höchstens einer leeren Zeile) bis zur nächsten leeren Zeile weitere Angaben wie Firmengröße, Anstellungsart,
 * Arbeitszeit und Gehalt. Der Textteil nennt längere Titel als der HTML-Teil, schneidet sie aber nach etwa 42 Zeichen
 * mit „...“ ab; der Titel bleibt dann so, die Zuordnung behandelt ihn eigens (§ 4.4).
 *
 * - **Link:** Alle Links laufen über `click.stepstone.de` und tragen persönliche Kennungen; ohne Abruf lassen sie sich
 *   nicht kürzen. Der Link bleibt deshalb, wie er ist (`originalLink`), und wird nur verschlüsselt gespeichert (vom PO
 *   am 24.12.2026 entschieden). Zählt nur per `https` auf `stepstone.de` oder eine Subdomain davon, ohne Benutzer und
 *   Port; ein Block mit einem anderen Link wird verworfen, samt Stelle (Annahme aus #252, wie bei LinkedIn; ob die
 *   Stelle stattdessen ohne Link übernommen wird, entscheidet noch der PO, Konzept § 8). Der Server ruft keinen Link ab.
 * - **Kennung:** Die Mails nennen keine Kennung der Stelle, die von Mail zu Mail gleich bleibt (dieselbe Stelle hat in
 *   jeder Mail einen anderen Link). Die Kennung ist deshalb ein Hash aus normalisierter Firma, normalisiertem Titel und
 *   dem Ort; dieselbe Stelle zweimal in einer Mail zählt einmal.
 * - **Orte:** Eine Zeile kann mehrere Orte nennen („Fürstenfeldbruck, Koblenz“) und am Ende abgeschnitten sein
 *   („…, Münche...“); ein abgeschnittener letzter Ort fällt weg, ist er der einzige, bleibt er ohne die Punkte. Ein Ort
 *   über MAX_ORT_ZEICHEN fällt weg (er passt nicht in `StellenOrt.label`), bleibt keiner, der ganze Block.
 *
 * Trennlinien („-----“) zählen als leere Zeilen; ein Link ohne Firma und Ort direkt danach (etwa „Weitere passende Jobs
 * anzeigen“ oder die Links der Willkommensmail) ist kein Block. Erkennt die Mail keine Stelle, landet sie unter „nicht
 * erkannt“.
 */
final class StepstoneMail
{
    /** Länge der Spalte `StellenOrt.label`, in Zeichen */
    public const int MAX_ORT_ZEICHEN = 255;

    private const string ABGESCHNITTEN = '/(?:\.{3}|…)$/u';

    /**
     * Ob eine Mail von StepStone kommt, nach der Domain des Absenders.
     */
    public static function istVon(string $absender): bool
    {
        return 1 === preg_match('/@(?:[a-z0-9-]+\.)*stepstone\.de$/', mb_strtolower(trim($absender)));
    }

    /**
     * @return list<AngabenAusMail> die Stellen in der Reihenfolge der Mail, jede höchstens einmal
     */
    public static function stellen(string $text): array
    {
        $zeilen = array_map(self::bereinigt(...), preg_split('/\R/u', $text) ?: []);
        $normalisierung = new Normalisierung();
        $stellen = [];
        foreach ($zeilen as $i => $zeile) {
            if (!self::istLink($zeile) || !self::istStepstoneLink($zeile)) {
                continue;
            }
            $titel = $zeilen[$i - 1] ?? '';
            $firma = $zeilen[$i + 1] ?? '';
            $ort = $zeilen[$i + 2] ?? '';
            if ('' === $titel || '' === $firma || '' === $ort || self::istLink($titel) || self::istLink($firma) || self::istLink($ort)) {
                continue;
            }
            $orte = self::orte($ort);
            if ([] === $orte) {
                continue;
            }
            $externeId = hash('sha256', implode("\n", [
                $normalisierung->firma($firma),
                $normalisierung->titel($titel),
                mb_strtolower($ort),
            ]));
            if (isset($stellen[$externeId])) {
                continue;
            }

            $ausschnitt = [];
            $gehalt = null;
            foreach (self::angabenDanach($zeilen, $i + 3) as $angabe) {
                if (null === $gehalt && 1 === preg_match('/\d.*€|€.*\d/u', $angabe)) {
                    $gehalt = $angabe;
                } else {
                    $ausschnitt[] = $angabe;
                }
            }

            $stellen[$externeId] = new AngabenAusMail($titel, $firma, $ort, null, $externeId, $orte, $ausschnitt, $gehalt, $zeile);
        }

        return array_values($stellen);
    }

    /**
     * Die Zeile ohne überzählige Leerzeichen; eine Trennlinie („-----“) ohne Buchstaben und Ziffern zählt als leer.
     */
    private static function bereinigt(string $zeile): string
    {
        $zeile = trim((string) preg_replace('/[\s\x{00A0}\x{2007}\x{202F}]+/u', ' ', $zeile));

        return 1 === preg_match('/[\p{L}\p{N}]/u', $zeile) ? $zeile : '';
    }

    private static function istLink(string $zeile): bool
    {
        return 1 === preg_match('#^[a-z][a-z0-9+.-]*://\S+$#i', $zeile);
    }

    /**
     * Ob der Link per https auf StepStone zeigt, ohne Benutzer und Port.
     */
    private static function istStepstoneLink(string $link): bool
    {
        $teile = parse_url($link);
        if (false === $teile || 'https' !== ($teile['scheme'] ?? null) || isset($teile['user']) || isset($teile['port'])) {
            return false;
        }
        $host = mb_strtolower($teile['host'] ?? '');

        return 'stepstone.de' === $host || str_ends_with($host, '.stepstone.de');
    }

    /**
     * @return list<string>
     */
    private static function orte(string $zeile): array
    {
        $teile = array_values(array_filter(array_map(trim(...), explode(',', $zeile)), static fn (string $teil): bool => '' !== $teil));
        $letzter = \count($teile) - 1;
        if ($letzter >= 0 && 1 === preg_match(self::ABGESCHNITTEN, $teile[$letzter])) {
            if ($letzter > 0) {
                array_pop($teile);
            } else {
                $teile[0] = trim((string) preg_replace(self::ABGESCHNITTEN, '', $teile[0]));
            }
        }

        return array_values(array_filter(
            $teile,
            static fn (string $teil): bool => '' !== $teil && mb_strlen($teil) <= self::MAX_ORT_ZEICHEN,
        ));
    }

    /**
     * Die Zeilen nach dem Ort: nach höchstens einer leeren Zeile bis zur nächsten leeren oder bis vor den Titel des
     * nächsten Blocks.
     *
     * @param array<int, string> $zeilen
     *
     * @return list<string>
     */
    private static function angabenDanach(array $zeilen, int $ab): array
    {
        if ('' === ($zeilen[$ab] ?? '') && '' !== ($zeilen[$ab + 1] ?? '')) {
            ++$ab;
        }
        $angaben = [];
        for ($i = $ab; '' !== ($zeilen[$i] ?? ''); ++$i) {
            if (self::istLink($zeilen[$i]) || self::istLink($zeilen[$i + 1] ?? '')) {
                break;
            }
            $angaben[] = $zeilen[$i];
        }

        return $angaben;
    }
}
