<?php

declare(strict_types=1);

namespace App\Tests;

use App\Service\Heartbeat\HeartbeatPing;

/**
 * Ping ohne Netz: zählt die Pings und führt optional bei jedem Ping eine Prüfung aus.
 */
final class HeartbeatPingAttrappe implements HeartbeatPing
{
    public int $pings = 0;

    /** @var (\Closure(): void)|null */
    public ?\Closure $beimPing = null;

    public function __construct(public bool $eingerichtet = true)
    {
    }

    public function istEingerichtet(): bool
    {
        return $this->eingerichtet;
    }

    public function pingen(): void
    {
        ++$this->pings;
        if (null !== $this->beimPing) {
            ($this->beimPing)();
        }
    }
}
