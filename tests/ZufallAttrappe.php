<?php

declare(strict_types=1);

namespace App\Tests;

use App\Service\AutomatischeBewerbung\Zufall;

/**
 * Festgelegter Zufall für Tests: gibt die Werte aus `werte` der Reihe nach zurück, danach immer das Minimum. Hält jeden
 * Aufruf mit seinen Grenzen fest.
 */
final class ZufallAttrappe implements Zufall
{
    /** @var list<array{int, int}> */
    public array $aufrufe = [];

    /**
     * @param list<int> $werte
     */
    public function __construct(public array $werte = [])
    {
    }

    public function zwischen(int $min, int $max): int
    {
        $this->aufrufe[] = [$min, $max];
        $wert = array_shift($this->werte) ?? $min;
        if ($wert < $min || $wert > $max) {
            throw new \LogicException(\sprintf('Festgelegter Zufall %d liegt nicht zwischen %d und %d.', $wert, $min, $max));
        }

        return $wert;
    }
}
