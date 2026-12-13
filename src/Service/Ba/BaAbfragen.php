<?php

declare(strict_types=1);

namespace App\Service\Ba;

use App\Entity\Suchprofil;
use App\Repository\SuchprofilRepository;

/**
 * Baut aus den aktiven Suchprofilen aller Jobsuchenden die BA-Abfragen (Konzept § 4.3).
 *
 * Eine Abfrage pro (Suchprofil, Keyword). `wo` ist der Wohnort des Jobsuchenden aus dem Kandidatenprofil,
 * `umkreis` der des Suchprofils. „Nur remote“ fragt deutschlandweit ab, ohne `wo` und `umkreis`. Ohne
 * gefundenen Wohnort (keiner eingetragen oder nicht geocodiert) fragen alle Suchprofile des Jobsuchenden
 * deutschlandweit ab. Identische Abfragen mehrerer Suchprofile oder Jobsuchender werden zusammengelegt.
 */
final readonly class BaAbfragen
{
    public function __construct(private SuchprofilRepository $suchprofile)
    {
    }

    /**
     * @return list<BaAbfrage>
     */
    public function fuerAktiveSuchprofile(): array
    {
        return self::ausSuchprofilen($this->suchprofile->aktive());
    }

    /**
     * Wie fuerAktiveSuchprofile(), dazu pro Abfrage die IDs der Jobsuchenden, aus deren Suchprofilen sie stammt
     * (aufsteigend). Der BA-Lauf merkt sich das (AbfrageHerkunft, #182).
     *
     * @return list<array{abfrage: BaAbfrage, jobsuchende: list<int>}>
     */
    public function fuerAktiveSuchprofileMitHerkunft(): array
    {
        $ergebnis = [];
        foreach ($this->suchprofile->aktive() as $suchprofil) {
            $id = $suchprofil->getJobsuchender()->getId() ?? throw new \LogicException('Ein gespeichertes Suchprofil hat einen gespeicherten Jobsuchenden.');
            foreach ($suchprofil->getKeywords() as $keyword) {
                $abfrage = self::abfrage($suchprofil, $keyword);
                if (null === $abfrage) {
                    continue;
                }
                $ergebnis[$abfrage->schluessel()] ??= ['abfrage' => $abfrage, 'jobsuchende' => []];
                if (!\in_array($id, $ergebnis[$abfrage->schluessel()]['jobsuchende'], true)) {
                    $ergebnis[$abfrage->schluessel()]['jobsuchende'][] = $id;
                }
            }
        }

        return array_values(array_map(static function (array $eintrag): array {
            sort($eintrag['jobsuchende']);

            return $eintrag;
        }, $ergebnis));
    }

    /**
     * Inaktive Suchprofile werden übersprungen. Die Reihenfolge folgt den Suchprofilen und ihren Keywords;
     * von zusammengelegten Abfragen bleibt die erste.
     *
     * @param iterable<Suchprofil> $suchprofile
     *
     * @return list<BaAbfrage>
     */
    public static function ausSuchprofilen(iterable $suchprofile): array
    {
        return array_values(self::nachSchluessel($suchprofile, false));
    }

    /**
     * Die Schlüssel (BaAbfrage::schluessel()) aller Abfragen, die aus diesen Suchprofilen stammen können, auch aus
     * inaktiven: Ein Suchprofil, das gerade nicht abfragt, hat seine Abfrage früher gestellt oder stellt sie
     * wieder, sobald es aktiv ist. Danach richtet sich, welche Abfragen nur aus den Suchprofilen eines Kontos
     * stammen und deren Suchdaten die endgültige Löschung deshalb entfernt (Konzept § 4.1).
     *
     * @param iterable<Suchprofil> $suchprofile
     *
     * @return list<string>
     */
    public static function schluesselAuchInaktiver(iterable $suchprofile): array
    {
        return array_keys(self::nachSchluessel($suchprofile, true));
    }

    /**
     * @param iterable<Suchprofil> $suchprofile
     *
     * @return array<string, BaAbfrage>
     */
    private static function nachSchluessel(iterable $suchprofile, bool $auchInaktive): array
    {
        $abfragen = [];
        foreach ($suchprofile as $suchprofil) {
            if (!$auchInaktive && !$suchprofil->istAktiv()) {
                continue;
            }
            foreach ($suchprofil->getKeywords() as $keyword) {
                $abfrage = self::abfrage($suchprofil, $keyword);
                if (null !== $abfrage) {
                    $abfragen[$abfrage->schluessel()] ??= $abfrage;
                }
            }
        }

        return $abfragen;
    }

    private static function abfrage(Suchprofil $suchprofil, string $keyword): ?BaAbfrage
    {
        if ('' === trim($keyword)) {
            return null;
        }

        $vermittlerAusschliessen = $suchprofil->istVermittlerAusschliessen();
        if (!$suchprofil->getRemoteModus()->hatUmkreis()) {
            return BaAbfrage::deutschlandweit($keyword, $vermittlerAusschliessen);
        }

        $umkreisKm = $suchprofil->getUmkreisKm();
        if (null === $umkreisKm || $umkreisKm <= 0) {
            // Ohne Umkreis darf nur „nur remote“ abfragen; das Formular lässt so ein Suchprofil gar nicht zu.
            return null;
        }

        $jobsuchender = $suchprofil->getJobsuchender();
        $wohnort = $jobsuchender->getWohnortLabel();
        if (null === $wohnort || '' === trim($wohnort) || !$jobsuchender->istWohnortBekannt()) {
            return BaAbfrage::deutschlandweit($keyword, $vermittlerAusschliessen);
        }

        return new BaAbfrage($keyword, $wohnort, $umkreisKm, $vermittlerAusschliessen);
    }
}
