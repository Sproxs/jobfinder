<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\AutomatischeBewerbung;
use App\Entity\AutomatischeBewerbungZustand;
use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Entity\Versandmodus;
use App\Entity\Wartegrund;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ParameterType;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<AutomatischeBewerbung>
 */
class AutomatischeBewerbungRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AutomatischeBewerbung::class);
    }

    public function vonSichtung(Sichtung $sichtung): ?AutomatischeBewerbung
    {
        return $this->findOneBy(['sichtung' => $sichtung]);
    }

    /**
     * Vorbereitungen, die das Tageslimit vor dem angegebenen Zeitpunkt (Beginn des heutigen Kalendertags) angehalten hat,
     * älteste zuerst.
     *
     * @return list<AutomatischeBewerbung>
     */
    public function vomTageslimitAngehaltenVor(\DateTimeImmutable $vor): array
    {
        /* @var list<AutomatischeBewerbung> */
        return $this->createQueryBuilder('b')
            ->andWhere('b.zustand = :zustand')
            ->andWhere('b.tageslimitErreichtAm IS NOT NULL')
            ->andWhere('b.tageslimitErreichtAm < :vor')
            ->setParameter('zustand', AutomatischeBewerbungZustand::WirdVorbereitet)
            ->setParameter('vor', $vor)
            ->orderBy('b.angestossenAm', 'ASC')
            ->addOrderBy('b.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Vorbereitungen, deren nächster Schritt auf das Claude-Abo wartet (#306), älteste zuerst.
     *
     * @param Jobsuchender|null $jobsuchender null = aller Konten
     *
     * @return list<AutomatischeBewerbung>
     */
    public function wartenAufAbo(?Jobsuchender $jobsuchender = null): array
    {
        $abfrage = $this->createQueryBuilder('b')
            ->join('b.sichtung', 's')
            ->addSelect('s')
            ->andWhere('b.zustand = :zustand')
            ->andWhere('b.aboAuftragSeit IS NOT NULL')
            ->setParameter('zustand', AutomatischeBewerbungZustand::WirdVorbereitet)
            ->orderBy('b.aboAuftragSeit', 'ASC')
            ->addOrderBy('b.id', 'ASC');
        if (null !== $jobsuchender) {
            $abfrage->andWhere('s.jobsuchender = :jobsuchender')->setParameter('jobsuchender', $jobsuchender);
        }

        /* @var list<AutomatischeBewerbung> */
        return $abfrage->getQuery()->getResult();
    }

    /**
     * Vermerkt den Versand, bevor die Mail rausgeht (Festlegung 4, #303), aber nur, wenn die Bewerbung noch im erwarteten
     * Zustand ist. Ein einziges UPDATE mit Bedingung: Laufen zwei Versuche gleichzeitig, gewinnt genau einer. Versand,
     * Stand und Tagesgrenze prüft AutomatischeBewerbungVersand vorher in derselben Transaktion, mit gesperrtem Konto.
     *
     * @return bool ob vermerkt wurde
     */
    public function versandVermerken(AutomatischeBewerbung $bewerbung, AutomatischeBewerbungZustand $erwartet, bool $probelauf, \DateTimeImmutable $am): bool
    {
        $geaendert = $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE automatische_bewerbung SET zustand = :wird_verschickt, versand_vermerkt_am = :am, probelauf = :probelauf, geaendert_am = :am
             WHERE id = :id AND zustand = :erwartet',
            [
                'wird_verschickt' => AutomatischeBewerbungZustand::WirdVerschickt->value,
                'am' => $am->format('Y-m-d H:i:s'),
                'probelauf' => $probelauf,
                'id' => $bewerbung->getId(),
                'erwartet' => $erwartet->value,
            ],
            ['probelauf' => ParameterType::BOOLEAN],
        );
        if (1 !== $geaendert) {
            return false;
        }
        $this->getEntityManager()->refresh($bewerbung);

        return true;
    }

    /**
     * Wie viele Versände eines Kontos seit dem Zeitpunkt vermerkt sind, getrennt nach Probelauf und echt; auch ein
     * Versand, bei dem unklar blieb, ob die Mail ankam, zählt (Tagesgrenze, #303). Ein nicht begonnener Versand zählt
     * nicht, sein Vermerk wird zurückgenommen (AutomatischeBewerbung::versandNichtBegonnen()). AutomatischeBewerbungVersand
     * zählt nur, während er das Konto gesperrt hat.
     */
    public function vermerkteSeit(Jobsuchender $jobsuchender, \DateTimeImmutable $seit, bool $probelauf): int
    {
        return (int) $this->createQueryBuilder('b')
            ->select('COUNT(b.id)')
            ->join('b.sichtung', 's')
            ->andWhere('s.jobsuchender = :jobsuchender')
            ->andWhere('b.versandVermerktAm >= :seit')
            ->andWhere('b.probelauf = :probelauf')
            ->setParameter('jobsuchender', $jobsuchender)
            ->setParameter('seit', $seit)
            ->setParameter('probelauf', $probelauf)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Echte Versände eines Kontos, die seit dem Zeitpunkt vermerkt sind, außer dem Treffer selbst: verschickt, gerade im
     * Versand oder unklar, ob angekommen (90-Tage-Regel, #303). Ein nicht begonnener Versand fehlt, sein Vermerk ist
     * zurückgenommen; ein Probelauf zählt nicht.
     *
     * @return list<AutomatischeBewerbung>
     */
    public function echtVermerkteSeit(Jobsuchender $jobsuchender, \DateTimeImmutable $seit, Sichtung $ausser): array
    {
        /* @var list<AutomatischeBewerbung> */
        return $this->createQueryBuilder('b')
            ->addSelect('s')
            ->join('b.sichtung', 's')
            ->andWhere('s.jobsuchender = :jobsuchender')
            ->andWhere('s.id <> :ausser')
            ->andWhere('b.probelauf = false')
            ->andWhere('b.versandVermerktAm >= :seit')
            ->setParameter('jobsuchender', $jobsuchender)
            ->setParameter('ausser', $ausser->getId())
            ->setParameter('seit', $seit)
            ->getQuery()
            ->getResult();
    }

    /**
     * Bewerbungen, die verschickt werden können, je nach Versand des Kontos: versandfertige, bei „Echt“ auch die aus dem
     * Probelauf. Nur freigegebene Konten mit eingeschaltetem Versand; die übrigen Regeln prüft AutomatischeBewerbungVersand.
     *
     * @return list<AutomatischeBewerbung>
     */
    public function zumVersand(): array
    {
        /* @var list<AutomatischeBewerbung> */
        return $this->createQueryBuilder('b')
            ->addSelect('s', 'j')
            ->join('b.sichtung', 's')
            ->join('s.jobsuchender', 'j')
            ->andWhere('j.automatischBewerbenFreigegebenAm IS NOT NULL')
            ->andWhere('(b.zustand = :bereit AND j.versand IN (:eingeschaltet)) OR (b.zustand = :probelauf AND j.versand = :echt)')
            ->setParameter('bereit', AutomatischeBewerbungZustand::Bereit)
            ->setParameter('probelauf', AutomatischeBewerbungZustand::ProbelaufVerschickt)
            ->setParameter('eingeschaltet', [Versandmodus::Probelauf, Versandmodus::Echt])
            ->setParameter('echt', Versandmodus::Echt)
            ->orderBy('b.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Wartende Bewerbungen freigegebener Konten, deren einziger Grund „Keine Bewerbungsadresse“ ist (#325). Gefiltert
     * wird der Grund in PHP, weil die Gründe als JSON-Liste gespeichert sind.
     *
     * @return list<AutomatischeBewerbung>
     */
    public function wartenNurAufBewerbungsadresse(): array
    {
        /** @var list<AutomatischeBewerbung> $wartende */
        $wartende = $this->createQueryBuilder('b')
            ->addSelect('s', 'j')
            ->join('b.sichtung', 's')
            ->join('s.jobsuchender', 'j')
            ->andWhere('j.automatischBewerbenFreigegebenAm IS NOT NULL')
            ->andWhere('b.zustand = :wartet')
            ->setParameter('wartet', AutomatischeBewerbungZustand::Wartet)
            ->orderBy('b.id', 'ASC')
            ->getQuery()
            ->getResult();

        return array_values(array_filter($wartende, static fn (AutomatischeBewerbung $bewerbung): bool => [Wartegrund::KeineBewerbungsadresse] === $bewerbung->getGruende()));
    }

    /**
     * Im Probelauf verschickte Bewerbungen eines Kontos (Kandidaten fürs Nachholen nach dem Umschalten auf „Echt“).
     *
     * @return list<AutomatischeBewerbung>
     */
    public function imProbelaufVerschickt(Jobsuchender $jobsuchender): array
    {
        return $this->vonKontoImZustand($jobsuchender, AutomatischeBewerbungZustand::ProbelaufVerschickt);
    }

    /**
     * Versandfertige Bewerbungen eines Kontos, die noch nicht verschickt sind, auch nicht im Probelauf.
     *
     * @return list<AutomatischeBewerbung>
     */
    public function versandfertige(Jobsuchender $jobsuchender): array
    {
        return $this->vonKontoImZustand($jobsuchender, AutomatischeBewerbungZustand::Bereit);
    }

    /**
     * Alle automatischen Bewerbungen eines Kontos samt Treffer, für die Seite „Bewerbungen“ (#304).
     *
     * @return list<AutomatischeBewerbung>
     */
    public function vonKonto(Jobsuchender $jobsuchender): array
    {
        /* @var list<AutomatischeBewerbung> */
        return $this->createQueryBuilder('b')
            ->addSelect('s')
            ->join('b.sichtung', 's')
            ->andWhere('s.jobsuchender = :jobsuchender')
            ->setParameter('jobsuchender', $jobsuchender)
            ->orderBy('b.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * @return list<AutomatischeBewerbung>
     */
    private function vonKontoImZustand(Jobsuchender $jobsuchender, AutomatischeBewerbungZustand $zustand): array
    {
        /* @var list<AutomatischeBewerbung> */
        return $this->createQueryBuilder('b')
            ->addSelect('s')
            ->join('b.sichtung', 's')
            ->andWhere('s.jobsuchender = :jobsuchender')
            ->andWhere('b.zustand = :zustand')
            ->setParameter('jobsuchender', $jobsuchender)
            ->setParameter('zustand', $zustand)
            ->orderBy('b.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Versände, die vor dem Zeitpunkt vermerkt wurden und nicht abgeschlossen sind (Abbruch zwischen Vermerk und Ende).
     *
     * @return list<AutomatischeBewerbung>
     */
    public function versandHaengtSeit(\DateTimeImmutable $vor): array
    {
        /* @var list<AutomatischeBewerbung> */
        return $this->createQueryBuilder('b')
            ->andWhere('b.zustand = :zustand')
            ->andWhere('b.versandVermerktAm < :vor')
            ->setParameter('zustand', AutomatischeBewerbungZustand::WirdVerschickt)
            ->setParameter('vor', $vor)
            ->orderBy('b.id', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
