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
 * Findet die Auswahlen der Bewerbungsadresse, die ausstehen (Korrektur zu #300), für die Abo-Aufträge und den Ersatz
 * über den API-Key (AboAuftraege). Die Auswahl steht verschlüsselt an der Anzeige; gelesen werden deshalb alle Anzeigen
 * mit abgerufener Originalanzeige.
 *
 * Eine Auswahl gehört zum Treffer, für den sie begann, solange er besteht, passt (PassenderTreffer: neu mit Score ab 75
 * oder „Interessant“, Konto freigegeben und nicht ruhend) und die Anzeige sehen darf. Sonst ist sie verwaist; dann kann
 * sie ein passender Treffer eines anderen Kontos zur selben Anzeige übernehmen, der sie sehen darf (nur bei der Suche
 * über alle Konten). Gibt es keinen, bleibt sie offen, ohne Call, bis einer dazukommt.
 */
final readonly class OffeneAdressauswahlen
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private Originalanzeigenablage $ablage,
        private BewertungRepository $bewertungen,
    ) {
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
     * Der älteste passende Treffer zur Stelle der Anzeige, der sie sehen darf.
     */
    private function nachfolger(Anzeige $anzeige): ?Sichtung
    {
        /** @var list<Sichtung> $sichtungen */
        $sichtungen = $this->entityManager->createQuery(
            'SELECT s FROM '.Sichtung::class.' s JOIN s.jobsuchender j
             WHERE s.stelle = :stelle AND s.istTreffer = true AND s.bewerbungsstand IN (:offen) AND j.automatischBewerbenFreigegebenAm IS NOT NULL ORDER BY s.id',
        )->setParameter('stelle', $anzeige->getStelle())->setParameter('offen', [Bewerbungsstand::Neu, Bewerbungsstand::Interessant])->getResult();
        $bewertungen = $this->bewertungen->aktuelleVonSichtungen(array_map(static fn (Sichtung $sichtung): int => (int) $sichtung->getId(), $sichtungen));
        foreach ($sichtungen as $sichtung) {
            if ($this->darf($sichtung, $anzeige, $bewertungen)) {
                return $sichtung;
            }
        }

        return null;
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
