<?php

declare(strict_types=1);

namespace App\Markdown;

/**
 * Macht aus reinem Text Markdown, das genau diesen Text zeigt (#320): Kein Zeichen der Vorlage wird zu einer Auszeichnung,
 * weder Überschrift, Liste, Zitat, Hervorhebung, Code noch Link. HTML zeigt der Filter `markdown_to_html` ohnehin als
 * Text (`html_input: escape`); maskiert wird hier nur, was in CommonMark sonst etwas bedeutet.
 *
 * Maskiert wird so sparsam wie möglich, weil die Prüfungen auf dem Text der Stelle (Keywords, Vermittler-Textmuster,
 * Bewerbungsadressen) diesen Text lesen: Adressen wie `vor_name@firma.de` oder `name[at]firma[dot]de` bleiben, wie sie
 * sind. Unterstriche mitten im Wort, eckige Klammern ohne folgende Klammer und Zeichen mitten in der Zeile, die nur am
 * Zeilenanfang wirken, bleiben deshalb unmaskiert.
 *
 * Zeilenumbrüche bleiben Zeilenumbrüche (der Filter zeigt sie als `<br>`), leere Zeilen trennen Absätze. Leerraum am
 * Zeilenanfang fällt weg, sonst würde eine eingerückte Zeile zu Code.
 */
final class Klartext
{
    public static function alsMarkdown(string $text): string
    {
        $zeilen = preg_split('/\R/u', $text) ?: [];

        return implode("\n", array_map(self::zeile(...), $zeilen));
    }

    /**
     * Eine Zeile als Markdown, ohne Leerraum am Anfang und am Ende (zwei Leerzeichen am Ende wären ein harter Umbruch).
     */
    public static function zeile(string $zeile): string
    {
        $zeile = trim($zeile);
        if ('' === $zeile) {
            return '';
        }

        // Ein Backslash vor einem Satzzeichen oder am Zeilenende wäre selbst eine Maskierung oder ein harter Umbruch.
        $zeile = (string) preg_replace('/\\\\(?=[[:punct:]]|$)/u', '\\\\\\\\', $zeile);
        // Hervorhebung, Code und automatische Links (<https://…>, <name@firma.de>)
        $zeile = (string) preg_replace('/([*`<])/u', '\\\\$1', $zeile);
        // Unterstriche wirken nur, wenn nicht auf beiden Seiten ein Buchstabe oder eine Ziffer steht.
        $zeile = (string) preg_replace('/(?<![\p{L}\p{N}])_|_(?![\p{L}\p{N}])/u', '\\\\_', $zeile);
        // Links und Linkverweise: „[Text](Ziel)“, „[Text][Name]“, „[Name]: Ziel“
        $zeile = (string) preg_replace('/\](?=[(\[:])/u', '\\\\]', $zeile);
        // Benannte und numerische Zeichenreferenzen wie „&amp;“ oder „&#64;“
        $zeile = (string) preg_replace('/&(?=#?[A-Za-z0-9]+;)/u', '\\\\&', $zeile);

        // Am Zeilenanfang: Überschrift, Zitat, Aufzählung, nummerierte Liste, Codeblock, Unterstreichung einer
        // Überschrift. Nur, wo CommonMark sie erkennt: „61.000 €“ oder „+49 89 …“ bleiben, wie sie sind.
        if (1 === preg_match('/^(\d{1,9})([.)])(?=\s|$)/u', $zeile, $treffer)) {
            return $treffer[1].'\\'.substr($zeile, \strlen($treffer[1]));
        }

        return (string) preg_replace('/^(?:(?=#{1,6}(?:\s|$))|(?=[-+](?:\s|$))|(?=>)|(?=~{3,})|(?=[=-]+$))/u', '\\\\', $zeile);
    }
}
