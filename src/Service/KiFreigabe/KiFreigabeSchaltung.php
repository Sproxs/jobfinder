<?php

declare(strict_types=1);

namespace App\Service\KiFreigabe;

/**
 * Was das Schalten einer KI-Freigabe durch den Admin bewirkt hat und ob eine Mail an den Jobsuchenden rausging.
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
        /** Beim Erteilen: Der Jobsuchende hatte angefragt, die Freigabe ist ohne Zustimmungsschritt sofort zugestimmt */
        public bool $angefragt = false,
    ) {
    }
}
