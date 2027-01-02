<?php

declare(strict_types=1);

namespace App\Service\Bewertung;

use App\Entity\Anzeige;
use App\Entity\Arbeitsmodell;
use App\Entity\Kandidatenprofil;
use App\Entity\Stelle;
use App\Entity\Stellenansicht;

/**
 * Baut die Eingabe einer Bewertung (Konzept § 4.6): das Kandidatenprofil (Lebenslauf, Prioritäten) und die Stelle
 * mit Titel, Firma, Orten, Arbeitsmodell und Gehalt der Quelle, Quellen und Beschreibung.
 *
 * Aus den Suchprofilen kommt nichts hinein, auch nicht über die Sichtung (ADR 0001: Suchprofile beeinflussen den
 * Score nicht). Deshalb nimmt die Methode nur Kandidatenprofil und Stelle. Die Texte stehen in Tags, damit das LLM
 * Anzeigentext und Anweisungen auseinanderhalten kann; die Beschreibung bleibt unverändert (Markdown der Quelle).
 */
final readonly class Bewertungseingabe
{
    /** Bezeichnung bekannter Quellen; unbekannte erscheinen mit ihrer Kennung */
    private const array QUELLEN = [
        'ba' => 'Bundesagentur für Arbeit',
        Anzeige::QUELLE_MANUELL => 'manuell erfasst',
        Anzeige::QUELLE_LINKEDIN => 'LinkedIn (aus einer Mail, nur Titel, Firma und Ort)',
        Anzeige::QUELLE_STEPSTONE => 'StepStone (aus einer Mail, nur Titel, Firma, Ort und ein kurzer Ausschnitt)',
        Anzeige::QUELLE_INDEED => 'Indeed (aus einer Mail, nur Titel, Firma, Ort und ein kurzer Ausschnitt)',
    ];

    /** Bezeichnung einer Anzeige aus einem Einzelvorschlag von StepStone, die die Beschreibung der Stelle nennt (#320) */
    private const string STEPSTONE_MIT_BESCHREIBUNG = 'StepStone (aus einer Mail, mit der Beschreibung der Stelle)';

    /** Bezeichnung der Portale bei einer Anzeige aus einer Mail, die der Jobsuchende mit der ganzen Anzeige vervollständigt hat (#376) */
    private const array MIT_GANZER_ANZEIGE = [
        Anzeige::QUELLE_LINKEDIN => 'LinkedIn (aus einer Mail, ergänzt um die ganze Anzeige)',
        Anzeige::QUELLE_STEPSTONE => 'StepStone (aus einer Mail, ergänzt um die ganze Anzeige)',
        Anzeige::QUELLE_INDEED => 'Indeed (aus einer Mail, ergänzt um die ganze Anzeige)',
    ];

    public function fuer(Kandidatenprofil $profil, Stelle $stelle): string
    {
        // Die Stelle, wie der Jobsuchende sie sieht: mit seinen manuellen Anzeigen, ohne die anderer (ADR 0007, E6)
        $stelle = $stelle->fuer($profil->getJobsuchender());
        $prioritaeten = trim($profil->getPrioritaeten());

        return implode("\n", [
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
            '<orte>'.$this->orte($stelle).'</orte>',
            '<arbeitsmodell>'.$this->arbeitsmodell($stelle->getArbeitsmodell()).'</arbeitsmodell>',
            '<gehalt>'.$this->gehalt($stelle).'</gehalt>',
            '<quellen>'.$this->quellen($stelle).'</quellen>',
            '<beschreibung>',
            $this->beschreibung($stelle),
            '</beschreibung>',
            '</stelle>',
        ]);
    }

    private function orte(Stellenansicht $stelle): string
    {
        $orte = [];
        foreach ($stelle->getOrte() as $ort) {
            $orte[] = null === $ort->getPlz() ? $ort->getLabel() : \sprintf('%s (%s)', $ort->getLabel(), $ort->getPlz());
        }

        return [] === $orte ? 'unbekannt' : implode('; ', $orte);
    }

    private function arbeitsmodell(Arbeitsmodell $arbeitsmodell): string
    {
        return $arbeitsmodell->bezeichnung();
    }

    /**
     * Das von der Quelle eindeutig angegebene Gehalt (Glossar „Gehalt“), Jahresbrutto Vollzeit.
     */
    private function gehalt(Stellenansicht $stelle): string
    {
        $min = $stelle->getGehaltMin();
        $max = $stelle->getGehaltMax();
        if (null === $min && null === $max) {
            return 'keine Angabe der Quelle';
        }

        $betrag = static fn (int $euro): string => number_format($euro, 0, ',', '.');
        $text = match (true) {
            null === $min => 'bis '.$betrag((int) $max),
            null === $max => 'ab '.$betrag($min),
            $min === $max => $betrag($min),
            default => $betrag($min).' bis '.$betrag($max),
        };
        $text .= ' € brutto im Jahr';

        return $stelle->istGehaltHochgerechnet() ? $text.' (aus einem Stundenlohn hochgerechnet)' : $text;
    }

    private function quellen(Stellenansicht $stelle): string
    {
        $quellen = [];
        foreach ($stelle->getAnzeigen() as $anzeige) {
            $quelle = $anzeige->getQuelle();
            // Mit der ganzen Anzeige (#376) nennt die Anzeige mehr als die Mail; das zählt vor allem anderen.
            if ($anzeige->hatGanzeAnzeige() && isset(self::MIT_GANZER_ANZEIGE[$quelle])) {
                $quellen[$quelle] = self::MIT_GANZER_ANZEIGE[$quelle];
                continue;
            }
            if (\in_array($quellen[$quelle] ?? null, self::MIT_GANZER_ANZEIGE, true)) {
                continue;
            }
            // Nennt eine Anzeige derselben Quelle die Beschreibung der Stelle, zählt das (#320).
            if (Anzeige::QUELLE_STEPSTONE === $quelle && $anzeige->hatVolleBeschreibungAusMail()) {
                $quellen[$quelle] = self::STEPSTONE_MIT_BESCHREIBUNG;
                continue;
            }
            $quellen[$quelle] ??= self::QUELLEN[$quelle] ?? $quelle;
        }

        return [] === $quellen ? 'unbekannt' : implode('; ', $quellen);
    }

    private function beschreibung(Stellenansicht $stelle): string
    {
        $beschreibung = trim((string) $stelle->getBeschreibung());

        return '' === $beschreibung ? '(keine Beschreibung)' : $beschreibung;
    }
}
