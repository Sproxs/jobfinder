<?php

declare(strict_types=1);

namespace App\Service\Tagesmail;

/**
 * Der Mailserver hat die Tagesmail angenommen, danach scheiterte das Vermerken (#269). Der Worker wiederholt die
 * Message wie bei jedem Fehler; scheitert sie endgültig, zählt das Konto trotzdem nicht als gescheitert, denn die Mail
 * ging raus (TagesmailScheitern).
 */
final class TagesmailVerschicktNichtVermerkt extends \RuntimeException
{
    public function __construct(int $jobsuchenderId, \Throwable $grund)
    {
        parent::__construct(\sprintf('Die Tagesmail für Konto %d wurde verschickt, aber nicht vermerkt.', $jobsuchenderId), previous: $grund);
    }
}
