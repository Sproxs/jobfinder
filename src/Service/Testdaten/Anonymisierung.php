<?php

declare(strict_types=1);

namespace App\Service\Testdaten;

/**
 * Ersetzt personenbezogene Daten in echten Antworten, bevor sie als Fixtures ins Repo kommen:
 * Mailadressen, Telefonnummern und Namen von Ansprechpartnern.
 *
 * Heuristisch und eher zu gründlich: Lieber wird einmal eine Zahlenfolge zu viel ersetzt als eine
 * Telefonnummer zu wenig. Namen werden nach „Frau“/„Herr“, nach Bezeichnungen wie „Ansprechpartner“,
 * in Bildnachweisen („Bild …: @ <Name>“, „Foto: <Name>“, „© <Name>“) und in „ich bin <Vorname>“
 * erkannt; jeder so erkannte Name wird danach überall im selben Text ersetzt. Zusätzlich wird jeder
 * häufige deutsche Vorname mit folgendem Nachnamen ersetzt, auch in Firmennamen („Consult Thomas X“).
 * Namen, die nirgends so vorkommen, muss ein Mensch beim Durchsehen finden.
 * Das Ergebnis ist idempotent, ein zweiter Durchlauf ändert nichts mehr.
 */
final class Anonymisierung
{
    public const MAIL = 'kontakt@example.org';
    public const TELEFON = '+49 000 0000000';
    public const VORNAME = 'Erika';
    public const NACHNAME = 'Muster';
    public const NAME = self::VORNAME.' '.self::NACHNAME;

    /** Mindestzahl an Ziffern, ab der eine Zahlenfolge mit Vorwahl als Telefonnummer gilt. */
    private const MIN_ZIFFERN_TELEFON = 7;

    private const MAIL_MUSTER = '/[\p{L}\p{N}._%+-]+@[\p{L}\p{N}-]+(?:\.[\p{L}\p{N}-]+)*\.\p{L}{2,}/u';

    /**
     * Beginnt mit +49, 0049, (0… oder 0, danach Ziffern, Leerraum (auch Zeilenumbrüche), „/“, „-“ und
     * Klammern. Punkte und Doppelpunkte gehören nicht dazu, damit Datumsangaben und Uhrzeiten stehen bleiben.
     */
    private const TELEFON_MUSTER = '/(?<![\p{L}\p{N}+@.\-])(?:(?:\+|00)49|\(0|0)[\d\s\/()\-–]*\d/u';

    /** Gruppen: Anrede, erstes Wort (Vor- oder Nachname), optional Nachname. */
    private const ANREDE_MUSTER = '/\b(Frau|Herr)\s+(?:(?:Dr|Prof)\.\s*)*(\p{Lu}[\p{Ll}\-\p{Lu}]+)(?:\s+(\p{Lu}[\p{Ll}\-\p{Lu}]+))?/u';

    /**
     * Bezeichnung, optional mit Doppelpunkt, Markdown-Sternchen und Leerzeilen, danach zwei bis drei
     * großgeschriebene Wörter in einer Zeile. Gruppen: Bezeichnung, Trenner, Vorname, Nachname(n).
     */
    private const ANSPRECHPARTNER_MUSTER = '/\b(Ansprechpartner(?:in)?|Ansprechperson|Kontaktperson)(\**:?\**[ \t]*(?:\R[ \t]*)*)(?!(?:Frau|Herr)\b)(\p{Lu}[\p{Ll}\-]+)((?:[ \t]+\p{Lu}[\p{Ll}\-]+){1,2})/u';

    /**
     * „Bild in der Anzeige: @ Vorname Nachname“, „Bildnachweis: …“, „Foto: © …“, „© Vorname Nachname“.
     * Gruppen: Einleitung, Vorname, Nachname(n). Wörter mit Großbuchstaben mitten im Wort (GmbH) zählen nicht.
     */
    private const BILDNACHWEIS_MUSTER = '/((?:\b(?:Bild(?:nachweis|quelle|rechte)?|Foto(?:s|nachweis|graf|grafin)?)\b[^:\n]{0,30}:[ \t]*(?:(?:[@©]|\(c\))[ \t]*)?)|(?:©|\(c\))[ \t]*)(\p{Lu}\p{Ll}+)((?:[ \t]+\p{Lu}\p{Ll}+(?:-\p{Lu}\p{Ll}+)*(?![\p{L}\-])){1,2})/u';

    /**
     * Häufige deutsche Vornamen. Ersetzt wird nur zusammen mit einem folgenden großgeschriebenen Wort
     * (dem Nachnamen), ein Vorname allein bleibt stehen. Mehrdeutige Wörter (Kai, Mark, Rose …) fehlen bewusst.
     */
    private const HAEUFIGE_VORNAMEN = [
        'Alexander', 'Andrea', 'Andreas', 'Angelika', 'Anja', 'Anna', 'Anne', 'Annette', 'Antje', 'Barbara',
        'Bernd', 'Birgit', 'Brigitte', 'Carsten', 'Christian', 'Christina', 'Christine', 'Christoph', 'Claudia',
        'Daniel', 'Daniela', 'David', 'Dennis', 'Dieter', 'Dirk', 'Doris', 'Elena', 'Elisabeth', 'Emma', 'Felix',
        'Florian', 'Frank', 'Gabriele', 'Gerhard', 'Hannah', 'Hans', 'Heike', 'Helmut', 'Ingrid', 'Jan', 'Jana',
        'Jens', 'Johanna', 'Johannes', 'Jonas', 'Jörg', 'Julia', 'Jürgen', 'Karin', 'Karl', 'Katharina', 'Kathrin',
        'Katja', 'Kerstin', 'Klaus', 'Kristina', 'Laura', 'Lea', 'Lena', 'Leon', 'Lisa', 'Lukas', 'Manfred',
        'Manuela', 'Marco', 'Maria', 'Marie', 'Marina', 'Markus', 'Martin', 'Martina', 'Matthias', 'Max',
        'Melanie', 'Michael', 'Michaela', 'Monika', 'Nadine', 'Nicole', 'Niklas', 'Nina', 'Oliver', 'Patrick',
        'Paul', 'Peter', 'Petra', 'Philipp', 'Ralf', 'Renate', 'Robert', 'Sabine', 'Sandra', 'Sarah', 'Sebastian',
        'Silke', 'Simon', 'Simone', 'Sophie', 'Stefan', 'Stefanie', 'Stephan', 'Susanne', 'Sven', 'Tanja', 'Thomas',
        'Tim', 'Tobias', 'Torsten', 'Ulrike', 'Ursula', 'Uwe', 'Werner', 'Wolfgang', 'Yvonne',
    ];

    /** „ich bin Anika - …“, „Ich bin Max, …“; nicht „Ich bin Ihr Ansprechpartner“. */
    private const ICH_BIN_MUSTER = '/\b([Ii]ch bin)\s+(\p{Lu}\p{Ll}+)(?=\s*[-–,.!]|\s+(?:und|von|aus|bei)\b)/u';

    /**
     * Anonymisiert alle Zeichenketten in dekodierten JSON-Daten (Arrays und stdClass, beliebig tief).
     * Andere Werte und die Struktur bleiben unverändert.
     */
    public function daten(mixed $daten): mixed
    {
        if (\is_string($daten)) {
            return $this->text($daten);
        }

        if (\is_array($daten)) {
            return array_map($this->daten(...), $daten);
        }

        if ($daten instanceof \stdClass) {
            $ergebnis = new \stdClass();
            // Auch Schlüssel: Facetten der BA zählen z. B. Arbeitgeber mit dem Firmennamen als Schlüssel.
            foreach (get_object_vars($daten) as $schluessel => $wert) {
                $ergebnis->{$this->text((string) $schluessel)} = $this->daten($wert);
            }

            return $ergebnis;
        }

        return $daten;
    }

    public function text(string $text): string
    {
        $text = (string) preg_replace(self::MAIL_MUSTER, self::MAIL, $text);
        $text = (string) preg_replace_callback(self::TELEFON_MUSTER, self::telefon(...), $text);

        [$vornamen, $nachnamen] = self::namenFinden($text);

        $text = (string) preg_replace(self::ANREDE_MUSTER, '$1 '.self::NACHNAME, $text);
        $text = (string) preg_replace(self::ANSPRECHPARTNER_MUSTER, '$1$2'.self::NAME, $text);
        $text = (string) preg_replace(self::ICH_BIN_MUSTER, '$1 '.self::VORNAME, $text);
        $text = (string) preg_replace(self::BILDNACHWEIS_MUSTER, '$1'.self::NAME, $text);

        foreach ($vornamen as $vorname) {
            // Vorname allein → Platzhalter-Vorname; Vorname mit folgendem Nachnamen → ganzer Platzhalter-Name
            $text = (string) preg_replace_callback(
                '/\b'.preg_quote($vorname, '/').'\b([ \t]+\p{Lu}[\p{Ll}\-]+\b)?/u',
                static fn (array $treffer): string => isset($treffer[1]) ? self::NAME : self::VORNAME,
                $text,
            );
        }
        foreach ($nachnamen as $nachname) {
            $text = (string) preg_replace('/\b'.preg_quote($nachname, '/').'\b/u', self::NACHNAME, $text);
        }

        return (string) preg_replace(self::vornameMitNachnameMuster(), self::NAME, $text);
    }

    /** Häufiger Vorname, Leerraum, großgeschriebener Nachname (auch mit Bindestrich), kein Teil eines längeren Worts. */
    private static function vornameMitNachnameMuster(): string
    {
        $vornamen = implode('|', array_map(static fn (string $v): string => preg_quote($v, '/'), self::HAEUFIGE_VORNAMEN));

        return '/(?<![\p{L}\-])(?:'.$vornamen.')[ \t]+\p{Lu}\p{Ll}+(?:-\p{Lu}\p{Ll}+)*(?![\p{L}\-])/u';
    }

    /**
     * @return array{list<string>, list<string>} erkannte Vor- und Nachnamen, ohne die Platzhalter
     */
    private static function namenFinden(string $text): array
    {
        $vornamen = [];
        $nachnamen = [];

        preg_match_all(self::ANREDE_MUSTER, $text, $treffer, \PREG_SET_ORDER | \PREG_UNMATCHED_AS_NULL);
        foreach ($treffer as $t) {
            if (null !== ($t[3] ?? null)) {
                $vornamen[] = (string) $t[2];
                $nachnamen[] = $t[3];
            } else {
                $nachnamen[] = (string) $t[2];
            }
        }

        preg_match_all(self::ANSPRECHPARTNER_MUSTER, $text, $treffer, \PREG_SET_ORDER);
        foreach ($treffer as $t) {
            $vornamen[] = $t[3];
            array_push($nachnamen, ...(preg_split('/[ \t]+/', trim($t[4])) ?: []));
        }

        preg_match_all(self::BILDNACHWEIS_MUSTER, $text, $treffer, \PREG_SET_ORDER);
        foreach ($treffer as $t) {
            $vornamen[] = $t[2];
            array_push($nachnamen, ...(preg_split('/[ \t]+/', trim($t[3])) ?: []));
        }

        preg_match_all(self::ICH_BIN_MUSTER, $text, $treffer, \PREG_SET_ORDER);
        foreach ($treffer as $t) {
            $vornamen[] = $t[2];
        }

        return [self::ohnePlatzhalter($vornamen), self::ohnePlatzhalter($nachnamen)];
    }

    /**
     * @param list<string> $namen
     *
     * @return list<string>
     */
    private static function ohnePlatzhalter(array $namen): array
    {
        return array_values(array_unique(array_filter(
            $namen,
            static fn (string $name): bool => self::VORNAME !== $name && self::NACHNAME !== $name,
        )));
    }

    /**
     * @param array<int|string, string> $treffer
     */
    private static function telefon(array $treffer): string
    {
        $nummer = $treffer[0];
        if (self::TELEFON === $nummer || preg_match_all('/\d/', $nummer) < self::MIN_ZIFFERN_TELEFON) {
            return $nummer;
        }

        return self::TELEFON;
    }
}
