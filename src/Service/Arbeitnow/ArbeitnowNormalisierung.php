<?php

declare(strict_types=1);

namespace App\Service\Arbeitnow;

use App\Entity\Arbeitsmodell;
use App\Service\StelleHinzufuegen\Seitentext;
use App\Service\Zuordnung\NormalisierteAnzeige;
use App\Service\Zuordnung\NormalisierterOrt;

/**
 * Übersetzt eine Anzeige aus dem Arbeitnow-Feed in das gemeinsame Schema der Quellen (Konzept § 3 Schritt 2, § 4.3
 * „Arbeitnow“; docs/quellen.md).
 *
 * - Die Beschreibung kommt als HTML und wird Markdown (wie der Text einer Seite bei „Stelle per URL“, Seitentext);
 *   das HTML bleibt nur in den Rohdaten.
 * - `remote: true` → Arbeitsmodell „remote“, sonst unbekannt.
 * - Orte aus `location`, mehrere getrennt durch „;“, ohne Koordinaten (geocodiert wird danach, weltweit).
 * - Gehalt, Branche und Vermittler-Flags gibt es nicht (unbekannt).
 *
 * Ohne Ort und nicht remote wird die Anzeige verworfen (ADR 0003).
 */
final readonly class ArbeitnowNormalisierung
{
    public const string QUELLE = 'arbeitnow';

    /**
     * @param array<mixed> $eintrag eine Anzeige aus `data` des Feeds
     *
     * @throws UnbrauchbareArbeitnowAnzeige ohne `slug`, Firma oder Titel, oder ohne Ort und nicht remote
     */
    public function normalisieren(array $eintrag): NormalisierteAnzeige
    {
        $slug = self::text($eintrag['slug'] ?? null)
            ?? throw new UnbrauchbareArbeitnowAnzeige('Anzeige ohne slug');
        $firma = self::text($eintrag['company_name'] ?? null)
            ?? throw new UnbrauchbareArbeitnowAnzeige($slug.': ohne Firma');
        $titel = self::text($eintrag['title'] ?? null)
            ?? throw new UnbrauchbareArbeitnowAnzeige($slug.': ohne Titel');

        $remote = true === ($eintrag['remote'] ?? null);
        $orte = self::orte($eintrag['location'] ?? null);
        if ([] === $orte && !$remote) {
            throw new UnbrauchbareArbeitnowAnzeige($slug.': ohne Ort und nicht remote');
        }

        $html = self::text($eintrag['description'] ?? null);
        $beschreibung = null === $html ? '' : Seitentext::ausHtml($html, 'UTF-8');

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
            if ('' !== $label) {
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
