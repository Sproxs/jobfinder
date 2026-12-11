<?php

declare(strict_types=1);

namespace App\Service\Ba;

use App\Schedule;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Scheduler\Trigger\TriggerInterface;

/**
 * Wann der nächste reguläre BA-Lauf startet, für „Erste Schritte“ auf der leeren Trefferliste.
 *
 * Der Scheduler startet reguläre Läufe in einem festen Takt (Schedule::baLaufTrigger()); dieselbe Rechnung liefert
 * hier den nächsten Termin, ohne den Zustand des Schedulers zu lesen. Läufe von Hand (`app:ba:lauf`) und Neustarts
 * des Schedulers verschieben ihn nicht. Ob der Scheduler überhaupt läuft, weiß der Heartbeat (LetzterHeartbeat).
 */
final readonly class NaechsterRegulaererLauf
{
    /** Null, wenn sich BA_LAUF_INTERVALL nicht lesen lässt; dann startet auch der Scheduler nicht */
    private ?TriggerInterface $takt;

    public function __construct(
        private ClockInterface $uhr,
        /* Abstand zwischen zwei regulären BA-Läufen wie im Scheduler, z. B. `4 hours`, `PT4H` oder `14400` */
        #[Autowire(env: 'BA_LAUF_INTERVALL')]
        string $intervall = Schedule::BA_LAUF_INTERVALL,
    ) {
        try {
            $takt = Schedule::baLaufTrigger($intervall);
        } catch (\Exception) {
            // Die Trefferliste soll an einem falsch gesetzten Intervall nicht scheitern; es fehlt nur der Zeitpunkt.
            $takt = null;
        }

        $this->takt = $takt;
    }

    /**
     * Start des nächsten regulären Laufs nach jetzt; null, wenn sich das Intervall nicht lesen lässt.
     */
    public function zeitpunkt(): ?\DateTimeImmutable
    {
        return $this->nach($this->uhr->now());
    }

    /**
     * Der Takt lesbar, z. B. „alle 4 Stunden“; null, wenn sich das Intervall nicht lesen lässt.
     */
    public function intervall(): ?string
    {
        $naechster = $this->zeitpunkt();
        $uebernaechster = null === $naechster ? null : $this->nach($naechster);
        if (null === $naechster || null === $uebernaechster) {
            return null;
        }

        return self::intervallLesbar($uebernaechster->getTimestamp() - $naechster->getTimestamp());
    }

    public static function intervallLesbar(int $sekunden): string
    {
        if (3600 === $sekunden) {
            return 'jede Stunde';
        }
        if (0 === $sekunden % 3600) {
            return \sprintf('alle %d Stunden', intdiv($sekunden, 3600));
        }
        if (0 === $sekunden % 60) {
            return \sprintf('alle %d Minuten', intdiv($sekunden, 60));
        }

        return \sprintf('alle %d Sekunden', $sekunden);
    }

    private function nach(\DateTimeImmutable $zeitpunkt): ?\DateTimeImmutable
    {
        try {
            return $this->takt?->getNextRunDate($zeitpunkt);
        } catch (\Exception) {
            // z. B. ein Intervall, das den Termin nicht weiterschiebt (`0 days`)
            return null;
        }
    }
}
