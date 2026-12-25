<?php

declare(strict_types=1);

namespace App\Service\Tagesmail;

/**
 * Der Mailserver hat die Tagesmail angenommen, danach scheiterte das Vermerken (#269). Der Worker wiederholt die
 * Message wie bei jedem Fehler; scheitert sie endgültig, zählt das Konto nicht als gescheitert, sondern als
 * verschickt, denn die Mail ging raus (TagesmailScheitern vermerkt dann `letzte_tagesmail_am`).
 *
 * Der Code der Ausnahme ist der Zeitpunkt der Annahme als Unix-Zeit. So steht er auch im ErrorDetailsStamp, den
 * Symfony bei jedem gescheiterten Versuch an die Message hängt, und TagesmailScheitern findet ihn in späteren Versuchen
 * wieder, ohne dass eine eigene Klasse in der gespeicherten Message steht (Rollback, Konzept § 4.10).
 */
final class TagesmailVerschicktNichtVermerkt extends \RuntimeException
{
    /**
     * @param \DateTimeImmutable $angenommenAm wann der Mailserver die Mail angenommen hat
     */
    public function __construct(int $jobsuchenderId, public readonly \DateTimeImmutable $angenommenAm, \Throwable $grund)
    {
        parent::__construct(\sprintf('Die Tagesmail für Konto %d wurde verschickt, aber nicht vermerkt.', $jobsuchenderId), $angenommenAm->getTimestamp(), $grund);
    }
}
