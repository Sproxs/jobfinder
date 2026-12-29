<?php

declare(strict_types=1);

namespace App\Service\Konto;

use App\Entity\Jobsuchender;
use App\Entity\LlmKeyHerkunft;
use App\Entity\LlmZweck;
use App\Repository\JobsuchenderRepository;
use App\Repository\KiFreigabeAnfrageRepository;
use App\Repository\KiFreigabeRepository;
use App\Repository\LlmVerbrauchRepository;
use App\Service\Llm\ApiKeyZugang;
use App\Service\Llm\Kalendertag;
use App\Service\Llm\LlmWegwahl;
use App\Service\Status\LlmVerbrauchsabfrage;
use Psr\Clock\ClockInterface;

/**
 * Sammelt die Kontenliste für den Admin (#195, #196, Konzept § 4.7): alle bestätigten Konten außerhalb der Löschfrist
 * mit Zustand des eigenen API-Keys, LLM-Calls heute und in den letzten 30 Tagen (Tagesgrenzen wie beim Tageslimit),
 * „zuletzt aktiv“ und der KI-Freigabe samt Calls über den Key eines Admins, getrennt nach Bewerten und Vorausfüllen
 * und Anschreiben (#288), wie die beiden Tageslimits der Freigabe. Unbestätigte Konten und Konten in der
 * Löschfrist fehlen. Konten mit offener Anfrage der KI-Freigabe (#197) stehen oben, die älteste Anfrage zuerst.
 */
final readonly class KontenlisteAbfrage
{
    public function __construct(
        private JobsuchenderRepository $jobsuchende,
        private LlmVerbrauchRepository $verbrauch,
        private KiFreigabeRepository $freigaben,
        private KiFreigabeAnfrageRepository $anfragen,
        private ApiKeyZugang $zugang,
        private LlmWegwahl $wegwahl,
        private ClockInterface $uhr,
    ) {
    }

    /**
     * @param Jobsuchender $admin der angemeldete Admin
     *
     * @return list<Kontozeile> erst die offenen Anfragen nach „angefragt am“, dann nach E-Mail sortiert
     */
    public function abfragen(Jobsuchender $admin): array
    {
        $jetzt = $this->uhr->now();
        $heute = Kalendertag::beginn($jetzt);
        $dreissig = Kalendertag::beginn($jetzt, LlmVerbrauchsabfrage::TAGE - 1);
        $callsHeute = $this->verbrauch->anzahlJeJobsuchendemSeit($heute);
        $callsDreissig = $this->verbrauch->anzahlJeJobsuchendemSeit($dreissig);
        $anschreiben = LlmZweck::fuerAnschreiben();
        $adminHeute = $this->verbrauch->anzahlJeJobsuchendemSeit($heute, LlmKeyHerkunft::Admin, ohneZwecke: $anschreiben);
        $adminDreissig = $this->verbrauch->anzahlJeJobsuchendemSeit($dreissig, LlmKeyHerkunft::Admin, ohneZwecke: $anschreiben);
        $adminAnschreibenHeute = $this->verbrauch->anzahlJeJobsuchendemSeit($heute, LlmKeyHerkunft::Admin, $anschreiben);
        $adminAnschreibenDreissig = $this->verbrauch->anzahlJeJobsuchendemSeit($dreissig, LlmKeyHerkunft::Admin, $anschreiben);
        $freigaben = $this->freigaben->alleJeJobsuchendem();
        $anfragen = $this->anfragen->alleJeJobsuchendem();

        $zeilen = [];
        foreach ($this->jobsuchende->zugelasseneAusserhalbDerLoeschfrist() as $jobsuchender) {
            $id = (int) $jobsuchender->getId();
            $freigabe = $freigaben[$id] ?? null;
            if (null !== $freigabe && $freigabe->istBeendet()) {
                $freigabe = null;
            }
            $anfrage = $anfragen[$id] ?? null;
            $zeilen[] = new Kontozeile(
                $id,
                $jobsuchender->getEmail(),
                $jobsuchender->getRegistriertAm(),
                $jobsuchender->getZuletztAktiv(),
                $jobsuchender->istAdmin(),
                $this->zugang->zustand($jobsuchender),
                $callsHeute[$id] ?? 0,
                $callsDreissig[$id] ?? 0,
                $id === $admin->getId(),
                $this->wegwahl->stand($freigabe),
                $freigabe?->getAdmin()?->getEmail(),
                null !== $freigabe && $freigabe->istVon($admin),
                $freigabe?->getTageslimit(),
                $freigabe?->getTageslimitJobsuchender(),
                $adminHeute[$id] ?? 0,
                $adminDreissig[$id] ?? 0,
                $this->wegwahl->staende($freigabe),
                null !== $anfrage && $anfrage->istOffen() ? $anfrage->getAngefragtAm() : null,
                $anfrage?->getAbgelehntAm(),
                $freigabe?->getTageslimitAnschreiben(),
                $freigabe?->getTageslimitAnschreibenJobsuchender(),
                $adminAnschreibenHeute[$id] ?? 0,
                $adminAnschreibenDreissig[$id] ?? 0,
                $jobsuchender->getAutomatischBewerbenFreigegebenAm(),
            );
        }

        // Stabil: Ohne offene Anfrage bleibt die Reihenfolge nach E-Mail
        usort($zeilen, static fn (Kontozeile $a, Kontozeile $b): int => match (true) {
            null !== $a->angefragtAm && null !== $b->angefragtAm => $a->angefragtAm <=> $b->angefragtAm,
            null !== $a->angefragtAm => -1,
            null !== $b->angefragtAm => 1,
            default => 0,
        });

        return $zeilen;
    }
}
