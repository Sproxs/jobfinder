<?php

declare(strict_types=1);

namespace App\Service\Bewertung;

use App\Entity\Sichtung;
use App\Message\TrefferBewerten;
use App\Repository\BewertungRepository;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Schickt neue Treffer zum Bewerten an den Worker (Konzept § 3 „Bewerten und Nachholen“): eine Message
 * TrefferBewerten pro Treffer, der noch keine Bewertung hat. Ein Treffer, der wieder Treffer wird und schon eine
 * Bewertung hat, wird nicht erneut bewertet.
 *
 * Aufrufer sind die Wege, auf denen eine Sichtung zum Treffer wird: Sichten (nach dem Zuordnen und neues Sichten)
 * und „trotzdem aufnehmen“. Die Sichtungen müssen gespeichert sein.
 */
final readonly class BewertungAnstossen
{
    public function __construct(
        private BewertungRepository $bewertungen,
        private MessageBusInterface $bus,
    ) {
    }

    /**
     * @param list<Sichtung> $neueTreffer Sichtungen, die eben zum Treffer geworden sind
     */
    public function fuerNeueTreffer(array $neueTreffer): void
    {
        $ids = array_values(array_unique(array_map(
            static fn (Sichtung $sichtung): int => $sichtung->getId() ?? throw new \LogicException('Nur gespeicherte Sichtungen können bewertet werden.'),
            $neueTreffer,
        )));
        $mitBewertung = $this->bewertungen->sichtungenMitBewertung($ids);

        foreach ($ids as $id) {
            if (!\in_array($id, $mitBewertung, true)) {
                $this->bus->dispatch(new TrefferBewerten($id));
            }
        }
    }
}
