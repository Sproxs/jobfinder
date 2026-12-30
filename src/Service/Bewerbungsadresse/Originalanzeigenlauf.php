<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

use App\Entity\Bewerbungsstand;
use App\Entity\Sichtung;
use App\Repository\BewertungRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Ruft für alle passenden Treffer die Originalanzeige ab (#300, `app:originalanzeigen:abrufen`): neu mit Score ab 75 oder
 * bei „Interessant“, nur freigegebene Konten, die nicht ruhen (PassenderTreffer). Treffer bei „Interessant“ zuerst,
 * danach nach Score absteigend (Reihenfolge aus Festlegung 6). Nacheinander, gedrosselt (Hostdrossel); höchstens so viele
 * Abrufe wie angegeben, der Rest beim nächsten Lauf. Speichert nach jedem Treffer.
 */
final readonly class Originalanzeigenlauf
{
    public function __construct(
        private Originalanzeigenabruf $abruf,
        private EntityManagerInterface $entityManager,
        private BewertungRepository $bewertungen,
    ) {
    }

    /**
     * @param int|Abrufkontingent           $hoechstens  höchstens so viele Abrufe (Treffer mit angefragter Seite der
     *                                                   Firma), oder ein Kontingent, das sich der Lauf mit anderen teilt
     * @param ?\Closure(Abrufausgang): void $nachTreffer nach jedem Treffer aufgerufen, etwa für einen Fortschritt
     *
     * @return array<string, int> Treffer je Abrufausgang (Wert des Enums)
     */
    public function laufen(int|Abrufkontingent $hoechstens, ?\Closure $nachTreffer = null): array
    {
        $kontingent = $hoechstens instanceof Abrufkontingent ? $hoechstens : new Abrufkontingent(max(0, $hoechstens));
        $zahlen = array_fill_keys(array_map(static fn (Abrufausgang $ausgang): string => $ausgang->value, Abrufausgang::cases()), 0);
        if ($kontingent->istErschoepft()) {
            return $zahlen;
        }
        foreach ($this->passendeTreffer() as $sichtung) {
            if ($kontingent->istErschoepft()) {
                break;
            }
            $ausgang = $this->abruf->fuerTreffer($sichtung);
            $this->entityManager->flush();
            ++$zahlen[$ausgang->value];
            if ($ausgang->istAbruf()) {
                $kontingent->verbrauchen();
            }
            if (null !== $nachTreffer) {
                $nachTreffer($ausgang);
            }
        }

        return $zahlen;
    }

    /**
     * @return list<Sichtung>
     */
    private function passendeTreffer(): array
    {
        /** @var list<Sichtung> $kandidaten */
        $kandidaten = $this->entityManager->createQuery(
            'SELECT s, j FROM '.Sichtung::class.' s JOIN s.jobsuchender j
             WHERE s.istTreffer = true AND s.bewerbungsstand IN (:offen) AND j.automatischBewerbenFreigegebenAm IS NOT NULL
             ORDER BY s.id',
        )->setParameter('offen', [Bewerbungsstand::Neu, Bewerbungsstand::Interessant])->getResult();

        $bewertungen = $this->bewertungen->aktuelleVonSichtungen(array_map(static fn (Sichtung $sichtung): int => (int) $sichtung->getId(), $kandidaten));
        $scores = [];
        $passend = [];
        foreach ($kandidaten as $sichtung) {
            $score = ($bewertungen[(int) $sichtung->getId()] ?? null)?->getScore();
            if (PassenderTreffer::ist($sichtung, $score)) {
                $passend[] = $sichtung;
                $scores[(int) $sichtung->getId()] = $score ?? -1;
            }
        }
        usort($passend, static fn (Sichtung $a, Sichtung $b): int => [Bewerbungsstand::Interessant === $b->getBewerbungsstand(), $scores[(int) $b->getId()], (int) $a->getId()]
            <=> [Bewerbungsstand::Interessant === $a->getBewerbungsstand(), $scores[(int) $a->getId()], (int) $b->getId()]);

        return $passend;
    }
}
