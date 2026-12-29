<?php

declare(strict_types=1);

namespace App\Service\Bewerbungsadresse;

use App\Entity\Sichtung;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Zählt über alle Treffer, wie viele eine Bewerbungsadresse haben (#299, `app:bewerbungsadressen:zaehlen`). Gibt
 * keine Adressen aus, nur Zahlen. Je Treffer zählt der Text, den sein Jobsuchender sehen darf, mit den an der Anzeige
 * gespeicherten Adressen (Bewerbungsadressenablage). Speichert nichts.
 */
final readonly class Bewerbungsadresszaehlung
{
    private const int STAPEL = 200;

    public function __construct(
        private Bewerbungsadressenablage $ablage,
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function zaehlen(): Bewerbungsadresszahlen
    {
        /** @var list<int> $ids */
        $ids = $this->entityManager->createQuery('SELECT s.id FROM '.Sichtung::class.' s WHERE s.istTreffer = true ORDER BY s.id')
            ->getSingleColumnResult();

        $nachStand = array_fill_keys(array_map(static fn (Adressstand $stand): string => $stand->value, Adressstand::cases()), 0);
        $freemail = 0;
        $geaendert = 0;
        $entfernt = 0;
        foreach (array_chunk($ids, self::STAPEL) as $stapel) {
            /** @var list<Sichtung> $sichtungen */
            $sichtungen = $this->entityManager->getRepository(Sichtung::class)->findBy(['id' => $stapel]);
            foreach ($sichtungen as $sichtung) {
                $ergebnis = $this->ablage->fuerAnsicht($sichtung->getStellenansicht());
                ++$nachStand[$ergebnis->stand()->value];
                if (true === $ergebnis->bewerbungsadresse()?->freemail) {
                    ++$freemail;
                }
                if (null !== $sichtung->getBewerbungsadresseGeaendertAm()) {
                    null === $sichtung->getBewerbungsadresse() ? ++$entfernt : ++$geaendert;
                }
            }
            $this->entityManager->clear();
        }

        return new Bewerbungsadresszahlen(\count($ids), $nachStand, $freemail, $geaendert, $entfernt);
    }
}
