<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

use App\Service\StelleHinzufuegen\AbgerufeneSeite;
use App\Service\StelleHinzufuegen\Seitentext;

/**
 * Der Text einer abgerufenen Seite für die Suche nach der Bewerbungsadresse (#363, Konzept § 4.12), für die
 * Originalanzeige und die Webseite der Firma. Anders als der Seitentext („Stelle per URL“, der unverändert bleibt) liest
 * er die ganze Seite:
 *
 * - auch Fuß, Navigation, Formulare, Knöpfe und `noscript`; draußen bleiben Skripte, Stile, eingebettete Inhalte und
 *   versteckte Teile (Attribut `hidden`, `display:none` oder `visibility:hidden` direkt am Element);
 * - `mailto:`-Links stehen mit ihrem Ziel da: „Linktext (adresse)“, wenn der Linktext die Adresse nicht schon nennt.
 *   Links mit vorgegebenem Text (`body=`) sind Links zum Teilen der Stelle und stehen als Markdown-Link da, damit die
 *   festen Regeln sie wie im Anzeigentext erkennen (Leerraum und Klammern im Ziel kodiert); Links ohne Empfänger bleiben bloßer Linktext;
 * - Links und Knöpfe zum Teilen (mit „teilen“, „weiterempfehlen“, „share“ im Text oder `body=` im Ziel) stehen mit ihrer
 *   Adresse in einer eigenen Zeile, damit sie die Einordnung benachbarter Adressen nicht färben;
 * - zwischen Nachbar-Elementen ohne Leerraum dazwischen steht ein Leerzeichen;
 * - Adressen hinter dem Spamschutz von Cloudflare (`data-cfemail`, `/cdn-cgi/l/email-protection#…`) werden
 *   entschlüsselt. Skripte führt der Jobfinder nicht aus.
 *
 * Überschriften, Listen, Absätze und Tabellen werden wie im Seitentext zu Markdown, damit die festen Regeln Sätze,
 * Überschriften und Blöcke gleich sehen. Der Seitentitel steht davor, wenn die Seite keine `h1` hat (wie im
 * Seitentext); für den Firmennamen zählt er immer (titel).
 */
final readonly class Adresstext
{
    /** Unter so vielen Zeichen gilt eine Seite als nicht lesbar (wie bei „Stelle per URL“) */
    public const int MIN_TEXT = 200;

    /** Elemente, deren Inhalt man auf der Seite nicht liest */
    private const array WEG = [
        'script', 'style', 'template', 'svg', 'math', 'iframe', 'object', 'embed', 'canvas', 'audio', 'video',
        'select', 'input', 'textarea', 'head', 'dialog:not([open])',
    ];

    /** Elemente, die als eigener Absatz stehen (wie im Seitentext, dazu die, die der Seitentext weglässt) */
    private const array ABSATZ = [
        'p', 'div', 'section', 'article', 'main', 'header', 'aside', 'ul', 'ol', 'dl', 'blockquote', 'pre',
        'figure', 'figcaption', 'address', 'table', 'details', 'summary', 'center', 'hr', 'nav', 'footer', 'form',
        'noscript', 'dialog', 'fieldset', 'legend',
    ];

    private const string LEERRAUM = '/[\s\x{00A0}\x{2000}-\x{200B}\x{202F}\x{205F}\x{3000}]+/u';

    private const string VERSTECKT = '/(?:^|;)\s*(?:display\s*:\s*none|visibility\s*:\s*hidden)\s*(?:!important\s*)?(?:;|$)/i';

    private const string ADRESSE = '/^[\p{L}\p{N}._%+-]+@[\p{L}\p{N}-]+(?:\.[\p{L}\p{N}-]+)*\.\p{L}{2,}$/u';

    public function __construct(
        /** Der Text für die festen Regeln */
        public string $text,
        /** Der Seitentitel (`title`), leer ohne */
        public string $titel = '',
    ) {
    }

    public static function aus(AbgerufeneSeite $seite): self
    {
        if ('text/plain' === $seite->inhaltstyp) {
            return new self(Seitentext::ausText($seite->inhalt, $seite->zeichensatz));
        }

        return self::ausHtml($seite->inhalt, $seite->zeichensatz);
    }

    public static function ausHtml(string $html, ?string $zeichensatz = null): self
    {
        $dokument = self::dokument($html, $zeichensatz);
        $titel = trim((string) preg_replace(self::LEERRAUM, ' ', $dokument->title));

        $weg = implode(', ', [...self::WEG, '[hidden]']);
        foreach ($dokument->querySelectorAll($weg.', [style]') as $element) {
            if ($element->matches($weg) || 1 === preg_match(self::VERSTECKT, (string) $element->getAttribute('style'))) {
                $element->remove();
            }
        }

        $text = '';
        if (null !== $dokument->body) {
            self::knotenLesen($dokument->body, $text);
        }
        $text = self::aufraeumen($text);

        if ('' !== $titel && null === $dokument->querySelector('h1')) {
            $text = '' === $text ? '# '.$titel : '# '.$titel."\n\n".$text;
        }

        return new self($text, $titel);
    }

    /** Ob die Seite genug Text ergab; sonst heißt sie in der Detailansicht „nicht lesbar“ */
    public function istLesbar(): bool
    {
        return mb_strlen($this->text) >= self::MIN_TEXT;
    }

    /** Text und Titel, für den Firmennamen */
    public function mitTitel(): string
    {
        return '' === $this->titel ? $this->text : $this->titel."\n".$this->text;
    }

    /**
     * Entschlüsselt eine Adresse hinter dem Spamschutz von Cloudflare: das erste Byte ist der Schlüssel, jedes weitere
     * Byte mit ihm verknüpft (XOR) ein Zeichen. Null, wenn keine Mailadresse herauskommt.
     */
    public static function cloudflare(string $hex): ?string
    {
        if (1 !== preg_match('/^(?:[0-9a-f]{2}){2,}$/i', $hex)) {
            return null;
        }
        $bytes = (string) hex2bin($hex);
        $adresse = substr($bytes, 1) ^ str_repeat($bytes[0], \strlen($bytes) - 1);

        return mb_check_encoding($adresse, 'UTF-8') && 1 === preg_match(self::ADRESSE, $adresse) ? $adresse : null;
    }

    private static function dokument(string $html, ?string $zeichensatz): \Dom\HTMLDocument
    {
        if (null !== $zeichensatz) {
            try {
                return \Dom\HTMLDocument::createFromString($html, \LIBXML_NOERROR, $zeichensatz);
            } catch (\ValueError) {
                // Unbekannter Zeichensatz im Header: Die Seite selbst entscheidet.
            }
        }

        return \Dom\HTMLDocument::createFromString($html, \LIBXML_NOERROR);
    }

    private static function knotenLesen(\Dom\Node $knoten, string &$text): void
    {
        foreach ($knoten->childNodes as $kind) {
            if ($kind instanceof \Dom\Text) {
                $text .= preg_replace(self::LEERRAUM, ' ', $kind->data);
            } elseif ($kind instanceof \Dom\Element) {
                // Nachbar-Elemente ohne Leerraum dazwischen („<span>…</span><span>…</span>“) stehen nicht zusammengeschrieben da.
                if ($kind->previousSibling instanceof \Dom\Element) {
                    $text .= ' ';
                }
                self::elementLesen($kind, $text);
            }
        }
    }

    private static function elementLesen(\Dom\Element $element, string &$text): void
    {
        $name = strtolower($element->localName);

        $geschuetzt = $element->getAttribute('data-cfemail');
        if (null !== $geschuetzt) {
            $adresse = self::cloudflare(trim($geschuetzt));
            if (null !== $adresse) {
                $text .= $adresse;

                return;
            }
        }

        // Ein Link oder Knopf zum Teilen steht für sich in einer eigenen Zeile, damit „teilen“ nicht die Einordnung benachbarter
        // Adressen färbt (Regel 3 der Regeln zum Lesen, Mängelliste PR #367).
        if (('a' === $name || 'button' === $name) && self::istZumTeilen($element)) {
            $teilen = '';
            if ('a' !== $name || !self::linkLesen($element, $teilen)) {
                self::knotenLesen($element, $teilen);
            }
            $text .= "\n".$teilen."\n";

            return;
        }

        if ('a' === $name && self::linkLesen($element, $text)) {
            return;
        }

        if ('br' === $name) {
            $text .= "\n";

            return;
        }

        if (1 === preg_match('/^h([1-6])$/', $name, $treffer)) {
            $text .= "\n\n".str_repeat('#', (int) $treffer[1]).' ';
            self::knotenLesen($element, $text);
            $text .= "\n\n";

            return;
        }

        match (true) {
            'li' === $name => $text .= "\n- ",
            'tr' === $name, 'dt' === $name, 'dd' === $name => $text .= "\n",
            ('td' === $name || 'th' === $name) && null !== $element->previousElementSibling => $text .= ' | ',
            \in_array($name, self::ABSATZ, true) => $text .= "\n\n",
            default => null,
        };

        self::knotenLesen($element, $text);

        if (\in_array($name, self::ABSATZ, true)) {
            $text .= "\n\n";
        }
    }

    /**
     * Ein Link oder Knopf zum Teilen der Stelle: „teilen“, „weiterempfehlen“ oder „share“ im Text wie in den festen Regeln,
     * oder ein `mailto:`-Link mit vorgegebenem Text (`body=`).
     */
    private static function istZumTeilen(\Dom\Element $element): bool
    {
        $href = trim((string) $element->getAttribute('href'));

        return 1 === preg_match(Bewerbungsadresssuche::TEILEN, mb_strtolower((string) $element->textContent))
            || 1 === preg_match('/^mailto:[^?]*\?(?:.*&)?body=/is', $href);
    }

    /**
     * Ein Link auf eine Mailadresse (`mailto:` oder der Spamschutz von Cloudflare): Linktext und Ziel. False, wenn der
     * Link keiner ist; dann wird er gelesen wie jedes Element.
     */
    private static function linkLesen(\Dom\Element $link, string &$text): bool
    {
        $href = trim((string) $link->getAttribute('href'));
        $query = '';
        if (1 === preg_match('~/cdn-cgi/l/email-protection#([0-9a-f]+)$~i', $href, $treffer)) {
            $adresse = self::cloudflare($treffer[1]);
            $adressen = null === $adresse ? [] : [$adresse];
        } elseif (1 === preg_match('/^mailto:([^?]*)(?:\?(.*))?$/is', $href, $treffer)) {
            $adressen = array_values(array_filter(
                array_map(static fn (string $adresse): string => trim(rawurldecode($adresse)), explode(',', $treffer[1])),
                static fn (string $adresse): bool => 1 === preg_match(self::ADRESSE, $adresse),
            ));
            $query = $treffer[2] ?? '';
        } else {
            return false;
        }

        $linktext = '';
        self::knotenLesen($link, $linktext);
        $linktext = trim((string) preg_replace(self::LEERRAUM, ' ', $linktext));

        if ([] === $adressen) {
            $text .= $linktext;

            return true;
        }

        // Vorgegebener Text: ein Link zum Teilen der Stelle, als Markdown-Link wie im Anzeigentext (Regel 1 der festen Regeln).
        // Leerraum, Klammern und spitze Klammern im Ziel werden kodiert, sonst fänden die festen Regeln `body=` nicht.
        if (1 === preg_match('/(?:^|&)body=/i', $query)) {
            $query = (string) preg_replace_callback('/[\s()<>\[\]]/u', static fn (array $zeichen): string => rawurlencode($zeichen[0]), $query);
            $text .= '['.('' === $linktext ? $adressen[0] : $linktext).'](mailto:'.implode(',', $adressen).'?'.$query.')';

            return true;
        }

        $fehlend = array_values(array_filter($adressen, static fn (string $adresse): bool => false === mb_stripos($linktext, $adresse)));
        if ([] === $fehlend) {
            $text .= $linktext;
        } elseif ('' === $linktext) {
            $text .= implode(', ', $fehlend);
        } else {
            $text .= $linktext.' ('.implode(', ', $fehlend).')';
        }

        return true;
    }

    /**
     * Leerraum pro Zeile zusammenfassen, Trennpunkte (·, •) am Zeilenrand weg, leere Überschriften und Listenpunkte entfernen, höchstens eine Leerzeile.
     */
    private static function aufraeumen(string $text): string
    {
        $zeilen = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $zeile) {
            $zeile = trim((string) preg_replace(self::LEERRAUM, ' ', $zeile));
            // Trennpunkte am Rand, etwa vor einem Link zum Teilen in eigener Zeile („Datenschutz ·“)
            $zeile = trim((string) preg_replace('/^[·•]\s*|\s*[·•]$/u', '', $zeile));
            if (1 === preg_match('/^(?:#+|-|\|)$/', $zeile)) {
                $zeile = '';
            }
            $zeilen[] = $zeile;
        }

        return trim((string) preg_replace('/\n{3,}/', "\n\n", implode("\n", $zeilen)));
    }
}
