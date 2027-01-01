<?php

declare(strict_types=1);

namespace App\Service\AutomatischeBewerbung;

use App\Entity\Bewerbungsstand;
use App\Entity\Sichtung;
use App\Entity\StandVerlauf;
use App\Repository\AutomatischeBewerbungRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Eine je Firma in 90 Tagen (Konzept § 4.12): Ging an dieselbe Firma (normalisiert, wie der Jobsuchende sie sieht) in
 * den letzten 90 Tagen schon eine Bewerbung? Zählt ein Wechsel eines anderen Treffers auf „Beworben“, automatisch oder
 * von Hand, gleich in welchem Stand er heute ist, und ein echter Versand eines anderen Treffers, der gerade läuft oder
 * bei dem unklar ist, ob er ankam (dessen Treffer bleibt auf „Neu“ oder „Gemerkt“). Eine Mail im Probelauf zählt nicht.
 *
 * Nach „Bewerben“ (#344, Regel 7, E10): Hat der Jobsuchende die Rückfrage bestätigt (`firma_bestaetigt_am`), zählen nur
 * Bewerbungen danach; eine später dazugekommene lässt die Bewerbung weiter warten. Für die Automatik ohne Bestätigung
 * bleibt die Regel unverändert.
 */
final readonly class FirmaInNeunzigTagen
{
    public const int TAGE = 90;

    public function __construct(
        private AutomatischeBewerbungRepository $bewerbungen,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Die jüngste Bewerbung an dieselbe Firma in den letzten 90 Tagen, die für diesen Treffer zählt; null = keine.
     */
    public function fruehere(Sichtung $sichtung, \DateTimeImmutable $jetzt): ?FruehereBewerbung
    {
        $firma = $sichtung->getStellenansicht()->getFirmaNormalisiert();
        $seit = $jetzt->modify(\sprintf('-%d days', self::TAGE));
        $bestaetigt = $sichtung->getFirmaBestaetigtAm();
        if (null !== $bestaetigt && $bestaetigt > $seit) {
            $seit = $bestaetigt->modify('+1 second');
        }
        $juengste = null;
        foreach ($this->bewerbungen->echtVermerkteSeit($sichtung->getJobsuchender(), $seit, $sichtung) as $andere) {
            // Die Abfrage filtert in der Datenbank; ein schon geladenes Objekt kann den Vermerk noch nicht kennen
            $am = $andere->getVersandVermerktAm() ?? $jetzt;
            if ($andere->getSichtung()->getStellenansicht()->getFirmaNormalisiert() === $firma && (null === $juengste || $am > $juengste->am)) {
                $juengste = new FruehereBewerbung($andere->getSichtung(), $am);
            }
        }
        /** @var list<StandVerlauf> $wechsel */
        $wechsel = $this->entityManager->createQuery(
            'SELECT v, s FROM '.StandVerlauf::class.' v JOIN v.sichtung s
             WHERE s.jobsuchender = :jobsuchender AND s.id <> :sichtung AND v.nach = :beworben AND v.am >= :seit',
        )
            ->setParameter('jobsuchender', $sichtung->getJobsuchender())
            ->setParameter('sichtung', $sichtung->getId())
            ->setParameter('beworben', Bewerbungsstand::Beworben)
            ->setParameter('seit', $seit)
            ->getResult();
        foreach ($wechsel as $eintrag) {
            if ($eintrag->getSichtung()->getStellenansicht()->getFirmaNormalisiert() === $firma && (null === $juengste || $eintrag->getAm() > $juengste->am)) {
                $juengste = new FruehereBewerbung($eintrag->getSichtung(), $eintrag->getAm());
            }
        }

        return $juengste;
    }

    public function schonBeworben(Sichtung $sichtung, \DateTimeImmutable $jetzt): bool
    {
        return null !== $this->fruehere($sichtung, $jetzt);
    }
}
