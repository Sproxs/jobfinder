<?php

declare(strict_types=1);

namespace App\Service\AutomatischeBewerbung;

use App\Entity\Kandidatenprofil;
use App\Entity\Stelle;
use App\Service\Anschreiben\Anschreibeneingabe;

/**
 * Baut die Eingaben für Schreiben und Prüfen einer automatischen Bewerbung (Konzept § 4.12, #302). Es gehen nur die
 * Daten an das LLM, die Konzept § 4.6 („Datenschutz“) nennt: Lebenslauf, Prioritäten, Stelle und beim Schreiben das
 * Musteranschreiben, dazu Gehaltswunsch und Startdatum nur, wenn die Anzeige danach fragt; beim Prüfen der Mailtext.
 * Ansprechpartner, Notizen und Dokumente gehen nicht mit. Die Texte stehen in Tags, damit das LLM Daten und Anweisungen
 * auseinanderhalten kann.
 */
final readonly class Bewerbungseingabe
{
    /**
     * @param list<string> $maengel        Mängel aus der Prüfung des bisherigen Texts; leer beim ersten Versuch
     * @param string|null  $bisherigerText der beanstandete Text, nur zusammen mit Mängeln
     */
    public function zumSchreiben(Kandidatenprofil $profil, Stelle $stelle, VerlangteAngaben $verlangt, Bewerbungsangabenstand $angaben, array $maengel = [], ?string $bisherigerText = null): string
    {
        $zeilen = [
            ...Anschreibeneingabe::profilUndStelle($profil, $stelle),
            '',
            ...self::angaben($verlangt, $angaben, '(nicht in die Mail)'),
            '',
            ...Anschreibeneingabe::musteranschreiben($profil),
        ];
        if ([] !== $maengel) {
            $zeilen[] = '';
            $zeilen[] = '<bisheriger_text>';
            $zeilen[] = trim((string) $bisherigerText);
            $zeilen[] = '</bisheriger_text>';
            $zeilen[] = '';
            $zeilen[] = '<maengel>';
            foreach ($maengel as $mangel) {
                $zeilen[] = '- '.$mangel;
            }
            $zeilen[] = '</maengel>';
        }

        return implode("\n", $zeilen);
    }

    public function zumPruefen(Kandidatenprofil $profil, Stelle $stelle, VerlangteAngaben $verlangt, Bewerbungsangabenstand $angaben, string $mailtext): string
    {
        return implode("\n", [
            ...Anschreibeneingabe::profilUndStelle($profil, $stelle),
            '',
            ...self::angaben($verlangt, $angaben, '(nicht gefragt)'),
            '',
            '<mailtext>',
            trim($mailtext),
            '</mailtext>',
        ]);
    }

    /**
     * Gehaltswunsch und Startdatum nur, wenn die Anzeige danach fragt; sonst steht dort nur, dass sie nicht in die Mail
     * gehören (beim Prüfen „(nicht gefragt)“; fragt die Anzeige doch, wertet der Prüf-Prompt das als Mangel). Fragt die
     * Anzeige, und der Jobsuchende hat nichts hinterlegt, steht „(nicht angegeben)“.
     *
     * @return list<string>
     */
    private static function angaben(VerlangteAngaben $verlangt, Bewerbungsangabenstand $angaben, string $nichtGefragt): array
    {
        $wert = static fn (bool $gefragt, ?string $angabe): string => $gefragt ? ($angabe ?? '(nicht angegeben)') : $nichtGefragt;

        return [
            '<angaben>',
            '<gehaltswunsch>'.$wert($verlangt->gehaltswunsch, $angaben->gehaltswunsch).'</gehaltswunsch>',
            '<startdatum>'.$wert($verlangt->startdatum, $angaben->startdatum).'</startdatum>',
            '</angaben>',
        ];
    }
}
