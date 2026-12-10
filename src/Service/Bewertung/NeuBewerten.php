<?php

declare(strict_types=1);

namespace App\Service\Bewertung;

use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Message\TrefferNeuBewerten;
use App\Repository\KandidatenprofilRepository;
use App\Repository\SichtungRepository;
use App\Service\Llm\Llm;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Neu bewerten nur per Button (Konzept § 4.6): ein Treffer aus der Detailansicht oder alle offenen Treffer
 * (Bewerbungsstand Neu oder Interessant) aus der Trefferliste. Bewertet wird im Worker (TrefferNeuBewerten), jede
 * neue Bewertung kommt zu den früheren hinzu.
 *
 * Ohne Kandidatenprofil (oder mit leerem Lebenslauf) und ohne eingerichtetes LLM sind beide Buttons aus;
 * sperrgrund() nennt dann den Hinweis dazu. Die Controller prüfen ihn vor dem Anstoßen.
 */
final readonly class NeuBewerten
{
    public const string OHNE_KANDIDATENPROFIL = 'Ohne Kandidatenprofil mit Lebenslauf wird nicht bewertet.';
    public const string OHNE_LLM = 'Das LLM ist nicht eingerichtet (ANTHROPIC_API_KEY fehlt).';
    public const string NICHT_BEWERTBAR = 'Treffer bei „Verworfen“ und „Absage“ werden nicht bewertet.';

    public function __construct(
        private KandidatenprofilRepository $kandidatenprofile,
        private SichtungRepository $sichtungen,
        private Llm $llm,
        private MessageBusInterface $bus,
        private ClockInterface $uhr,
    ) {
    }

    /**
     * Warum der Jobsuchende gerade nicht neu bewerten lassen kann; null, wenn es geht.
     */
    public function sperrgrund(Jobsuchender $jobsuchender): ?string
    {
        $profil = $this->kandidatenprofile->vonJobsuchendem($jobsuchender);
        if (null === $profil || '' === trim($profil->getLebenslauf())) {
            return self::OHNE_KANDIDATENPROFIL;
        }
        if (!$this->llm->istEingerichtet()) {
            return self::OHNE_LLM;
        }

        return null;
    }

    /**
     * Wie sperrgrund(), dazu für diesen Treffer: Bei „Verworfen“ und „Absage“ wird nicht bewertet.
     */
    public function sperrgrundFuer(Sichtung $sichtung): ?string
    {
        return $this->sperrgrund($sichtung->getJobsuchender())
            ?? (Bewerten::istBewertbar($sichtung) ? null : self::NICHT_BEWERTBAR);
    }

    /**
     * Schickt den Treffer zum Neubewerten an den Worker.
     */
    public function treffer(Sichtung $sichtung): void
    {
        $this->bus->dispatch(new TrefferNeuBewerten(
            $sichtung->getId() ?? throw new \LogicException('Nur gespeicherte Sichtungen können bewertet werden.'),
            $this->uhr->now(),
        ));
    }

    public function rueckfrage(Jobsuchender $jobsuchender): Rueckfrage
    {
        return new Rueckfrage(
            \count($this->sichtungen->offeneTrefferIds($jobsuchender)),
            $this->llm->restHeute(),
            $this->llm->tageslimit(),
        );
    }

    /**
     * Schickt alle offenen Treffer des Jobsuchenden zum Neubewerten an den Worker, neueste Treffer zuerst. Was über
     * das Tageslimit geht, holt der Worker am nächsten Tag nach.
     *
     * @return int wie viele Treffer neu bewertet werden
     */
    public function alleOffenen(Jobsuchender $jobsuchender): int
    {
        $jetzt = $this->uhr->now();
        $ids = $this->sichtungen->offeneTrefferIds($jobsuchender);
        foreach ($ids as $id) {
            $this->bus->dispatch(new TrefferNeuBewerten($id, $jetzt));
        }

        return \count($ids);
    }
}
