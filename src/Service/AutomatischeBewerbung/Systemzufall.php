<?php

declare(strict_types=1);

namespace App\Service\AutomatischeBewerbung;

final class Systemzufall implements Zufall
{
    public function zwischen(int $min, int $max): int
    {
        return random_int($min, $max);
    }
}
