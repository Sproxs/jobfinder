<?php

declare(strict_types=1);

namespace App\Service\AutomatischeBewerbung;

use App\Entity\Wartegrund;

/**
 * Der Anhang lässt sich nicht bilden; die Bewerbung wartet mit dem Grund (Festlegung 7, #303).
 */
final class AnhangNichtMoeglich extends \RuntimeException
{
    public function __construct(public readonly Wartegrund $grund)
    {
        parent::__construct('Anhang nicht möglich: '.$grund->value);
    }
}
