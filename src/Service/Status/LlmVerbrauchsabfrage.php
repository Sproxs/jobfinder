<?php

declare(strict_types=1);

namespace App\Service\Status;

use App\Entity\Jobsuchender;
use App\Entity\LlmZweck;
use App\Repository\LlmVerbrauchRepository;
use App\Service\Llm\Kalendertag;
use App\Service\Llm\Llm;
use Symfony\Component\Clock\ClockInterface;

/**
 * Sammelt den LLM-Verbrauch für die Statusseite. „Heute“ ist der Kalendertag in Europe/Berlin wie beim
 * Tageslimit, „30 Tage“ sind heute und die 29 Kalendertage davor.
 *
 * API-Key und Tageslimit sind die des angemeldeten Jobsuchenden (ADR 0006); die Tabelle zeigt bis #119 weiter alle
 * Jobsuchenden zusammen.
 */
final readonly class LlmVerbrauchsabfrage
{
    public const int TAGE = 30;

    public function __construct(
        private LlmVerbrauchRepository $verbrauch,
        private Llm $llm,
        private ClockInterface $uhr,
    ) {
    }

    public function abfragen(Jobsuchender $angemeldet): LlmUebersicht
    {
        $jetzt = $this->uhr->now();
        $heute = $this->verbrauch->summenJeZweckSeit(Kalendertag::beginn($jetzt));
        $dreissigTage = $this->verbrauch->summenJeZweckSeit(Kalendertag::beginn($jetzt, self::TAGE - 1));

        $zeilen = [];
        $summeHeute = new LlmSumme();
        $summeDreissig = new LlmSumme();
        foreach (LlmZweck::cases() as $zweck) {
            if (!isset($dreissigTage[$zweck->value])) {
                continue;
            }
            $zeile = new LlmZweckzeile($zweck, self::summe($heute[$zweck->value] ?? null), self::summe($dreissigTage[$zweck->value]));
            $zeilen[] = $zeile;
            $summeHeute = $summeHeute->plus($zeile->heute);
            $summeDreissig = $summeDreissig->plus($zeile->dreissigTage);
        }

        return new LlmUebersicht(
            $this->llm->zustand($angemeldet),
            $this->llm->modell(),
            $this->llm->tageslimit($angemeldet),
            $this->llm->callsHeute($angemeldet),
            $zeilen,
            $summeHeute,
            $summeDreissig,
        );
    }

    /**
     * @param array{calls: int, inputTokens: int, outputTokens: int}|null $werte
     */
    private static function summe(?array $werte): LlmSumme
    {
        return null === $werte ? new LlmSumme() : new LlmSumme($werte['calls'], $werte['inputTokens'], $werte['outputTokens']);
    }
}
