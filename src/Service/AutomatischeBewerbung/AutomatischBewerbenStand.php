<?php

declare(strict_types=1);

namespace App\Service\AutomatischeBewerbung;

use App\Entity\Postfach;
use App\Entity\Versandmodus;

/**
 * Was die Seite „Bewerbungen“ zum automatischen Bewerben zeigt (#304): Versand samt Aus-Schalter, Tagesgrenze,
 * „Wartet auf dich“, geplante und verschickte Bewerbungen.
 */
final readonly class AutomatischBewerbenStand
{
    /**
     * @param list<AutomatischBewerbenZeile> $wartend
     * @param list<AutomatischBewerbenZeile> $geplant
     * @param list<AutomatischBewerbenZeile> $verschickt
     */
    public function __construct(
        public Versandmodus $versand,
        public int $schwelle,
        public int $tagesgrenze,
        /** So viele sind heute im jetzigen Versand (Probelauf oder echt) vermerkt */
        public int $heuteVerschickt,
        public bool $versandzeitJetzt,
        public \DateTimeImmutable $naechsterVersand,
        /** Warum gerade nichts vorbereitet wird (etwa ohne eigenen API-Key); null = es geht */
        public ?string $kontoSperrgrund,
        public ?Postfach $postfach,
        public array $wartend,
        public array $geplant,
        public array $verschickt,
        /** Ob die Tagesmail aus ist; dann meldet sie Verschicktes und Wartendes nicht (#305) */
        public bool $tagesmailAus = false,
        /**
         * Ab wann heute die nächste Mail ohne eigenes Zutun frühestens rausgeht (Beginn des Tages oder Abstand nach der
         * vorigen, #333); null = schon jetzt, noch nicht festgelegt, nichts geplant oder Tagesgrenze erreicht.
         */
        public ?\DateTimeImmutable $naechsteMailAb = null,
        /** Ob heute schon so viele vermerkt sind, wie die Tagesgrenze erlaubt; dann geht heute nichts mehr raus */
        public bool $tagesgrenzeErreicht = false,
        /** Beginn der Versandzeiten am nächsten Kalendertag (7:00 Europe/Berlin) */
        public ?\DateTimeImmutable $morgen = null,
    ) {
    }
}
