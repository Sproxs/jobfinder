<?php

declare(strict_types=1);

namespace App\Service\AutomatischeBewerbung;

use App\Entity\Kandidatenprofil;
use App\Entity\Stelle;
use App\Service\Anschreiben\Anschreibeneingabe;
use App\Service\Ansprechpartner\Ansprechpartnereintrag;

/**
 * Baut die Eingaben für Schreiben und Prüfen einer automatischen Bewerbung (Konzept § 4.12, #302). Es gehen nur die
 * Daten an das LLM, die Konzept § 4.6 („Datenschutz“) nennt: Lebenslauf, Prioritäten und Stelle; beim Schreiben dazu
 * das Musteranschreiben, Gehaltswunsch und Startdatum (immer, die KI entscheidet, ob die Anzeige danach fragt) und
 * die Ansprechpartner des Treffers mit Name und Rolle als eigenes Feld (Korrektur zu #302); beim Prüfen der Mailtext
 * und Gehaltswunsch und Startdatum, wenn die schreibende KI eine Nachfrage gemeldet hat oder der Text nicht von der KI
 * stammt (dann beurteilt die Prüfung die Nachfrage selbst, Entscheidung des PO vom 30.12.2026). Notizen, Dokumente und
 * E-Mail-Adresse und Telefonnummer der Ansprechpartner gehen nicht mit. Die Texte stehen in Tags, damit das LLM Daten
 * und Anweisungen auseinanderhalten kann.
 */
final readonly class Bewerbungseingabe
{
    /**
     * @param list<Ansprechpartnereintrag> $ansprechpartner nicht entschlüsselbare werden übergangen; ohne fehlt das Feld
     * @param list<string>                 $maengel         Mängel aus der Prüfung des bisherigen Texts; leer beim ersten Versuch
     * @param string|null                  $bisherigerText  der beanstandete Text, nur zusammen mit Mängeln
     */
    public function zumSchreiben(Kandidatenprofil $profil, Stelle $stelle, Bewerbungsangabenstand $angaben, array $ansprechpartner = [], array $maengel = [], ?string $bisherigerText = null): string
    {
        $zeilen = [
            ...Anschreibeneingabe::profilUndStelle($profil, $stelle),
            '',
            ...self::ansprechpartner($ansprechpartner),
            '<angaben>',
            '<gehaltswunsch>'.($angaben->gehaltswunsch ?? '(nicht angegeben)').'</gehaltswunsch>',
            '<startdatum>'.($angaben->startdatum ?? '(nicht angegeben)').'</startdatum>',
            '</angaben>',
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

    /**
     * @param VerlangteAngaben|null $verlangt                  was die schreibende KI gemeldet hat; null, wenn nichts
     *                                                         gemeldet ist
     * @param bool                  $nachfrageSelbstBeurteilen der Text stammt nicht von der KI (eigenes oder im
     *                                                         Probelauf bearbeitetes Anschreiben): Die Prüfung bekommt
     *                                                         beide Angaben mit dem Marker „selbst beurteilen“ und
     *                                                         entscheidet selbst, ob die Anzeige fragt (Entscheidung des
     *                                                         PO vom 30.12.2026, Option A); `$verlangt` zählt dann nicht
     */
    public function zumPruefen(Kandidatenprofil $profil, Stelle $stelle, ?VerlangteAngaben $verlangt, Bewerbungsangabenstand $angaben, string $mailtext, bool $nachfrageSelbstBeurteilen = false): string
    {
        if ($nachfrageSelbstBeurteilen) {
            $angabenZeilen = [
                '<nachfrage>selbst beurteilen</nachfrage>',
                '<gehaltswunsch>'.($angaben->gehaltswunsch ?? '(nicht angegeben)').'</gehaltswunsch>',
                '<startdatum>'.($angaben->startdatum ?? '(nicht angegeben)').'</startdatum>',
            ];
        } else {
            // Ohne Meldung einer Nachfrage gehen die Angaben nicht mit; fragt die Anzeige doch, wertet der Prüf-Prompt
            // „(nicht gefragt)“ als Mangel. Fragt sie, und der Jobsuchende hat nichts hinterlegt, steht „(nicht angegeben)“.
            $wert = static fn (bool $gefragt, ?string $angabe): string => $gefragt ? ($angabe ?? '(nicht angegeben)') : '(nicht gefragt)';
            $angabenZeilen = [
                '<gehaltswunsch>'.$wert(true === $verlangt?->gehaltswunsch, $angaben->gehaltswunsch).'</gehaltswunsch>',
                '<startdatum>'.$wert(true === $verlangt?->startdatum, $angaben->startdatum).'</startdatum>',
            ];
        }

        return implode("\n", [
            ...Anschreibeneingabe::profilUndStelle($profil, $stelle),
            '',
            '<angaben>',
            ...$angabenZeilen,
            '</angaben>',
            '',
            '<mailtext>',
            trim($mailtext),
            '</mailtext>',
        ]);
    }

    /**
     * Je Ansprechpartner ein eigenes Feld mit Name und, falls angegeben, Rolle, gefolgt von einer Leerzeile; ohne
     * (entschlüsselbaren) Ansprechpartner nichts.
     *
     * @param list<Ansprechpartnereintrag> $ansprechpartner
     *
     * @return list<string>
     */
    private static function ansprechpartner(array $ansprechpartner): array
    {
        $zeilen = [];
        foreach ($ansprechpartner as $eintrag) {
            if (null === $eintrag->name) {
                continue;
            }
            $zeilen[] = '<ansprechpartner>';
            $zeilen[] = '<name>'.$eintrag->name.'</name>';
            if (null !== $eintrag->rolle) {
                $zeilen[] = '<rolle>'.$eintrag->rolle.'</rolle>';
            }
            $zeilen[] = '</ansprechpartner>';
            $zeilen[] = '';
        }

        return $zeilen;
    }
}
