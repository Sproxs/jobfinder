<?php

declare(strict_types=1);

namespace App\Service\AlertMail;

use App\Entity\Arbeitsmodell;

/**
 * Liest die Stellen aus dem Text einer Indeed-Mail (Konzept § 4.3, #253), geprüft an zwei Arten von Mails:
 *
 * - **Job-Alert** von `donotreply@jobalert.indeed.com` (auch die Bestätigung eines neuen Alerts nennt Stellen): je
 *   Stelle ein Absatz aus Titel, „Firma - Ort“, weiteren Zeilen (Gehalt, Etiketten wie „Schnellbewerbung“, Textausschnitt,
 *   Alter der Anzeige) und zuletzt dem Link allein in einer Zeile. Firma und Ort trennt das letzte „ - “ der Zeile. Das
 *   Alter („Gerade geschaltet“, „Vor 6 Tagen“) fällt weg, es veraltet mit jedem Tag.
 * - **Einzelvorschlag** von `donotreply@match.indeed.com`: ein Absatz mit Titel, Firma und Ort in je einer Zeile, danach
 *   Zeilen wie „Gehalt: …“, „Anstellungsart: …“, „Arbeitsort: …“, optional ein Absatz „Leistungen:“ mit einer Liste,
 *   dann „Job anzeigen: <Link>“.
 *
 * Eine Zeile mit „€“ und einer Ziffer (Alert) oder „Gehalt: …“ (Vorschlag) ist das Gehalt, die übrigen Zeilen sind der
 * Ausschnitt. Die Leistungen stehen als eine Zeile „Leistungen: A, B“ im Ausschnitt.
 *
 * - **Link:** Alle geprüften Links (`de.indeed.com/pagead/…`, `engage.indeed.com`, `cts.indeed.com`) tragen persönliche
 *   Kennungen und keine feste Kennung der Stelle (`jk`); ohne Abruf lassen sie sich nicht kürzen. Der Link bleibt
 *   deshalb, wie er ist (`originalLink`), und wird nur verschlüsselt gespeichert (vom PO am 24.12.2026 entschieden).
 *   Zählt nur per `https` auf `indeed.com` oder eine Subdomain davon, ohne Benutzer und Port; eine Stelle mit einem
 *   anderen Link wird verworfen (Annahme wie bei StepStone, #252; ob sie stattdessen ohne Link übernommen wird,
 *   entscheidet noch der PO, Konzept § 8). Der Server ruft keinen Link ab.
 * - **Kennung:** wie bei StepStone ein Hash aus Firma, Titel und Ort, der Ort aber bereinigt
 *   (AngabenAusMail::kennungMitBereinigtemOrt()); dieselbe Stelle zweimal in einer Mail zählt einmal, der erste Link
 *   zählt.
 * - **Ort:** genau einer je Stelle; einer über MAX_ORT_ZEICHEN (passt nicht in `StellenOrt.label`) verwirft die Stelle.
 * - **Arbeitsmodell** (#293): Ort „Home Office“ oder „Homeoffice“ (dann ist der Ort unbekannt, OrtAusMail) oder eine
 *   Zeile „Arbeitsort: …“, die das Homeoffice nennt, ergeben „Homeoffice möglich“, nicht „remote“: Die geprüfte Mail
 *   nennt als Arbeitsort auch das Büro (vom PO am 26.12.2026 entschieden). Sonst bleibt es unbekannt.
 *
 * Absätze ohne diesen Aufbau (Suchlinks, „Alle Jobs ansehen“, „Profil bearbeiten“ mit dem Namen des Empfängers,
 * Fußzeile) sind keine Stelle. Erkennt die Mail keine Stelle (etwa ein Tipp ohne Stelle), landet sie unter „nicht
 * erkannt“.
 *
 * **Nicht gelesen** (#292, GeleseneStellen): Als Stelle zählt ein Absatz aus mindestens drei Zeilen, dessen letzte ein
 * Link auf Indeed allein ist (Alert), und jede Zeile „Job anzeigen: <Link auf Indeed>“ (Vorschlag). Lässt sich daraus
 * keine Stelle lesen, zählt sie als nicht gelesen; dieselbe Stelle ein zweites Mal zählt nicht. Unlesbare Stellen
 * gleicht der Parser über die Zeilen ihres Absatzes ohne Links ab (ohne Groß- und Kleinschreibung).
 */
final class IndeedMail
{
    /** Länge der Spalte `StellenOrt.label`, in Zeichen */
    public const int MAX_ORT_ZEICHEN = 255;

    /** Alter der Anzeige im Alert, z. B. „Gerade geschaltet“, „Vor 6 Tagen“, „Vor mehr als 30 Tagen“ */
    private const string ALTER = '/^(?:gerade geschaltet|heute|vor (?:mehr als )?\d+\+? (?:minuten?|stunden?|tag(?:en)?))$/iu';

    /**
     * Ob eine Mail von Indeed kommt, nach der Domain des Absenders.
     */
    public static function istVon(string $absender): bool
    {
        return 1 === preg_match('/@(?:[a-z0-9-]+\.)*indeed\.com$/', mb_strtolower(trim($absender)));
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
        $absaetze = self::absaetze($text);
        $stellen = [];
        $nichtGelesen = [];
        foreach ($absaetze as $nr => $absatz) {
            $angaben = self::ausAlert($absatz) ?? self::ausVorschlag($absaetze, $nr);
            if (null === $angaben) {
                if (self::istStelle($absatz)) {
                    $nichtGelesen[self::ohneLinks($absatz)] = true;
                }
            } elseif (!isset($stellen[$angaben->externeId])) {
                $stellen[$angaben->externeId] = $angaben;
            }
        }

        return new GeleseneStellen(array_values($stellen), \count($nichtGelesen));
    }

    /**
     * Die Zeilen des Absatzes ohne Links, zum Abgleich unlesbarer Stellen: Dieselbe Stelle trägt in jeder Nennung einen
     * anderen Link.
     *
     * @param list<string> $absatz
     */
    private static function ohneLinks(array $absatz): string
    {
        return mb_strtolower(implode("\n", array_filter(
            $absatz,
            static fn (string $zeile): bool => 1 !== preg_match('#https?://#i', $zeile),
        )));
    }

    /**
     * Ob der Absatz nach seinem Aufbau eine Stelle nennt: mindestens drei Zeilen mit einem Link auf Indeed allein in der
     * letzten (Alert) oder eine Zeile „Job anzeigen: <Link auf Indeed>“ (Vorschlag).
     *
     * @param list<string> $absatz
     */
    private static function istStelle(array $absatz): bool
    {
        $letzte = $absatz[\count($absatz) - 1] ?? '';
        if (\count($absatz) >= 3 && self::istLink($letzte) && self::istIndeedLink($letzte)) {
            return true;
        }
        foreach ($absatz as $zeile) {
            if (1 === preg_match('/^Job anzeigen: (\S+)$/u', $zeile, $treffer) && self::istIndeedLink($treffer[1])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Eine Stelle aus einem Absatz eines Job-Alerts: Titel, „Firma - Ort“, weitere Zeilen, Link.
     *
     * @param list<string> $absatz
     */
    private static function ausAlert(array $absatz): ?AngabenAusMail
    {
        $link = array_pop($absatz);
        if (\count($absatz) < 2 || null === $link || !self::istLink($link) || !self::istIndeedLink($link)) {
            return null;
        }
        $titel = array_shift($absatz);
        $firmaOrt = (string) array_shift($absatz);
        $trenner = mb_strrpos($firmaOrt, ' - ');
        if (false === $trenner) {
            return null;
        }
        $firma = trim(mb_substr($firmaOrt, 0, $trenner));
        $ort = trim(mb_substr($firmaOrt, $trenner + 3));

        $ausschnitt = [];
        $gehalt = null;
        foreach ($absatz as $zeile) {
            if (self::istLink($zeile) || 1 === preg_match('#https?://#i', $zeile)) {
                return null;
            }
            if (null === $gehalt && 1 === preg_match('/\d.*€|€.*\d/u', $zeile)) {
                $gehalt = $zeile;
            } elseif (1 !== preg_match(self::ALTER, $zeile)) {
                $ausschnitt[] = $zeile;
            }
        }

        return self::angaben($titel, $firma, $ort, $link, $ausschnitt, $gehalt);
    }

    /**
     * Eine Stelle aus einem Einzelvorschlag, wenn der Absatz die Zeile „Job anzeigen: <Link>“ enthält: Rückwärts
     * davon stehen die Absätze mit einer Überschrift wie „Leistungen:“ und davor der Absatz mit Titel, Firma und Ort.
     *
     * @param array<int, list<string>> $absaetze
     */
    private static function ausVorschlag(array $absaetze, int $nr): ?AngabenAusMail
    {
        $link = null;
        foreach ($absaetze[$nr] as $zeile) {
            if (1 === preg_match('/^Job anzeigen: (\S+)$/u', $zeile, $treffer)) {
                $link = $treffer[1];
                break;
            }
        }
        if (null === $link || !self::istLink($link) || !self::istIndeedLink($link)) {
            return null;
        }

        $weitere = [];
        for ($i = $nr - 1; isset($absaetze[$i]) && str_ends_with($absaetze[$i][0], ':') && \count($absaetze[$i]) > 1; --$i) {
            $liste = array_map(static fn (string $zeile): string => trim((string) preg_replace('/^[-•*]\s*/u', '', $zeile)), \array_slice($absaetze[$i], 1));
            array_unshift($weitere, $absaetze[$i][0].' '.implode(', ', $liste));
        }
        $absatz = $absaetze[$i] ?? [];
        if (\count($absatz) < 3) {
            return null;
        }
        [$titel, $firma, $ort] = $absatz;
        $ausschnitt = [];
        $gehalt = null;
        foreach ([...\array_slice($absatz, 3), ...$weitere] as $zeile) {
            if (null === $gehalt && 1 === preg_match('/^Gehalt:\s*(.+)$/u', $zeile, $treffer)) {
                $gehalt = $treffer[1];
            } else {
                $ausschnitt[] = $zeile;
            }
        }
        foreach ([$titel, $firma, $ort, ...$ausschnitt] as $zeile) {
            if (1 === preg_match('#https?://#i', $zeile)) {
                return null;
            }
        }

        return self::angaben($titel, $firma, $ort, $link, $ausschnitt, $gehalt);
    }

    /**
     * @param list<string> $ausschnitt
     */
    private static function angaben(string $titel, string $firma, string $ort, string $link, array $ausschnitt, ?string $gehalt): ?AngabenAusMail
    {
        if ('' === $titel || '' === $firma || '' === $ort || mb_strlen($ort) > self::MAX_ORT_ZEICHEN) {
            return null;
        }

        $homeoffice = OrtAusMail::istHomeoffice($ort) || array_any(
            $ausschnitt,
            static fn (string $zeile): bool => 1 === preg_match('/^Arbeitsort:.*\bhome\s?office\b/iu', $zeile),
        );

        return new AngabenAusMail(
            $titel,
            $firma,
            $ort,
            null,
            AngabenAusMail::kennungMitBereinigtemOrt($firma, $titel, $ort),
            [$ort],
            $ausschnitt,
            $gehalt,
            $link,
            $homeoffice ? Arbeitsmodell::HomeofficeMoeglich : Arbeitsmodell::Unbekannt,
        );
    }

    /**
     * Die Absätze des Texts: je Absatz die nicht leeren Zeilen ohne überzählige Leerzeichen.
     *
     * @return array<int, list<string>>
     */
    private static function absaetze(string $text): array
    {
        $absaetze = [];
        $absatz = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $zeile) {
            $zeile = trim((string) preg_replace('/[\s\x{00A0}\x{2007}\x{202F}]+/u', ' ', $zeile));
            if ('' !== $zeile) {
                $absatz[] = $zeile;
            } elseif ([] !== $absatz) {
                $absaetze[] = $absatz;
                $absatz = [];
            }
        }
        if ([] !== $absatz) {
            $absaetze[] = $absatz;
        }

        return $absaetze;
    }

    private static function istLink(string $zeile): bool
    {
        return 1 === preg_match('#^[a-z][a-z0-9+.-]*://\S+$#i', $zeile);
    }

    /**
     * Ob der Link per https auf Indeed zeigt, ohne Benutzer und Port.
     */
    private static function istIndeedLink(string $link): bool
    {
        $teile = parse_url($link);
        if (false === $teile || 'https' !== ($teile['scheme'] ?? null) || isset($teile['user']) || isset($teile['port'])) {
            return false;
        }
        $host = mb_strtolower($teile['host'] ?? '');

        return 'indeed.com' === $host || str_ends_with($host, '.indeed.com');
    }
}
