<?php

declare(strict_types=1);

namespace App\Service\Heartbeat;

/**
 * Meldet den Heartbeat an einen externen Überwachungsdienst (healthchecks.io, Konzept § 4.10).
 * Bleibt der Ping aus, schickt der Dienst dem PO eine Mail.
 *
 * Wirft nie: Ein fehlgeschlagener Ping darf den Heartbeat nicht scheitern lassen.
 */
interface HeartbeatPing
{
    /**
     * Ob eine Ping-URL gesetzt ist; ohne sie wird nicht gepingt.
     */
    public function istEingerichtet(): bool;

    public function pingen(): void;
}
