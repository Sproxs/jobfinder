<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

use App\Entity\Bewerbungsstand;
use App\Entity\Sichtung;

/**
 * Ob ein Treffer für das automatische Bewerben in Frage kommt (Konzept § 4.12, Ablauf 1; #300 ruft nur für solche die
 * Originalanzeige ab): bei „Neu“ mit Score der aktuellen Bewertung ab der Schwelle, bei „Interessant“ ohne Mindest-Score;
 * nur für Konten, die für das automatische Bewerben freigegeben sind und nicht ruhen (Löschfrist, wartend).
 *
 * Die Schwelle ist vorerst fest der Standard 75; einstellbar wird sie mit #304, ebenso gilt „neue Treffer erst ab dem
 * Einschalten des Versands“ erst mit dem Schalter aus #303 und #304.
 */
final class PassenderTreffer
{
    public const int MINDEST_SCORE = 75;

    /**
     * @param ?int $score Score der aktuellen Bewertung; null = nicht bewertet
     */
    public static function ist(Sichtung $sichtung, ?int $score): bool
    {
        $jobsuchender = $sichtung->getJobsuchender();
        if (!$sichtung->istTreffer() || !$jobsuchender->istAutomatischBewerbenFreigegeben() || $jobsuchender->ruht()) {
            return false;
        }

        return match ($sichtung->getBewerbungsstand()) {
            Bewerbungsstand::Interessant => true,
            Bewerbungsstand::Neu => null !== $score && $score >= self::MINDEST_SCORE,
            default => false,
        };
    }
}
