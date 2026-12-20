<?php

declare(strict_types=1);

namespace App\Service\Arbeitnow;

use App\Entity\Anzeige;
use App\Entity\Arbeitsmodell;
use App\Service\StelleHinzufuegen\Seitentext;
use App\Service\Zuordnung\NormalisierteAnzeige;
use App\Service\Zuordnung\NormalisierterOrt;

/**
 * Übersetzt eine Anzeige aus dem Arbeitnow-Feed in das gemeinsame Schema der Quellen (Konzept § 3 Schritt 2, § 4.3
 * „Arbeitnow“; docs/quellen.md).
 *
 * - Die Beschreibung kommt als HTML und wird Markdown (wie der Text einer Seite bei „Stelle per URL“, Seitentext);
 *   das HTML bleibt nur in den Rohdaten. Manche Anzeigen liefern das HTML noch einmal als Entitäten kodiert
 *   (`&lt;p&gt;…`, dahinter ein echter Absatz von Arbeitnow); beginnt die Beschreibung so, wird sie vorher einmal
 *   dekodiert.
 * - `remote: true` → Arbeitsmodell „remote“, sonst unbekannt.
 * - Orte aus `location`, mehrere getrennt durch „;“, ohne Koordinaten (geocodiert wird danach, weltweit). Teile, die
 *   nur Remote-Arbeit nennen („Remote“, „Homeoffice“, „Poste à distance“ …, PLATZHALTER), sind kein Ort und fallen weg.
 * - Gehalt, Branche und Vermittler-Flags gibt es nicht (unbekannt).
 *
 * Ohne Ort und nicht remote wird die Anzeige verworfen (ADR 0003), auch wenn `location` nur Platzhalter nennt. Ebenso
 * verworfen wird eine Anzeige, deren `slug` oder ein Teil von `location` länger als MAX_ZEICHEN ist: Beide kommen als
 * Freitext von außen, und ein zu langer Wert würde beim Speichern den ganzen Lauf abbrechen.
 */
final readonly class ArbeitnowNormalisierung
{
    public const string QUELLE = Anzeige::QUELLE_ARBEITNOW;

    /** Länge der Spalten `Anzeige.externeId` und `StellenOrt.label`, in Zeichen */
    public const int MAX_ZEICHEN = 255;

    /**
     * Ein ganzer Teil von `location`, der nur Remote-Arbeit nennt statt eines Orts (in den echten Antworten „Remote“,
     * „Homeoffice“, „Remote job“, „Poste à distance“), ohne Groß/klein, optional mit Zusatz in Klammern („Remote (EU)“).
     */
    private const string PLATZHALTER = '/^(?:100\s*%\s*|fully\s+|full\s+)?(?:remote|home[\s-]?office|work\s+from\s+home|wfh|anywhere|t[ée]l[ée]travail|poste\s+[àa]\s+distance|mobiles\s+arbeiten)(?:\s+(?:job|work|only|first|möglich))?(?:\s*\([^)]*\))?$/iu';

    /**
     * @param array<mixed> $eintrag eine Anzeige aus `data` des Feeds
     *
     * @throws UnbrauchbareArbeitnowAnzeige ohne `slug`, Firma oder Titel, ohne Ort und nicht remote, oder mit `slug`
     *                                      oder Ort über MAX_ZEICHEN
     */
    public function normalisieren(array $eintrag): NormalisierteAnzeige
    {
        $slug = self::text($eintrag['slug'] ?? null)
            ?? throw new UnbrauchbareArbeitnowAnzeige('Anzeige ohne slug');
        if (mb_strlen($slug) > self::MAX_ZEICHEN) {
            throw new UnbrauchbareArbeitnowAnzeige(\sprintf('slug länger als %d Zeichen: %s…', self::MAX_ZEICHEN, mb_substr($slug, 0, 80)));
        }
        $firma = self::text($eintrag['company_name'] ?? null)
            ?? throw new UnbrauchbareArbeitnowAnzeige($slug.': ohne Firma');
        $titel = self::text($eintrag['title'] ?? null)
            ?? throw new UnbrauchbareArbeitnowAnzeige($slug.': ohne Titel');

        $remote = true === ($eintrag['remote'] ?? null);
        $orte = self::orte($eintrag['location'] ?? null);
        foreach ($orte as $ort) {
            if (mb_strlen($ort->label) > self::MAX_ZEICHEN) {
                throw new UnbrauchbareArbeitnowAnzeige(\sprintf('%s: Ort länger als %d Zeichen', $slug, self::MAX_ZEICHEN));
            }
        }
        if ([] === $orte && !$remote) {
            throw new UnbrauchbareArbeitnowAnzeige($slug.': ohne Ort und nicht remote');
        }

        $html = self::text($eintrag['description'] ?? null);
        $beschreibung = null === $html ? '' : Seitentext::ausHtml(self::entitaetenKodiertesHtmlLesbar($html), 'UTF-8');

        return new NormalisierteAnzeige(
            quelle: self::QUELLE,
            externeId: $slug,
            firma: $firma,
            titel: $titel,
            orte: $orte,
            url: self::text($eintrag['url'] ?? null),
            rohdaten: ['eintrag' => $eintrag],
            veroeffentlichtAm: self::erstelltAm($eintrag),
            beschreibung: '' === $beschreibung ? null : $beschreibung,
            arbeitsmodell: $remote ? Arbeitsmodell::Remote : Arbeitsmodell::Unbekannt,
        );
    }

    /**
     * `created_at` (Unix-Zeit) eines Eintrags; null, wenn es fehlt oder keine ganze Zahl ist. Danach richtet sich
     * auch, wie weit der Lauf blättert.
     *
     * @param array<mixed> $eintrag
     */
    public static function erstelltAm(array $eintrag): ?\DateTimeImmutable
    {
        $zeit = $eintrag['created_at'] ?? null;
        if (!\is_int($zeit)) {
            return null;
        }

        return new \DateTimeImmutable('@'.$zeit)->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }

    /**
     * Dekodiert HTML, das als Entitäten kodiert ist (beginnt mit `&lt;`), einmal; anderes HTML bleibt unverändert,
     * damit Text wie „&lt; 50“ in echtem HTML stehen bleibt.
     */
    private static function entitaetenKodiertesHtmlLesbar(string $html): string
    {
        return str_starts_with($html, '&lt;') ? html_entity_decode($html, \ENT_QUOTES | \ENT_HTML5, 'UTF-8') : $html;
    }

    /**
     * @return list<NormalisierterOrt>
     */
    private static function orte(mixed $location): array
    {
        if (!\is_string($location)) {
            return [];
        }

        $orte = [];
        foreach (explode(';', $location) as $label) {
            $label = trim((string) preg_replace('/\s+/u', ' ', $label));
            if ('' !== $label && 1 !== preg_match(self::PLATZHALTER, $label)) {
                $orte[$label] = new NormalisierterOrt($label);
            }
        }

        return array_values($orte);
    }

    /**
     * Der Wert, wenn er eine nicht leere Zeichenkette ist (getrimmt), sonst null.
     */
    private static function text(mixed $wert): ?string
    {
        return \is_string($wert) && '' !== trim($wert) ? trim($wert) : null;
    }
}
