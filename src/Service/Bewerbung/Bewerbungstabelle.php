<?php

declare(strict_types=1);

namespace App\Service\Bewerbung;

use App\Entity\Bewerbungsstand;
use App\Entity\Jobsuchender;
use App\Entity\StandVerlauf;
use App\Repository\AnsprechpartnerRepository;
use App\Repository\SichtungRepository;
use App\Repository\TerminRepository;
use App\Service\Ansprechpartner\Ansprechpartnerverwaltung;

/**
 * Tabelle der Bewerbungen (#329, Konzept § 4.11): alle laufenden und abgeschlossenen Bewerbungen des Jobsuchenden mit
 * „Beworben am“ (F2, ein eigenes Datum geht vor, #330), Firma, Ansprechpartnern, Tätigkeit und Stand samt Funkstille, neueste zuerst. Treffer, Termine,
 * Standwechsel und Ansprechpartner kommen mit je einer Abfrage, gleich wie viele Bewerbungen es sind.
 */
final readonly class Bewerbungstabelle
{
    public function __construct(
        private SichtungRepository $sichtungen,
        private TerminRepository $termine,
        private AnsprechpartnerRepository $ansprechpartner,
        private Ansprechpartnerverwaltung $ansprechpartnerverwaltung,
        private Bewerbungsuebersicht $uebersicht,
    ) {
    }

    /**
     * Nach „Beworben am“ absteigend, bei Gleichstand der zuletzt angelegte Treffer zuerst.
     *
     * @return list<Tabellenzeile>
     */
    public function zeilen(Jobsuchender $jobsuchender): array
    {
        $sichtungen = $this->sichtungen->bewerbungen($jobsuchender, true);
        $termine = $this->termine->vonSichtungen($sichtungen);
        $verlauf = $this->sichtungen->verlaufVon($sichtungen);
        $ansprechpartner = $this->ansprechpartner->vonSichtungen($sichtungen);

        $zeilen = [];
        foreach ($sichtungen as $sichtung) {
            $id = (int) $sichtung->getId();
            $wechsel = array_map(
                static fn (StandVerlauf $v): array => [$v->getVon(), $v->getNach(), $v->getAm()],
                $verlauf[$id] ?? [],
            );
            $zeilen[] = new Tabellenzeile(
                $sichtung,
                $sichtung->getStellenansicht(),
                // Ein eigenes Datum geht dem automatischen vor (#330, F7)
                null === ($automatisch = BeworbenAm::aus($wechsel)) ? null : ($sichtung->getBeworbenAmEigen() ?? $automatisch),
                array_map($this->ansprechpartnerverwaltung->eintrag(...), $ansprechpartner[$id] ?? []),
                $this->uebersicht->funkstilleBei($sichtung, $termine[$id] ?? []),
                \in_array($sichtung->getBewerbungsstand(), [Bewerbungsstand::Verworfen, Bewerbungsstand::Absage], true),
            );
        }

        usort($zeilen, static fn (Tabellenzeile $a, Tabellenzeile $b): int => [$b->beworbenAm, (int) $b->sichtung->getId()] <=> [$a->beworbenAm, (int) $a->sichtung->getId()]);

        return $zeilen;
    }
}
