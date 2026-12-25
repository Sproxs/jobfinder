<?php

declare(strict_types=1);

namespace App\Service\Tagesmail;

/**
 * Der Durchlauf hatte nichts zu melden, es ging also keine Mail raus, und das Vermerken scheiterte (#269). Der Worker
 * wiederholt die Message wie bei jedem Fehler; scheitert sie endgültig, zählt das Konto nicht als gescheitert, denn es
 * war keine Mail fällig (TagesmailScheitern).
 */
final class TagesmailOhneMailNichtVermerkt extends \RuntimeException
{
    public function __construct(int $jobsuchenderId, \Throwable $grund)
    {
        parent::__construct(\sprintf('Der Durchlauf der Tagesmail für Konto %d ohne Mail wurde nicht vermerkt.', $jobsuchenderId), previous: $grund);
    }
}
