<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

use App\Entity\Anzeige;
use App\Entity\Bewerbungsstand;
use App\Entity\Bewertung;
use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Repository\BewertungRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Findet die Auswahlen der Bewerbungsadresse, die ausstehen (Korrektur zu #300), und die Lesungen des Anzeigentexts
 * durch die KI, die ausstehen (#326, imText()), für die Abo-Aufträge und den Ersatz über den API-Key (AboAuftraege).
 * Die Auswahl steht verschlüsselt an der Anzeige; gelesen werden deshalb alle Anzeigen mit abgerufener Originalanzeige
 * bzw. mit Textlesung.
 *
 * Eine Auswahl gehört zum Treffer, für den sie begann, solange er besteht, passt (PassenderTreffer: „Neu“ oder
 * „Gemerkt“ mit Score ab der Schwelle oder mit Wunsch „Bewerben“, nicht gestoppt, Konto freigegeben und nicht ruhend)
 * und die Anzeige sehen darf. Sonst ist sie verwaist; dann kann
 * sie ein passender Treffer eines anderen Kontos zur selben Anzeige übernehmen, der sie sehen darf (nur bei der Suche
 * über alle Konten). Gibt es keinen, bleibt sie offen, ohne Call, bis einer dazukommt. Liegen bleibt sie auch, wenn der
 * Treffer passt, sie über sein Konto aber nicht vorankommt; dann sucht AboAuftraege::ersetzen() mit nachfolger() reihum
 * einen Treffer eines anderen Kontos.
 */
final readonly class OffeneAdressauswahlen
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private Originalanzeigenablage $ablage,
        private BewertungRepository $bewertungen,
        private Textlesungsablage $textlesungen,
        private ?Webseitenablage $webseiten = null,
    ) {
    }

    /**
     * Die Suchen auf der Webseite der Firma, bei denen etwas aussteht (#327: Suche, Abruf oder Auswahl), nach denselben
     * Regeln wie die Auswahlen in der Originalanzeige; dazu muss die Stelle für den Treffer noch ausgeschrieben sein.
     *
     * @param Jobsuchender|null $nur null = alle Konten, auch verwaiste mit einem Treffer, der sie übernehmen kann
     *
     * @return list<OffeneWebseitensuche>
     */
    public function aufWebseite(?Jobsuchender $nur): array
    {
        if (null === $this->webseiten) {
            return [];
        }
        /** @var list<Anzeige> $anzeigen */
        $anzeigen = $this->entityManager->createQuery(
            'SELECT a FROM '.Anzeige::class.' a WHERE a.webseitensuche IS NOT NULL ORDER BY a.id',
        )->getResult();

        $offene = [];
        foreach ($anzeigen as $anzeige) {
            $suche = $this->webseiten->lesen($anzeige);
            $sichtungId = $suche?->auswahl->sichtungId;
            if (null === $suche || !$suche->istOffen() || null === $sichtungId) {
                continue;
            }
            $sichtung = $this->entityManager->find(Sichtung::class, $sichtungId);
            if (null !== $sichtung && $this->kannSuchen($sichtung, $anzeige)) {
                if (null === $nur || $sichtung->getJobsuchender()->getId() === $nur->getId()) {
                    $offene[] = new OffeneWebseitensuche($anzeige, $suche, $sichtung);
                }
                continue;
            }
            $nachfolger = null === $nur ? $this->nachfolger($anzeige, null, static fn (Sichtung $andere): bool => $andere->getStellenansicht()->istAusgeschrieben()) : null;
            if (null !== $nachfolger) {
                $offene[] = new OffeneWebseitensuche($anzeige, $suche, $nachfolger, true);
            }
        }

        return $offene;
    }

    /**
     * Ob für diesen Treffer (noch) auf der Webseite gesucht wird: Er passt (PassenderTreffer), darf die Anzeige sehen,
     * und die Stelle ist für ihn ausgeschrieben (E3).
     */
    public function kannSuchen(Sichtung $sichtung, Anzeige $anzeige): bool
    {
        return $this->darf($sichtung, $anzeige) && $sichtung->getStellenansicht()->istAusgeschrieben();
    }

    /**
     * Die Lesungen des Anzeigentexts durch die KI, die ausstehen (#326, #331), nach denselben Regeln wie die Auswahlen in
     * der Originalanzeige, aber mit kannLesen() statt „passt“: Der Treffer muss genau den gelesenen Text sehen und passen
     * bei ausgeschriebener Stelle (E3) oder eine Bewerbung sein. Eine Lesung für einen Text, den heute niemand mehr so
     * sieht, bleibt ohne Call liegen.
     *
     * @param Jobsuchender|null $nur null = alle Konten, auch verwaiste mit einem Treffer, der sie übernehmen kann
     *
     * @return list<OffeneTextlesung>
     */
    public function imText(?Jobsuchender $nur): array
    {
        /** @var list<Anzeige> $anzeigen */
        $anzeigen = $this->entityManager->createQuery(
            'SELECT a FROM '.Anzeige::class.' a WHERE a.textlesung IS NOT NULL ORDER BY a.id',
        )->getResult();

        $offene = [];
        foreach ($anzeigen as $anzeige) {
            $textlesung = $this->textlesungen->lesen($anzeige);
            $sichtungId = $textlesung?->auswahl->sichtungId;
            if (null === $textlesung || !$textlesung->auswahl->istOffen() || null === $sichtungId) {
                continue;
            }
            $sichtung = $this->entityManager->find(Sichtung::class, $sichtungId);
            if (null !== $sichtung && $this->kannLesen($sichtung, $anzeige, $textlesung)) {
                if (null === $nur || $sichtung->getJobsuchender()->getId() === $nur->getId()) {
                    $offene[] = new OffeneTextlesung($anzeige, $textlesung, $sichtung);
                }
                continue;
            }
            $nachfolger = null === $nur ? $this->textNachfolger($anzeige, $textlesung) : null;
            if (null !== $nachfolger) {
                $offene[] = new OffeneTextlesung($anzeige, $textlesung, $nachfolger, true);
            }
        }

        return $offene;
    }

    /**
     * Ob die KI den Text für diesen Treffer (noch) liest: Er darf die Anzeige sehen und sieht genau den gelesenen Text,
     * sein Konto ist freigegeben und ruht nicht, und er passt (PassenderTreffer) bei ausgeschriebener Stelle (E3) oder ist
     * eine Bewerbung, dann auch abgeschlossen, unter dem Mindest-Score oder nicht mehr ausgeschrieben (#331). Dieselbe
     * Regel für den Ersatzlauf (imText()) und für den Worker unmittelbar vor dem Call (AboAuftraege::textlesungErsetzen()).
     *
     * @param array<int, Bewertung>|null $bewertungen aktuelle Bewertungen nach ID der Sichtung; null = hier lesen
     */
    public function kannLesen(Sichtung $sichtung, Anzeige $anzeige, Textlesung $textlesung, ?array $bewertungen = null): bool
    {
        $ansicht = $sichtung->getStellenansicht();
        if (!$textlesung->giltFuer($ansicht->getBeschreibung()) || !\in_array($anzeige, $ansicht->getAnzeigen(), true)) {
            return false;
        }
        if ($sichtung->istBewerbung()) {
            $jobsuchender = $sichtung->getJobsuchender();

            return $sichtung->istTreffer() && $jobsuchender->istAutomatischBewerbenFreigegeben() && !$jobsuchender->ruht();
        }

        return $ansicht->istAusgeschrieben() && $this->darf($sichtung, $anzeige, $bewertungen);
    }

    /**
     * Wie nachfolger(), für das Lesen des Anzeigentexts (#326, #331): der nächste Treffer zur Stelle der Anzeige, für den
     * die KI den Text liest (kannLesen()), auch eine Bewerbung.
     */
    public function textNachfolger(Anzeige $anzeige, Textlesung $textlesung, ?Sichtung $nach = null): ?Sichtung
    {
        /** @var list<Sichtung> $sichtungen */
        $sichtungen = $this->entityManager->createQuery(
            'SELECT s FROM '.Sichtung::class.' s JOIN s.jobsuchender j
             WHERE s.stelle = :stelle AND s.istTreffer = true AND j.automatischBewerbenFreigegebenAm IS NOT NULL ORDER BY s.id',
        )->setParameter('stelle', $anzeige->getStelle())->getResult();
        $sichtungen = self::reihum($sichtungen, $nach);
        $bewertungen = $this->bewertungen->aktuelleVonSichtungen(array_map(static fn (Sichtung $sichtung): int => (int) $sichtung->getId(), $sichtungen));
        foreach ($sichtungen as $sichtung) {
            if ($this->kannLesen($sichtung, $anzeige, $textlesung, $bewertungen)) {
                return $sichtung;
            }
        }

        return null;
    }

    /**
     * @param Jobsuchender|null $nur null = alle Konten, auch verwaiste mit einem Treffer, der sie übernehmen kann
     *
     * @return list<OffeneAdressauswahl>
     */
    public function von(?Jobsuchender $nur): array
    {
        /** @var list<Anzeige> $anzeigen */
        $anzeigen = $this->entityManager->createQuery(
            'SELECT a FROM '.Anzeige::class.' a WHERE a.originalanzeigeAbgerufenAm IS NOT NULL ORDER BY a.id',
        )->getResult();

        $offene = [];
        foreach ($anzeigen as $anzeige) {
            $originalanzeige = $this->ablage->lesen($anzeige);
            $sichtungId = $originalanzeige?->auswahl->sichtungId;
            if (null === $originalanzeige || !$originalanzeige->auswahl->istOffen() || null === $sichtungId) {
                continue;
            }
            $sichtung = $this->entityManager->find(Sichtung::class, $sichtungId);
            if (null !== $sichtung && $this->darf($sichtung, $anzeige)) {
                if (null === $nur || $sichtung->getJobsuchender()->getId() === $nur->getId()) {
                    $offene[] = new OffeneAdressauswahl($anzeige, $originalanzeige, $sichtung);
                }
                continue;
            }
            $nachfolger = null === $nur ? $this->nachfolger($anzeige) : null;
            if (null !== $nachfolger) {
                $offene[] = new OffeneAdressauswahl($anzeige, $originalanzeige, $nachfolger, true);
            }
        }

        return $offene;
    }

    /**
     * Der nächste passende Treffer zur Stelle der Anzeige, der sie sehen darf: ohne $nach der älteste, sonst reihum der
     * nächste nach $nach, der zu einem anderen Konto gehört (für eine Auswahl, die über das Konto von $nach liegen
     * bleibt; AboAuftraege::ersetzen()).
     *
     * @param ?\Closure(Sichtung): bool $auch weitere Bedingung, etwa dass der Treffer den gelesenen Text sieht (#326)
     */
    public function nachfolger(Anzeige $anzeige, ?Sichtung $nach = null, ?\Closure $auch = null): ?Sichtung
    {
        /** @var list<Sichtung> $sichtungen */
        $sichtungen = $this->entityManager->createQuery(
            'SELECT s FROM '.Sichtung::class.' s JOIN s.jobsuchender j
             WHERE s.stelle = :stelle AND s.istTreffer = true AND s.bewerbungsstand IN (:offen) AND j.automatischBewerbenFreigegebenAm IS NOT NULL ORDER BY s.id',
        )->setParameter('stelle', $anzeige->getStelle())->setParameter('offen', [Bewerbungsstand::Neu, Bewerbungsstand::Interessant])->getResult();
        $sichtungen = self::reihum($sichtungen, $nach);
        $bewertungen = $this->bewertungen->aktuelleVonSichtungen(array_map(static fn (Sichtung $sichtung): int => (int) $sichtung->getId(), $sichtungen));
        foreach ($sichtungen as $sichtung) {
            if ($this->darf($sichtung, $anzeige, $bewertungen) && (null === $auch || $auch($sichtung))) {
                return $sichtung;
            }
        }

        return null;
    }

    /**
     * Ohne $nach unverändert, sonst nur die Treffer anderer Konten, reihum: erst die nach $nach, dann von vorn.
     *
     * @param list<Sichtung> $sichtungen nach ID sortiert
     *
     * @return list<Sichtung>
     */
    private static function reihum(array $sichtungen, ?Sichtung $nach): array
    {
        if (null === $nach) {
            return $sichtungen;
        }
        $konto = $nach->getJobsuchender()->getId();
        $sichtungen = array_values(array_filter($sichtungen, static fn (Sichtung $sichtung): bool => $sichtung->getJobsuchender()->getId() !== $konto));
        $danach = array_values(array_filter($sichtungen, static fn (Sichtung $sichtung): bool => $sichtung->getId() > $nach->getId()));

        return [...$danach, ...array_values(array_filter($sichtungen, static fn (Sichtung $sichtung): bool => $sichtung->getId() < $nach->getId()))];
    }

    /**
     * Ein passender Treffer (Konto freigegeben und nicht ruhend), der die Anzeige sehen darf.
     *
     * @param array<int, Bewertung>|null $bewertungen aktuelle Bewertungen nach ID der Sichtung; null = hier lesen
     */
    private function darf(Sichtung $sichtung, Anzeige $anzeige, ?array $bewertungen = null): bool
    {
        $id = (int) $sichtung->getId();
        $bewertungen ??= $this->bewertungen->aktuelleVonSichtungen([$id]);

        return PassenderTreffer::ist($sichtung, ($bewertungen[$id] ?? null)?->getScore())
            && \in_array($anzeige, $sichtung->getStellenansicht()->getAnzeigen(), true);
    }
}
