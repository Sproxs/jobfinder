<?php

declare(strict_types=1);

namespace App\Service\Status;

/**
 * Stand eines Messenger-Transports für die Auslastung (Konzept § 4.7).
 */
final readonly class Warteschlange
{
    public function __construct(
        /** Name des Transports, z. B. `async` */
        public string $transport,
        /** Fällige Messages, die auf den Worker warten; die Messages in Arbeit zählen nicht dazu */
        public int $wartend,
        /** Messages, die absichtlich bis zu einem späteren Zeitpunkt warten (z. B. am Tageslimit bis 00:00); kein Stau */
        public int $spaeter,
        /** Wie lange die älteste wartende Message schon wartet, gerechnet ab dem Zeitpunkt, zu dem sie fällig wurde */
        public ?int $aeltesteWartetSekunden,
        /** Wann die nächste der Messages für später fällig wird */
        public ?\DateTimeImmutable $naechsteSpaetereAb,
        /** Messages, die ein Worker geholt hat und gerade verarbeitet; kein Stau */
        public int $inArbeit,
        /** Seit wann der Worker an der am längsten laufenden Message in Arbeit sitzt */
        public ?int $inArbeitSeitSekunden,
    ) {
    }
}
