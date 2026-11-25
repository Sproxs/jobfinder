<?php

declare(strict_types=1);

namespace App\Service\Status;

use App\Message\Heartbeat;
use App\Repository\EinstellungRepository;
use App\Repository\QuellenLaufRepository;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;

/**
 * Sammelt die Daten für die Statusseite (Konzept § 4.7 Punkt 5).
 */
final readonly class Statusabfrage
{
    public const int ANZAHL_QUELLENLAEUFE = 50;

    /** Drei verpasste Heartbeats (alle 5 Minuten) */
    public const int HEARTBEAT_UEBERFAELLIG_NACH_MINUTEN = 15;

    public function __construct(
        private QuellenLaufRepository $quellenlaeufe,
        private EinstellungRepository $einstellungen,
        #[Autowire(service: 'messenger.transport.failed')]
        private MessageCountAwareInterface $failureTransport,
        private ClockInterface $uhr,
    ) {
    }

    public function abfragen(): Status
    {
        $letzterHeartbeat = $this->letzterHeartbeat();

        return new Status(
            $this->quellenlaeufe->letzte(self::ANZAHL_QUELLENLAEUFE),
            $this->failureTransport->getMessageCount(),
            $letzterHeartbeat,
            null === $letzterHeartbeat
                || $letzterHeartbeat < $this->uhr->now()->modify(\sprintf('-%d minutes', self::HEARTBEAT_UEBERFAELLIG_NACH_MINUTEN)),
        );
    }

    private function letzterHeartbeat(): ?\DateTimeImmutable
    {
        $wert = $this->einstellungen->wert(Heartbeat::EINSTELLUNG);
        if (null === $wert) {
            return null;
        }

        $zeitpunkt = \DateTimeImmutable::createFromFormat(\DATE_ATOM, $wert);

        return false === $zeitpunkt ? null : $zeitpunkt;
    }
}
