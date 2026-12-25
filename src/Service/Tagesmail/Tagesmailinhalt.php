<?php

declare(strict_types=1);

namespace App\Service\Tagesmail;

/**
 * Was in einer Tagesmail steht (Konzept § 4.8, #259): oben die Termine von heute bis zum Tag der nächsten Mail (#263),
 * dann die Bewerbungen, an denen Funkstille besteht und noch zu melden ist (#264), dann der Hinweis auf eine
 * ausgefallene KI-Bewertung (#265), dann höchstens Tagesmailauswahl::HOECHSTENS_EINZELN Treffer einzeln, der Rest nur
 * als Zahl mit Link zur Trefferliste.
 */
final readonly class Tagesmailinhalt
{
    /**
     * @param list<Tagesmailtreffer>       $einzeln    Score absteigend, dann ohne Score, jeweils neueste zuerst
     * @param int                          $weitere    Zahl der übrigen Treffer („und X weitere“)
     * @param list<Tagesmailtermineintrag> $termine    nach Datum und Uhrzeit, ganztägige zuerst
     * @param list<Tagesmailfunkstille>    $funkstille längste Funkstille zuerst
     */
    public function __construct(
        public array $einzeln,
        public int $weitere,
        /** Link zur Trefferliste mit dem Stand Neu, beginnt mit `DEFAULT_URI` */
        public string $trefferlisteLink,
        public array $termine = [],
        public array $funkstille = [],
        /** Hinweis auf eine ausgefallene KI-Bewertung (#265); null = keiner */
        public ?Tagesmailbewertungsausfall $bewertungsausfall = null,
    ) {
    }

    /**
     * Zahl aller neuen Treffer, einzeln und als Rest.
     */
    public function anzahl(): int
    {
        return \count($this->einzeln) + $this->weitere;
    }

    /**
     * Ob es nichts zu melden gibt: keine neuen Treffer, keine Termine, keine Funkstille und kein Hinweis auf eine
     * ausgefallene KI-Bewertung. Dann geht keine Mail raus.
     */
    public function istLeer(): bool
    {
        return 0 === $this->anzahl() && [] === $this->termine && [] === $this->funkstille && null === $this->bewertungsausfall;
    }

    /**
     * IDs der Sichtungen, deren Funkstille diese Mail meldet (#264).
     *
     * @return list<int>
     */
    public function funkstilleSichtungen(): array
    {
        return array_map(static fn (Tagesmailfunkstille $eintrag): int => $eintrag->sichtungId, $this->funkstille);
    }
}
