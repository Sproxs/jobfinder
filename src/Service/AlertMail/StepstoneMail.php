<?php

declare(strict_types=1);

namespace App\Service\AlertMail;

use App\Entity\Arbeitsmodell;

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
 * - **Arbeitsmodell** (#293): Nennen die Angaben nach dem Ort „Homeoffice möglich“ als eigene Angabe (etwa
 *   „Homeoffice möglich, Vollzeit“), ist das Arbeitsmodell „Homeoffice möglich“, sonst unbekannt. Die Zeile bleibt im
 *   Ausschnitt.
 *
 * Trennlinien („-----“) zählen als leere Zeilen; ein Link ohne Firma und Ort direkt danach (etwa „Weitere passende Jobs
 * anzeigen“ oder die Links der Willkommensmail) ist kein Block. Erkennt die Mail keine Stelle, landet sie unter „nicht
 * erkannt“.
 *
 * **Nicht gelesen** (#292, GeleseneStellen): Als Stelle zählt ein Link auf StepStone allein in einer Zeile, mit einer
 * Zeile Text davor (Titel) und einer danach (Firma). Lässt sich daraus keine Stelle lesen (etwa ohne Ort), zählt sie als
 * nicht gelesen. „Weitere passende Jobs anzeigen“ und die Links der Fußzeile haben danach keine Zeile Text und zählen
 * nicht, dieselbe Stelle ein zweites Mal auch nicht: Unlesbare Stellen gleicht der Parser über Titel und Firma ab (ohne
 * Groß- und Kleinschreibung), auch mit den gelesenen; eine an anderer Stelle der Mail gelesene zählt nicht.
 *
 * **Einzelvorschlag** (#320): eine Mail mit genau einer Stelle („Dein Profil sticht bei dieser beliebten Stelle hervor“,
 * „Nur wenige Bewerber für diese Stelle“ und andere Betreffe, vom selben Absender). Erkannt an der Zeile „Ich bin
 * interessiert“ mit einem Link auf StepStone allein in der nächsten Zeile; dieser Link ist der Link der Stelle. Darüber
 * steht die Stelle an festen Plätzen, gezählt von der Zeile mit dem Alter der Anzeige („vor 7 Tagen“, auch „vor 1 Tag |
 * 1 Bewerber*in“) nach oben: eine leere Zeile, Gehalt, Arbeitszeit, Anstellungsart, Firmengröße (fehlt eine Angabe,
 * ist ihre Zeile leer), Ort, Firma, eine leere Zeile, Titel. Was zwischen dem Alter und „Ich bin interessiert“ steht
 * („Früh bewerben …“), wird nicht übernommen, das Alter auch nicht. Passt etwas davon nicht (kein Alter, Firma, Ort
 * oder Titel an seinem Platz, Link auf einen anderen Host), ergibt die Mail keine Stelle und landet unter „nicht
 * erkannt“.
 * - **Titel:** Ist er im Text abgeschnitten („...“) und beginnt die versteckte Vorschauzeile am Anfang des HTML-Teils
 *   (`<span style="display: none;">`) genauso, gilt der volle Titel aus der Vorschauzeile; sonst bleibt der aus dem
 *   Text. Die Kennung kommt immer aus dem Titel im Text, wie im Job-Alert.
 * - **Fähigkeiten:** Die Zeile unter „Top-Fähigkeiten“ kommt als „Top-Fähigkeiten: …“ in den Ausschnitt, ohne den
 *   Strich am Ende.
 * - **Beschreibung:** die Absätze danach bis vor „Die vollständige Stellenbeschreibung findest du hier“, als reiner
 *   Text ohne Links (Zeilen nur mit einem Link fallen weg, Links im Text auch). Fehlt diese Zeile, bleibt die Stelle
 *   ohne Beschreibung, weil sich die Fußzeile sonst nicht abgrenzen lässt.
 */
final class StepstoneMail
{
    /** Länge der Spalte `StellenOrt.label`, in Zeichen */
    public const int MAX_ORT_ZEICHEN = 255;

    private const string ABGESCHNITTEN = '/(?:\.{3}|…)$/u';

    /** Die Zeile über dem Link eines Einzelvorschlags (#320) */
    private const string INTERESSIERT = 'ich bin interessiert';

    /** Das Alter der Anzeige in einem Einzelvorschlag, auch mit weiteren Angaben dahinter („vor 1 Tag | 1 Bewerber*in“) */
    private const string ALTER = '/^(?:vor (?:mehr als )?\d+ (?:minuten?|stunden?|tag(?:en)?|wochen?|monat(?:en)?)|heute|gestern|gerade geschaltet)(?:\s*\|.*)?$/iu';

    /** Die Zeile vor der Fußzeile eines Einzelvorschlags; bis dahin reicht die Beschreibung */
    private const string ENDE_BESCHREIBUNG = 'die vollständige stellenbeschreibung findest du hier';

    /** Höchstlänge des vollen Titels aus der Vorschauzeile, in Zeichen; ein längerer gilt nicht */
    private const int MAX_VOLLER_TITEL = 500;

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
    public static function stellen(string $text, ?string $html = null): array
    {
        return self::lesen($text, $html)->stellen;
    }

    /**
     * Die Stellen der Mail und wie viele davon sich nicht lesen ließen.
     *
     * @param string|null $html der HTML-Teil, nur für den vollen Titel eines Einzelvorschlags; wird nicht aufgehoben
     */
    public static function lesen(string $text, ?string $html = null): GeleseneStellen
    {
        $zeilen = array_map(self::bereinigt(...), preg_split('/\R/u', $text) ?: []);
        $interessiert = self::zeileInteressiert($zeilen);
        if (null !== $interessiert) {
            $stelle = self::einzelvorschlag($zeilen, $interessiert, $html);

            return new GeleseneStellen(null === $stelle ? [] : [$stelle], 0);
        }

        $stellen = [];
        $gelesen = [];
        $nichtGelesen = [];
        foreach ($zeilen as $i => $zeile) {
            if (!self::istLink($zeile) || !self::istStepstoneLink($zeile)) {
                continue;
            }
            $titel = $zeilen[$i - 1] ?? '';
            $firma = $zeilen[$i + 1] ?? '';
            if ('' === $titel || '' === $firma || self::istLink($titel) || self::istLink($firma)) {
                // Kein Block einer Stelle, etwa „Weitere passende Jobs anzeigen“
                continue;
            }
            $titelUndFirma = mb_strtolower($titel)."\n".mb_strtolower($firma);
            $angaben = self::angaben($zeilen, $i);
            if (null === $angaben) {
                $nichtGelesen[$titelUndFirma] = true;
                continue;
            }
            $gelesen[$titelUndFirma] = true;
            if (!isset($stellen[$angaben->externeId])) {
                $stellen[$angaben->externeId] = $angaben;
            }
        }

        // Eine unlesbare Stelle zählt je Titel und Firma einmal, und gar nicht, wenn sie anderswo gelesen ist.
        return new GeleseneStellen(array_values($stellen), \count(array_diff_key($nichtGelesen, $gelesen)));
    }

    /**
     * Die Stelle um den Link in Zeile $i; null, wenn der Ort fehlt oder keiner bleibt.
     *
     * @param array<int, string> $zeilen
     */
    private static function angaben(array $zeilen, int $i): ?AngabenAusMail
    {
        $titel = $zeilen[$i - 1];
        $firma = $zeilen[$i + 1];
        $ort = $zeilen[$i + 2] ?? '';
        if ('' === $ort || self::istLink($ort)) {
            return null;
        }
        $orte = self::orte($ort);
        if ([] === $orte) {
            return null;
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

        $arbeitsmodell = array_any($ausschnitt, self::nenntHomeoffice(...)) ? Arbeitsmodell::HomeofficeMoeglich : Arbeitsmodell::Unbekannt;

        return new AngabenAusMail($titel, $firma, $ort, null, AngabenAusMail::kennung($firma, $titel, $ort), $orte, $ausschnitt, $gehalt, $zeilen[$i], $arbeitsmodell);
    }

    /**
     * Die Zeile „Ich bin interessiert“ eines Einzelvorschlags, mit einem Link auf StepStone allein in der nächsten;
     * null, wenn die Mail keine hat.
     *
     * @param array<int, string> $zeilen
     */
    private static function zeileInteressiert(array $zeilen): ?int
    {
        foreach ($zeilen as $i => $zeile) {
            if (self::INTERESSIERT === mb_strtolower($zeile) && self::istLink($zeilen[$i + 1] ?? '')) {
                return $i;
            }
        }

        return null;
    }

    /**
     * Die Stelle eines Einzelvorschlags (#320, siehe Klasse); null, wenn sie sich nicht lesen lässt.
     *
     * @param array<int, string> $zeilen
     */
    private static function einzelvorschlag(array $zeilen, int $interessiert, ?string $html): ?AngabenAusMail
    {
        $link = $zeilen[$interessiert + 1];
        if (!self::istStepstoneLink($link)) {
            return null;
        }
        $alter = null;
        for ($i = $interessiert - 1; $i >= 0; --$i) {
            if (1 === preg_match(self::ALTER, $zeilen[$i])) {
                $alter = $i;
                break;
            }
        }
        if (null === $alter || $alter < 9) {
            return null;
        }

        // Feste Plätze über dem Alter: leer, Gehalt, Arbeitszeit, Anstellungsart, Firmengröße, Ort, Firma, leer, Titel
        $titel = $zeilen[$alter - 9];
        $firma = $zeilen[$alter - 7];
        $ort = $zeilen[$alter - 6];
        if ('' !== $zeilen[$alter - 1] || '' !== $zeilen[$alter - 8] || '' === $titel || '' === $firma || '' === $ort) {
            return null;
        }
        foreach ([$titel, $firma, $ort, ...\array_slice($zeilen, $alter - 5, 4)] as $zeile) {
            if (self::istLink($zeile)) {
                return null;
            }
        }
        $orte = self::orte($ort);
        if ([] === $orte) {
            return null;
        }

        $ausschnitt = [];
        $gehalt = null;
        foreach (array_filter(\array_slice($zeilen, $alter - 5, 4), static fn (string $zeile): bool => '' !== $zeile) as $angabe) {
            if (null === $gehalt && 1 === preg_match('/\d.*€|€.*\d/u', $angabe)) {
                $gehalt = $angabe;
            } else {
                $ausschnitt[] = $angabe;
            }
        }
        $arbeitsmodell = array_any($ausschnitt, self::nenntHomeoffice(...)) ? Arbeitsmodell::HomeofficeMoeglich : Arbeitsmodell::Unbekannt;

        [$faehigkeiten, $ab] = self::faehigkeiten($zeilen, $interessiert + 2);
        if (null !== $faehigkeiten) {
            $ausschnitt[] = 'Top-Fähigkeiten: '.$faehigkeiten;
        }

        return new AngabenAusMail(
            self::vollerTitel($titel, $html),
            $firma,
            $ort,
            null,
            AngabenAusMail::kennung($firma, $titel, $ort),
            $orte,
            $ausschnitt,
            $gehalt,
            $link,
            $arbeitsmodell,
            self::beschreibung($zeilen, $ab),
        );
    }

    /**
     * Die Fähigkeiten unter „Top-Fähigkeiten“ (ohne den Strich am Ende) und die Zeile, ab der die Beschreibung beginnt;
     * ohne „Top-Fähigkeiten“ null und $ab.
     *
     * @param array<int, string> $zeilen
     *
     * @return array{?string, int}
     */
    private static function faehigkeiten(array $zeilen, int $ab): array
    {
        $i = $ab;
        while (isset($zeilen[$i]) && '' === $zeilen[$i]) {
            ++$i;
        }
        if ('top-fähigkeiten' !== mb_strtolower($zeilen[$i] ?? '')) {
            return [null, $ab];
        }

        // Der Absatz unter der Überschrift; „Bei diesem Job kannst du … punkten:“ endet mit einem Doppelpunkt.
        $faehigkeiten = [];
        for (++$i; '' !== ($zeilen[$i] ?? ''); ++$i) {
            if (!str_ends_with($zeilen[$i], ':') && !self::istLink($zeilen[$i])) {
                $faehigkeiten[] = trim((string) preg_replace('/\s*-$/u', '', $zeilen[$i]));
            }
        }
        $faehigkeiten = array_filter($faehigkeiten, static fn (string $zeile): bool => '' !== $zeile);

        return [[] === $faehigkeiten ? null : implode(' - ', $faehigkeiten), $i];
    }

    /**
     * Die Beschreibung ab Zeile $ab bis vor „Die vollständige Stellenbeschreibung findest du hier“, als reiner Text
     * ohne Links, Absätze durch eine leere Zeile getrennt; null ohne diese Zeile oder ohne Text.
     *
     * @param array<int, string> $zeilen
     */
    private static function beschreibung(array $zeilen, int $ab): ?string
    {
        $absaetze = [];
        $absatz = [];
        for ($i = $ab; self::ENDE_BESCHREIBUNG !== mb_strtolower($zeilen[$i] ?? self::ENDE_BESCHREIBUNG); ++$i) {
            $zeile = trim((string) preg_replace(['#[a-z][a-z0-9+.-]*://\S+#i', '/ {2,}/'], ['', ' '], $zeilen[$i]));
            if ('' !== $zeile) {
                $absatz[] = $zeile;
            } elseif ('' === $zeilen[$i] && [] !== $absatz) {
                $absaetze[] = implode("\n", $absatz);
                $absatz = [];
            }
        }
        if (!isset($zeilen[$i])) {
            return null;
        }
        if ([] !== $absatz) {
            $absaetze[] = implode("\n", $absatz);
        }

        return [] === $absaetze ? null : implode("\n\n", $absaetze);
    }

    /**
     * Der volle Titel aus der versteckten Vorschauzeile des HTML-Teils, wenn der Titel im Text abgeschnitten ist und
     * die Vorschauzeile genauso beginnt; sonst der Titel aus dem Text.
     */
    private static function vollerTitel(string $titel, ?string $html): string
    {
        if (null === $html || 1 !== preg_match(self::ABGESCHNITTEN, $titel)) {
            return $titel;
        }
        if (1 !== preg_match('#<span\b[^>]*\bstyle\s*=\s*["\'][^"\']*display\s*:\s*none[^"\']*["\'][^>]*>(.*?)</span>#isu', $html, $treffer)) {
            return $titel;
        }
        $vorschau = self::bereinigt(html_entity_decode(strip_tags($treffer[1]), \ENT_QUOTES | \ENT_HTML5, 'UTF-8'));
        $anfang = rtrim((string) preg_replace(self::ABGESCHNITTEN, '', $titel));
        if ('' === $anfang || mb_strlen($vorschau) > self::MAX_VOLLER_TITEL || mb_strlen($vorschau) <= mb_strlen($anfang) || !str_starts_with($vorschau, $anfang)) {
            return $titel;
        }

        return $vorschau;
    }

    /**
     * Ob eine Zeile der Angaben „Homeoffice möglich“ als eigene, durch Kommas abgetrennte Angabe nennt.
     */
    private static function nenntHomeoffice(string $zeile): bool
    {
        foreach (explode(',', $zeile) as $angabe) {
            if ('homeoffice möglich' === mb_strtolower(trim($angabe))) {
                return true;
            }
        }

        return false;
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
