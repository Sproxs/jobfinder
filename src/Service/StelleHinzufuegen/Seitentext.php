<?php

declare(strict_types=1);

namespace App\Service\StelleHinzufuegen;

/**
 * Macht aus einer abgerufenen Seite lesbaren Text (Konzept § 4.3 „Manuell“, URL), der vorausgefüllt oder ohne
 * API-Key direkt Beschreibung wird. Skripte, Stile, Navigation, Formulare, Fuß und versteckte Teile fallen weg;
 * Überschriften und Listenpunkte werden zu Markdown, Absätze zu Leerzeilen, Tabellenzeilen zu „Zelle | Zelle“.
 * Der Zeichensatz kommt aus dem Content-Type-Header, sonst aus der Seite selbst (HTML5-Parser von PHP).
 */
final class Seitentext
{
    /** Elemente, deren Inhalt nie zur Anzeige gehört */
    private const array WEG = [
        'script', 'style', 'noscript', 'template', 'svg', 'math', 'iframe', 'object', 'embed', 'canvas', 'audio',
        'video', 'nav', 'footer', 'form', 'button', 'select', 'input', 'textarea', 'dialog', 'head',
    ];

    /** Elemente, die als eigener Absatz stehen */
    private const array ABSATZ = [
        'p', 'div', 'section', 'article', 'main', 'header', 'aside', 'ul', 'ol', 'dl', 'blockquote', 'pre',
        'figure', 'figcaption', 'address', 'table', 'details', 'summary', 'center', 'hr',
    ];

    private const string LEERRAUM = '/[\s\x{00A0}\x{2000}-\x{200B}\x{202F}\x{205F}\x{3000}]+/u';

    public static function ausHtml(string $html, ?string $zeichensatz = null): string
    {
        $dokument = self::dokument($html, $zeichensatz);
        $titel = trim((string) preg_replace(self::LEERRAUM, ' ', $dokument->title));

        $weg = implode(', ', [...self::WEG, '[hidden]', '[aria-hidden="true"]']);
        foreach ($dokument->querySelectorAll($weg) as $element) {
            $element->remove();
        }

        $text = '';
        if (null !== $dokument->body) {
            self::knotenLesen($dokument->body, $text);
        }
        $text = self::aufraeumen($text);

        if ('' !== $titel && null === $dokument->querySelector('h1')) {
            $text = '' === $text ? '# '.$titel : '# '.$titel."\n\n".$text;
        }

        return $text;
    }

    /**
     * Einfacher Text (text/plain): nur Zeichensatz und Leerraum werden bereinigt.
     */
    public static function ausText(string $text, ?string $zeichensatz = null): string
    {
        return self::aufraeumen(self::nachUtf8($text, $zeichensatz));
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
                self::elementLesen($kind, $text);
            }
        }
    }

    private static function elementLesen(\Dom\Element $element, string &$text): void
    {
        $name = strtolower($element->localName);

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
     * Leerraum pro Zeile zusammenfassen, leere Überschriften und Listenpunkte entfernen, höchstens eine Leerzeile.
     */
    private static function aufraeumen(string $text): string
    {
        $zeilen = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $zeile) {
            $zeile = trim((string) preg_replace(self::LEERRAUM, ' ', $zeile));
            if (1 === preg_match('/^(?:#+|-|\|)$/', $zeile)) {
                $zeile = '';
            }
            $zeilen[] = $zeile;
        }

        return trim((string) preg_replace('/\n{3,}/', "\n\n", implode("\n", $zeilen)));
    }

    private static function nachUtf8(string $text, ?string $zeichensatz): string
    {
        if (null !== $zeichensatz) {
            try {
                $utf8 = mb_convert_encoding($text, 'UTF-8', $zeichensatz);
                if (false !== $utf8) {
                    return $utf8;
                }
            } catch (\ValueError) {
                // Unbekannter Zeichensatz im Header
            }
        }
        if (mb_check_encoding($text, 'UTF-8')) {
            return $text;
        }

        return (string) mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
    }
}
