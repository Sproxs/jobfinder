<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

use App\Entity\Bewerbungsstand;
use App\Entity\Sichtung;

/**
 * Ob ein Treffer für das automatische Bewerben in Frage kommt (Konzept § 4.12, Ablauf 1; #300 ruft nur für solche die
 * Originalanzeige ab): bei „Neu“ und „Gemerkt“ (gespeichert `interessant`) mit Score der aktuellen Bewertung ab der
 * Schwelle, mit Wunsch „Bewerben“ ohne Mindest-Score (#344); nie, wenn „Stoppen“ oder „Verwerfen“ die Bewerbung
 * angehalten hat, bis der Jobsuchende „Bewerben“ tippt. Nur für Konten, die für das automatische Bewerben freigegeben
 * sind und nicht ruhen (Löschfrist, wartend).
 *
 * Die Schwelle stellt der Jobsuchende ein (Standard 75, #304). Dass ein Treffer von vor dem Einschalten des Versands
 * erst mit Bewerbungsadresse vorbereitet wird (#325), prüft die Auswahl (Bewerbungsauswahl::kommtInFrage()), nicht diese
 * Klasse; die Originalanzeige wird auch für ältere passende Treffer abgerufen.
 */
final class PassenderTreffer
{
    /**
     * @param ?int $score Score der aktuellen Bewertung; null = nicht bewertet
     */
    public static function ist(Sichtung $sichtung, ?int $score): bool
    {
        $jobsuchender = $sichtung->getJobsuchender();
        if (!$sichtung->istTreffer() || !$jobsuchender->istAutomatischBewerbenFreigegeben() || $jobsuchender->ruht()
            || $sichtung->istBewerbungGestoppt()
            || !\in_array($sichtung->getBewerbungsstand(), [Bewerbungsstand::Neu, Bewerbungsstand::Interessant], true)) {
            return false;
        }

        return $sichtung->istBewerbenGewuenscht() || (null !== $score && $score >= $jobsuchender->getBewerbungSchwelle());
    }
}
