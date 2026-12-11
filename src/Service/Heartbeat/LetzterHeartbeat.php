<?php

declare(strict_types=1);

namespace App\Service\Heartbeat;

use App\Message\Heartbeat;
use App\Repository\EinstellungRepository;
use Symfony\Component\Clock\ClockInterface;

/**
 * Der letzte Heartbeat, den der Scheduler über den Worker gespeichert hat, und ob er überfällig ist: Dann laufen
 * Scheduler oder Worker nicht (Statusseite, „Erste Schritte“).
 */
final readonly class LetzterHeartbeat
{
    /** Drei verpasste Heartbeats (alle 5 Minuten) */
    public const int UEBERFAELLIG_NACH_MINUTEN = 15;

    public function __construct(
        private EinstellungRepository $einstellungen,
        private ClockInterface $uhr,
    ) {
    }

    public function zeitpunkt(): ?\DateTimeImmutable
    {
        $wert = $this->einstellungen->wert(Heartbeat::EINSTELLUNG);
        if (null === $wert) {
            return null;
        }

        $zeitpunkt = \DateTimeImmutable::createFromFormat(\DATE_ATOM, $wert);

        return false === $zeitpunkt ? null : $zeitpunkt;
    }

    /**
     * Auch ohne jeden Heartbeat überfällig.
     */
    public function istUeberfaellig(): bool
    {
        $zeitpunkt = $this->zeitpunkt();

        return null === $zeitpunkt
            || $zeitpunkt < $this->uhr->now()->modify(\sprintf('-%d minutes', self::UEBERFAELLIG_NACH_MINUTEN));
    }
}
