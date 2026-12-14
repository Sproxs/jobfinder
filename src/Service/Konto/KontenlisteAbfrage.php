<?php

declare(strict_types=1);

namespace App\Service\Konto;

use App\Repository\JobsuchenderRepository;
use App\Repository\LlmVerbrauchRepository;
use App\Service\Llm\Kalendertag;
use App\Service\Llm\Llm;
use App\Service\Status\LlmVerbrauchsabfrage;
use Psr\Clock\ClockInterface;

/**
 * Sammelt die Kontenliste für den Admin (#195, Konzept § 4.7): alle bestätigten Konten außerhalb der Löschfrist mit
 * Zustand des API-Keys, LLM-Calls heute und in den letzten 30 Tagen (Tagesgrenzen wie beim Tageslimit) und
 * „zuletzt aktiv“. Unbestätigte Konten und Konten in der Löschfrist fehlen.
 */
final readonly class KontenlisteAbfrage
{
    public function __construct(
        private JobsuchenderRepository $jobsuchende,
        private LlmVerbrauchRepository $verbrauch,
        private Llm $llm,
        private ClockInterface $uhr,
    ) {
    }

    /**
     * @return list<Kontozeile> nach E-Mail sortiert
     */
    public function abfragen(): array
    {
        $jetzt = $this->uhr->now();
        $heute = $this->verbrauch->anzahlJeJobsuchendemSeit(Kalendertag::beginn($jetzt));
        $dreissigTage = $this->verbrauch->anzahlJeJobsuchendemSeit(Kalendertag::beginn($jetzt, LlmVerbrauchsabfrage::TAGE - 1));

        $zeilen = [];
        foreach ($this->jobsuchende->bestaetigteAusserhalbDerLoeschfrist() as $jobsuchender) {
            $id = (int) $jobsuchender->getId();
            $zeilen[] = new Kontozeile(
                $jobsuchender->getEmail(),
                $jobsuchender->getRegistriertAm(),
                $jobsuchender->getZuletztAktiv(),
                $jobsuchender->istAdmin(),
                $this->llm->zustand($jobsuchender),
                $heute[$id] ?? 0,
                $dreissigTage[$id] ?? 0,
            );
        }

        return $zeilen;
    }
}
