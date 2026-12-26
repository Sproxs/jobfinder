<?php

declare(strict_types=1);

namespace App\Service\KiFreigabe;

use App\Entity\KiFunktion;

/**
 * Was das Speichern einer KI-Freigabe durch den Admin bewirkt hat und ob eine Mail an den Jobsuchenden rausging.
 * UNVERAENDERT heißt: keine Funktion angehakt und keine offene Freigabe, also nichts erteilt (#287).
 */
final readonly class KiFreigabeSchaltung
{
    public const string ERTEILT = 'erteilt';
    public const string GEAENDERT = 'geaendert';
    public const string AUSGESCHALTET = 'ausgeschaltet';
    public const string UNVERAENDERT = 'unveraendert';

    public function __construct(
        /** @var self::ERTEILT|self::GEAENDERT|self::AUSGESCHALTET|self::UNVERAENDERT */
        public string $art,
        public bool $mailVerschickt,
        /**
         * Beim Erteilen: Der Jobsuchende hatte angefragt, die Freigabe ist ohne Zustimmungsschritt sofort zugestimmt;
         * false, wenn davon keine Funktion sofort wirkt (nur Anschreiben auf eine Anfrage von vor #288).
         */
        public bool $angefragt = false,
        /** @var list<KiFunktion> Beim Erteilen und Ändern: die freigegebenen Funktionen danach */
        public array $funktionen = [],
        /** @var list<KiFunktion> Beim Ändern: dazugekommene Funktionen (warten auf Zustimmung) */
        public array $dazu = [],
        /** @var list<KiFunktion> Beim Ändern: weggefallene Funktionen */
        public array $weg = [],
        /** Beim Ändern: ob sich das Tageslimit des Admins geändert hat */
        public bool $tageslimitGeaendert = false,
        /** Beim Ändern: ob sich das Tageslimit für Anschreiben geändert hat (#288) */
        public bool $tageslimitAnschreibenGeaendert = false,
        /**
         * @var list<KiFunktion> Beim Erteilen nach einer Anfrage: Funktionen, die trotzdem auf Zustimmung warten, weil
         *                       der Hinweis beim Anfragen sie nicht nannte (Anschreiben bei Anfragen von vor #288)
         */
        public array $wartend = [],
    ) {
    }
}
