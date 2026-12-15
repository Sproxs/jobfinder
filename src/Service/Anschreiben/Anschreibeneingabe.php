<?php

declare(strict_types=1);

namespace App\Service\Anschreiben;

use App\Entity\Kandidatenprofil;
use App\Entity\Stelle;
use App\Entity\Stellenansicht;
use App\Service\Ansprechpartner\Ansprechpartnereintrag;

/**
 * Baut die Eingabe eines Anschreiben-Entwurfs (Konzept § 4.11): das Kandidatenprofil (Lebenslauf, Prioritäten), die
 * Stelle, wie der Jobsuchende sie sieht (Titel, Firma, Orte, Beschreibung), die Ansprechpartner des Treffers mit allen
 * Angaben (Name, Rolle, E-Mail, Telefon; Entscheidung des PO vom 15.12.2026, #215) und das optionale Musteranschreiben
 * als Stilvorlage. Notizen und Dokumente gehen nicht an das LLM; die Methode bekommt sie deshalb gar nicht erst. Die
 * Texte stehen in Tags, damit das LLM Daten und Anweisungen auseinanderhalten kann.
 */
final readonly class Anschreibeneingabe
{
    /**
     * @param list<Ansprechpartnereintrag> $ansprechpartner nicht entschlüsselbare werden übergangen
     */
    public function fuer(Kandidatenprofil $profil, Stelle $stelle, array $ansprechpartner = []): string
    {
        // Die Stelle, wie der Jobsuchende sie sieht: mit seinen manuellen Anzeigen, ohne die anderer (ADR 0007, E6)
        $stelle = $stelle->fuer($profil->getJobsuchender());
        $prioritaeten = trim($profil->getPrioritaeten());
        $musteranschreiben = trim($profil->getMusteranschreiben());
        $beschreibung = trim((string) $stelle->getBeschreibung());

        $teile = [
            '<kandidatenprofil>',
            '<lebenslauf>',
            trim($profil->getLebenslauf()),
            '</lebenslauf>',
            '<prioritaeten>',
            '' === $prioritaeten ? '(keine angegeben)' : $prioritaeten,
            '</prioritaeten>',
            '</kandidatenprofil>',
            '',
            '<stelle>',
            '<titel>'.$stelle->getTitel().'</titel>',
            '<firma>'.$stelle->getFirma().'</firma>',
            '<orte>'.self::orte($stelle).'</orte>',
            '<beschreibung>',
            '' === $beschreibung ? '(keine Beschreibung)' : $beschreibung,
            '</beschreibung>',
            '</stelle>',
            '',
            ...self::ansprechpartner($ansprechpartner),
            '',
        ];
        if ('' === $musteranschreiben) {
            $teile[] = '<musteranschreiben>(keins, schreib im Standardstil)</musteranschreiben>';
        } else {
            array_push($teile, '<musteranschreiben>', $musteranschreiben, '</musteranschreiben>');
        }

        return implode("\n", $teile);
    }

    /**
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
            foreach (['rolle' => $eintrag->rolle, 'email' => $eintrag->email, 'telefon' => $eintrag->telefon] as $tag => $wert) {
                if (null !== $wert) {
                    $zeilen[] = '<'.$tag.'>'.$wert.'</'.$tag.'>';
                }
            }
            $zeilen[] = '</ansprechpartner>';
        }

        return [] === $zeilen ? ['<ansprechpartner>(keine angegeben)</ansprechpartner>'] : $zeilen;
    }

    private static function orte(Stellenansicht $stelle): string
    {
        $orte = [];
        foreach ($stelle->getOrte() as $ort) {
            $orte[] = $ort->getLabel();
        }

        return [] === $orte ? 'unbekannt' : implode('; ', $orte);
    }
}
