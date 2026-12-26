<?php

declare(strict_types=1);

namespace App\Service\Status;

use App\Entity\Jobsuchender;
use App\Entity\LlmZweck;
use App\Repository\LlmVerbrauchRepository;
use App\Service\Llm\Kalendertag;
use Symfony\Component\Clock\ClockInterface;

/**
 * Sammelt den LLM-Verbrauch je Zweck und Modell (das Modell, das am Call protokolliert ist, nicht das aktuell
 * eingestellte). „Heute“ ist der Kalendertag in Europe/Berlin wie beim Tageslimit, „30 Tage“
 * sind heute und die 29 Kalendertage davor.
 *
 * Die Statusseite zeigt dem Admin die Summen aller Jobsuchenden, die Einstellungen zeigen jedem nur den eigenen
 * Verbrauch (ADR 0007, E4).
 */
final readonly class LlmVerbrauchsabfrage
{
    public const int TAGE = 30;

    public function __construct(
        private LlmVerbrauchRepository $verbrauch,
        private ClockInterface $uhr,
    ) {
    }

    /**
     * Summen aller Jobsuchenden.
     */
    public function allerJobsuchenden(): LlmVerbrauchstabelle
    {
        return $this->tabelle(null);
    }

    /**
     * Nur die Calls dieses Jobsuchenden.
     */
    public function eines(Jobsuchender $jobsuchender): LlmVerbrauchstabelle
    {
        return $this->tabelle($jobsuchender);
    }

    /**
     * Calls und Tokens aller Jobsuchenden über die Keys von Admins (KI-Freigabe, ADR 0008): heute und in 30 Tagen.
     *
     * @return array{llmUeberAdminsHeute: LlmSumme, llmUeberAdminsDreissigTage: LlmSumme}
     */
    public function ueberAdmins(): array
    {
        $jetzt = $this->uhr->now();

        return [
            'llmUeberAdminsHeute' => self::summe($this->verbrauch->summeUeberAdminsSeit(Kalendertag::beginn($jetzt))),
            'llmUeberAdminsDreissigTage' => self::summe($this->verbrauch->summeUeberAdminsSeit(Kalendertag::beginn($jetzt, self::TAGE - 1))),
        ];
    }

    private function tabelle(?Jobsuchender $jobsuchender): LlmVerbrauchstabelle
    {
        $jetzt = $this->uhr->now();
        $heute = $this->verbrauch->summenJeZweckUndModellSeit(Kalendertag::beginn($jetzt), $jobsuchender);
        $dreissigTage = $this->verbrauch->summenJeZweckUndModellSeit(Kalendertag::beginn($jetzt, self::TAGE - 1), $jobsuchender);

        $zeilen = [];
        $summeHeute = new LlmSumme();
        $summeDreissig = new LlmSumme();
        foreach (LlmZweck::cases() as $zweck) {
            $jeModell = $dreissigTage[$zweck->value] ?? [];
            ksort($jeModell, \SORT_STRING);
            foreach ($jeModell as $modell => $werte) {
                $zeile = new LlmZweckzeile($zweck, (string) $modell, self::summe($heute[$zweck->value][$modell] ?? null), self::summe($werte));
                $zeilen[] = $zeile;
                $summeHeute = $summeHeute->plus($zeile->heute);
                $summeDreissig = $summeDreissig->plus($zeile->dreissigTage);
            }
        }

        return new LlmVerbrauchstabelle($zeilen, $summeHeute, $summeDreissig);
    }

    /**
     * @param array{calls: int, inputTokens: int, outputTokens: int, abgelehnt?: int}|null $werte
     */
    private static function summe(?array $werte): LlmSumme
    {
        return null === $werte ? new LlmSumme() : new LlmSumme($werte['calls'], $werte['inputTokens'], $werte['outputTokens'], $werte['abgelehnt'] ?? 0);
    }
}
