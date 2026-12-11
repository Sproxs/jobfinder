<?php

declare(strict_types=1);

namespace App\Service\Bewertung;

use App\Entity\Jobsuchender;
use App\Message\TrefferNeuBewerten;
use App\Repository\SichtungRepository;
use App\Service\Llm\Llm;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * „ältere Treffer bewerten“ (ADR 0006, K7 und Q4; Konzept § 4.6): Treffer bei Neu und Interessant ohne Bewertung,
 * die vor dem Hinterlegen des aktuellen API-Keys zum Treffer wurden, bewertet das automatische Bewerten nicht. Der
 * Jobsuchende stößt sie per Knopf an, nach einer Rückfrage zu Anzahl und restlichem eigenem Tageslimit.
 *
 * Bewertet wird im Worker über dieselbe Message wie „Neu bewerten“ (TrefferNeuBewerten); was über das Tageslimit
 * geht, holt sie am nächsten Tag nach. Gesperrt ist es aus denselben Gründen wie „Neu bewerten“ (sperrgrund()).
 */
final readonly class AeltereTreffer
{
    public function __construct(
        private SichtungRepository $sichtungen,
        private NeuBewerten $neuBewerten,
        private Llm $llm,
        private MessageBusInterface $bus,
        private ClockInterface $uhr,
    ) {
    }

    /**
     * Wie viele ältere Treffer ohne Bewertung der Jobsuchende hat; ohne Key keine.
     */
    public function anzahl(Jobsuchender $jobsuchender): int
    {
        return \count($this->sichtungen->aeltereTrefferOhneBewertungIds($jobsuchender));
    }

    /**
     * Warum der Jobsuchende gerade nicht bewerten lassen kann (kein Kandidatenprofil, kein gültiger Key); null, wenn
     * es geht.
     */
    public function sperrgrund(Jobsuchender $jobsuchender): ?string
    {
        return $this->neuBewerten->sperrgrund($jobsuchender);
    }

    public function rueckfrage(Jobsuchender $jobsuchender): Rueckfrage
    {
        return new Rueckfrage(
            $this->anzahl($jobsuchender),
            $this->llm->restHeute($jobsuchender),
            $this->llm->tageslimit($jobsuchender),
        );
    }

    /**
     * Schickt alle älteren Treffer ohne Bewertung an den Worker, neueste zuerst. Die Controller prüfen vorher
     * sperrgrund().
     *
     * @return int wie viele Treffer bewertet werden
     */
    public function bewerten(Jobsuchender $jobsuchender): int
    {
        $jetzt = $this->uhr->now();
        $ids = $this->sichtungen->aeltereTrefferOhneBewertungIds($jobsuchender);
        foreach ($ids as $id) {
            $this->bus->dispatch(new TrefferNeuBewerten($id, $jetzt));
        }

        return \count($ids);
    }
}
