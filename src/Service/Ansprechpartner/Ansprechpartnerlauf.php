<?php

declare(strict_types=1);

namespace App\Service\Ansprechpartner;

use App\Entity\Bewerbungsstand;
use App\Entity\Sichtung;
use App\Repository\BewertungRepository;
use App\Service\Bewerbungsadresse\PassenderTreffer;
use App\Service\Bewerbungsadresse\Textlesungen;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Lässt im Lauf des automatischen Bewerbens alle 15 Minuten die KI die Anzeigentexte nach Ansprechpartnern lesen und
 * übernimmt das Ergebnis (#331, Konzept § 4.11): für alle Bewerbungen (Sichtung::istBewerbung(), auch abgeschlossene,
 * nicht mehr ausgeschriebene und unter dem Mindest-Score) und alle passenden Treffer (PassenderTreffer), nur von Konten,
 * die für das automatische Bewerben freigegeben sind und nicht ruhen (F10).
 *
 * Reihenfolge: Bewerbungen zuerst, dann „Interessant“, dann der höhere Score. So holt der Lauf auch schon eingelesene
 * Anzeigen nach, je Anzeige einmal (Textlesungen), im Rahmen der höchstens 20 wartenden Lesungen je Konto; über den
 * API-Key liest die KI nur wegen der Ansprechpartner höchstens, bis heute die Hälfte des Tageslimits für Anschreiben
 * verbraucht ist (Entscheidung des PO vom 01.01.2027). Der Schritt läuft nach der Auswahl (F13). Ein Treffer, für den
 * die Ansprechpartner schon berücksichtigt sind (F12), wird übersprungen. Speichert nach jedem Treffer.
 */
final readonly class Ansprechpartnerlauf
{
    public function __construct(
        private Textlesungen $textlesungen,
        private EntityManagerInterface $entityManager,
        private BewertungRepository $bewertungen,
    ) {
    }

    /**
     * @return int wie viele Treffer durchlaufen wurden, auch ohne Call und ohne Übernahme
     */
    public function laufen(): int
    {
        $anzahl = 0;
        foreach ($this->treffer() as $sichtung) {
            $this->textlesungen->fuerTreffer($sichtung);
            $this->entityManager->flush();
            ++$anzahl;
        }

        return $anzahl;
    }

    /**
     * Die Treffer in der Reihenfolge des Nachholens.
     *
     * @return list<Sichtung>
     */
    public function treffer(): array
    {
        /** @var list<Sichtung> $kandidaten */
        $kandidaten = $this->entityManager->createQuery(
            'SELECT s, j FROM '.Sichtung::class.' s JOIN s.jobsuchender j
             WHERE s.istTreffer = true AND j.automatischBewerbenFreigegebenAm IS NOT NULL AND s.ansprechpartnerAusAnzeigeAm IS NULL
             ORDER BY s.id',
        )->getResult();

        $bewertungen = $this->bewertungen->aktuelleVonSichtungen(array_map(static fn (Sichtung $sichtung): int => (int) $sichtung->getId(), $kandidaten));
        $rang = [];
        $treffer = [];
        foreach ($kandidaten as $sichtung) {
            $jobsuchender = $sichtung->getJobsuchender();
            if (!$jobsuchender->istAutomatischBewerbenFreigegeben() || $jobsuchender->ruht()) {
                continue;
            }
            $score = ($bewertungen[(int) $sichtung->getId()] ?? null)?->getScore();
            if ($sichtung->istBewerbung()) {
                $rang[(int) $sichtung->getId()] = [2, 0];
            } elseif (PassenderTreffer::ist($sichtung, $score)) {
                $rang[(int) $sichtung->getId()] = [Bewerbungsstand::Interessant === $sichtung->getBewerbungsstand() ? 1 : 0, $score ?? -1];
            } else {
                continue;
            }
            $treffer[] = $sichtung;
        }
        usort($treffer, static fn (Sichtung $a, Sichtung $b): int => [...$rang[(int) $b->getId()], (int) $a->getId()] <=> [...$rang[(int) $a->getId()], (int) $b->getId()]);

        return $treffer;
    }
}
