<?php

declare(strict_types=1);

namespace App\Service\Anschreiben;

use App\Entity\Kandidatenprofil;
use App\Entity\Stelle;
use App\Entity\Stellenansicht;

/**
 * Baut die Eingabe eines Anschreiben-Entwurfs (Konzept § 4.11): das Kandidatenprofil (Lebenslauf, Prioritäten), die
 * Stelle, wie der Jobsuchende sie sieht (Titel, Firma, Orte, Beschreibung), und das optionale Musteranschreiben als
 * Stilvorlage. Ansprechpartner, Notizen und Dokumente gehen nicht an das LLM; die Methode bekommt sie deshalb gar nicht
 * erst. Die Texte stehen in Tags, damit das LLM Daten und Anweisungen auseinanderhalten kann.
 */
final readonly class Anschreibeneingabe
{
    public function fuer(Kandidatenprofil $profil, Stelle $stelle): string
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
        ];
        if ('' === $musteranschreiben) {
            $teile[] = '<musteranschreiben>(keins, schreib im Standardstil)</musteranschreiben>';
        } else {
            array_push($teile, '<musteranschreiben>', $musteranschreiben, '</musteranschreiben>');
        }

        return implode("\n", $teile);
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
