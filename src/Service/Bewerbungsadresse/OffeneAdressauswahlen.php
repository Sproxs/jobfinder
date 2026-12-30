<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

use App\Entity\Anzeige;
use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Findet die Auswahlen der Bewerbungsadresse, die ausstehen (Korrektur zu #300), für die Abo-Aufträge und den Ersatz
 * über den API-Key (AboAuftraege). Die Auswahl steht verschlüsselt an der Anzeige; gelesen werden deshalb alle Anzeigen
 * mit abgerufener Originalanzeige.
 *
 * Eine Auswahl gehört zum Treffer, für den sie begann, solange er besteht, sein Konto für das automatische Bewerben
 * freigegeben ist und er die Anzeige sehen darf. Sonst ist sie verwaist; dann kann sie ein Treffer eines anderen
 * freigegebenen Kontos zur selben Anzeige übernehmen (nur bei der Suche über alle Konten).
 */
final readonly class OffeneAdressauswahlen
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private Originalanzeigenablage $ablage,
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
            if (null !== $sichtung && self::darf($sichtung, $anzeige)) {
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
     * Der älteste Treffer eines anderen freigegebenen Kontos, der die Anzeige sehen darf.
     */
    private function nachfolger(Anzeige $anzeige): ?Sichtung
    {
        /** @var list<Sichtung> $sichtungen */
        $sichtungen = $this->entityManager->createQuery(
            'SELECT s FROM '.Sichtung::class.' s JOIN s.jobsuchender j
             WHERE s.stelle = :stelle AND s.istTreffer = true AND j.automatischBewerbenFreigegebenAm IS NOT NULL ORDER BY s.id',
        )->setParameter('stelle', $anzeige->getStelle())->getResult();
        foreach ($sichtungen as $sichtung) {
            if (self::darf($sichtung, $anzeige)) {
                return $sichtung;
            }
        }

        return null;
    }

    private static function darf(Sichtung $sichtung, Anzeige $anzeige): bool
    {
        return $sichtung->getJobsuchender()->istAutomatischBewerbenFreigegeben()
            && \in_array($anzeige, $sichtung->getStellenansicht()->getAnzeigen(), true);
    }
}
