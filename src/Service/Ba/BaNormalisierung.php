<?php

declare(strict_types=1);

namespace App\Service\Ba;

use App\Entity\Arbeitsmodell;
use App\Service\Zuordnung\NormalisierteAnzeige;
use App\Service\Zuordnung\NormalisierterOrt;

/**
 * Übersetzt eine BA-Anzeige (Eintrag der Suche, bei neuen Anzeigen dazu die Details) in das
 * gemeinsame Schema der Quellen (Konzept § 3 Schritt 2, § 4.3; docs/quellen.md).
 *
 * Die Details haben Vorrang; fehlt dort ein Feld, zählt der Eintrag der Suche. Die BA liefert
 * keine Branche, sie bleibt unbekannt.
 */
final readonly class BaNormalisierung
{
    public const string QUELLE = 'ba';

    /** Link zur Anzeige in der Jobbörse, wenn die BA keine `externeURL` liefert */
    private const string JOBBOERSE_URL = 'https://www.arbeitsagentur.de/jobsuche/jobdetail/';

    public function __construct(private BaGehalt $gehalt)
    {
    }

    /**
     * @param array<mixed>      $suche   Eintrag aus `ergebnisliste` der Suche
     * @param array<mixed>|null $details Details der Anzeige; null, wenn keine geholt wurden (bekannte Anzeige)
     *
     * @throws UnbrauchbareBaAnzeige ohne Referenznummer, Firma oder Titel
     */
    public function normalisieren(array $suche, ?array $details): NormalisierteAnzeige
    {
        // Felder der Details überschreiben die der Suche.
        $anzeige = array_replace($suche, $details ?? []);

        $referenznummer = self::text($anzeige['referenznummer'] ?? null)
            ?? throw new UnbrauchbareBaAnzeige('Anzeige ohne Referenznummer');
        $firma = self::text($anzeige['firma'] ?? null)
            ?? throw new UnbrauchbareBaAnzeige($referenznummer.': ohne Firma');
        $titel = self::text($anzeige['stellenangebotsTitel'] ?? null)
            ?? throw new UnbrauchbareBaAnzeige($referenznummer.': ohne Titel');

        $gehalt = $this->gehalt->lesen($anzeige);

        return new NormalisierteAnzeige(
            quelle: self::QUELLE,
            externeId: $referenznummer,
            firma: $firma,
            titel: $titel,
            orte: self::orte($anzeige['stellenlokationen'] ?? null),
            url: self::text($anzeige['externeURL'] ?? null) ?? self::JOBBOERSE_URL.$referenznummer,
            rohdaten: null === $details ? ['suche' => $suche] : ['suche' => $suche, 'details' => $details],
            veroeffentlichtAm: self::veroeffentlichung($anzeige),
            beschreibung: self::text($anzeige['stellenangebotsBeschreibung'] ?? null),
            branche: null,
            arbeitsmodell: true === ($anzeige['homeofficemoeglich'] ?? null) ? Arbeitsmodell::HomeofficeMoeglich : Arbeitsmodell::Unbekannt,
            gehaltMin: $gehalt?->min,
            gehaltMax: $gehalt?->max,
            gehaltHochgerechnet: $gehalt->hochgerechnet ?? false,
            istVermittlerstelle: null === $details ? null : self::vermittlerstelle($details),
        );
    }

    /**
     * Ja, wenn eines der Flags `true` ist; nein, wenn beide `false` sind; sonst unbekannt.
     *
     * @param array<mixed> $details
     */
    private static function vermittlerstelle(array $details): ?bool
    {
        $flags = [
            $details['istArbeitnehmerUeberlassung'] ?? null,
            $details['istPrivateArbeitsvermittlung'] ?? null,
        ];
        if (\in_array(true, $flags, true)) {
            return true;
        }
        if ([false, false] === $flags) {
            return false;
        }

        return null;
    }

    /**
     * Alle `stellenlokationen[]` mit Ortsnamen. Koordinaten nur, wenn Breite und Länge Zahlen sind.
     *
     * @return list<NormalisierterOrt>
     */
    private static function orte(mixed $lokationen): array
    {
        if (!\is_array($lokationen)) {
            return [];
        }

        $orte = [];
        foreach ($lokationen as $lokation) {
            if (!\is_array($lokation)) {
                continue;
            }
            $adresse = $lokation['adresse'] ?? null;
            if (!\is_array($adresse)) {
                continue;
            }
            $label = self::text($adresse['ort'] ?? null);
            if (null === $label) {
                continue;
            }
            $breite = $lokation['breite'] ?? null;
            $laenge = $lokation['laenge'] ?? null;
            $mitKoordinaten = (\is_int($breite) || \is_float($breite)) && (\is_int($laenge) || \is_float($laenge));

            $orte[] = new NormalisierterOrt(
                $label,
                self::text($adresse['plz'] ?? null),
                $mitKoordinaten ? (float) $breite : null,
                $mitKoordinaten ? (float) $laenge : null,
            );
        }

        return $orte;
    }

    /**
     * Erste Veröffentlichung (`datumErsteVeroeffentlichung`), sonst Beginn des aktuellen
     * Veröffentlichungszeitraums. Datum ohne Uhrzeit (`YYYY-MM-DD`).
     *
     * @param array<mixed> $anzeige
     */
    private static function veroeffentlichung(array $anzeige): ?\DateTimeImmutable
    {
        $zeitraum = $anzeige['veroeffentlichungszeitraum'] ?? null;
        $datum = self::text($anzeige['datumErsteVeroeffentlichung'] ?? null)
            ?? (\is_array($zeitraum) ? self::text($zeitraum['von'] ?? null) : null);
        if (null === $datum) {
            return null;
        }

        $geparst = \DateTimeImmutable::createFromFormat('!Y-m-d', $datum);
        if (false === $geparst || $geparst->format('Y-m-d') !== $datum) {
            return null;
        }

        return $geparst;
    }

    /**
     * Der Wert, wenn er eine nicht leere Zeichenkette ist (unverändert), sonst null.
     */
    private static function text(mixed $wert): ?string
    {
        return \is_string($wert) && '' !== trim($wert) ? $wert : null;
    }
}
