<?php

declare(strict_types=1);

namespace App\Service\Status;

use App\Repository\JobsuchenderRepository;
use App\Service\Llm\Kalendertag;
use Psr\Clock\ClockInterface;

/**
 * Zählt den Versand der Tagesmails von heute für die Statusseite (Konzept § 4.8, #269). „Heute“ beginnt um 00:00 in
 * Europe/Berlin (Kalendertag), wie beim LLM-Verbrauch.
 *
 * Verschickt zählt ein Konto, dessen Tagesmail der Mailserver heute angenommen hat (`letzte_tagesmail_am`), auch die
 * letzte Mail nach 60 Tagen ohne Nutzung, die die Tagesmail danach ausschaltet, und eine angenommene Mail, deren
 * Durchlauf sich nicht vermerken ließ (TagesmailScheitern). Ein Durchlauf ohne fällige Mail zählt nie. Gescheitert zählt ein Konto, dessen
 * Durchlauf heute auch nach allen Wiederholungen scheiterte, ohne dass der Mailserver die Mail annahm
 * (`tagesmail_zuletzt_gescheitert_am`, TagesmailScheitern),
 * solange danach keine Tagesmail rausging; geht sie später am selben Tag doch raus, zählt sie nur als verschickt.
 * Probemail und Vorschau ändern keines der beiden Felder.
 */
final readonly class Tagesmailversandabfrage
{
    public function __construct(
        private JobsuchenderRepository $jobsuchende,
        private ClockInterface $uhr,
    ) {
    }

    public function abfragen(): Tagesmailversand
    {
        $heute = Kalendertag::beginn($this->uhr->now());

        return new Tagesmailversand(
            $this->jobsuchende->zahlMitTagesmail(),
            $this->jobsuchende->zahlTagesmailVerschicktSeit($heute),
            $this->jobsuchende->zahlTagesmailGescheitertSeit($heute),
        );
    }
}
