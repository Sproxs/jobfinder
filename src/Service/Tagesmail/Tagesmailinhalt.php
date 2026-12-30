<?php

declare(strict_types=1);

namespace App\Service\Tagesmail;

/**
 * Was in einer Tagesmail steht (Konzept § 4.8, #259): ganz oben, was beim automatischen Bewerben verschickt wurde und
 * was neu wartet (#305, nur bei freigegebenen Konten), dann die Termine von heute bis zum Tag der nächsten Mail (#263),
 * dann die Bewerbungen, an denen Funkstille besteht und noch zu melden ist (#264), dann der Hinweis auf eine
 * ausgefallene KI-Bewertung (#265), dann höchstens Tagesmailauswahl::HOECHSTENS_EINZELN Treffer einzeln, der Rest nur
 * als Zahl mit Link zur Trefferliste. Ist es die letzte Tagesmail eines ungenutzten Kontos (#266, Tagesmailende), steht
 * am Ende, warum sie die letzte ist. Eine Probemail (#267, Probemail) sagt oben, dass sie eine ist, und kommt auch ohne
 * Treffer.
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
        /** Ob es die letzte Tagesmail ist, weil das Konto Tagesmailende::FRIST_TAGE Tage ungenutzt war (#266) */
        public bool $letzte = false,
        /** Ob es eine Probemail aus den Einstellungen ist (#267) */
        public bool $probe = false,
        /** Verschickte und neu wartende automatische Bewerbungen (#305); null = Konto nicht freigegeben */
        public ?Tagesmailbewerbungen $bewerbungen = null,
    ) {
    }

    /**
     * Derselbe Inhalt als letzte Tagesmail eines ungenutzten Kontos (#266).
     */
    public function alsLetzte(): self
    {
        return new self($this->einzeln, $this->weitere, $this->trefferlisteLink, $this->termine, $this->funkstille, $this->bewertungsausfall, true, $this->probe, $this->bewerbungen);
    }

    /**
     * Derselbe Inhalt als Probemail aus den Einstellungen (#267).
     */
    public function alsProbe(): self
    {
        return new self($this->einzeln, $this->weitere, $this->trefferlisteLink, $this->termine, $this->funkstille, $this->bewertungsausfall, $this->letzte, true, $this->bewerbungen);
    }

    /**
     * Zahl aller neuen Treffer, einzeln und als Rest.
     */
    public function anzahl(): int
    {
        return \count($this->einzeln) + $this->weitere;
    }

    /**
     * Ob es nichts zu melden gibt: keine neuen Treffer, keine Termine, keine Funkstille, kein Hinweis auf eine
     * ausgefallene KI-Bewertung, nichts zum automatischen Bewerben, das allein eine Mail auslöst (#305), nicht die
     * letzte Tagesmail (#266) und keine Probemail (#267). Dann geht keine Mail raus.
     */
    public function istLeer(): bool
    {
        return !$this->letzte && !$this->probe && 0 === $this->anzahl() && [] === $this->termine && [] === $this->funkstille && null === $this->bewertungsausfall
            && true !== $this->bewerbungen?->loestMailAus();
    }

    /**
     * Ob die Mail oben einen Abschnitt zum automatischen Bewerben hat (#305).
     */
    public function hatBewerbungen(): bool
    {
        return true === $this->bewerbungen?->hatInhalt();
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
