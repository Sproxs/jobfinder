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

    /** Der Takt lesbar, aus dem konfigurierten Intervall; null, wenn er sich nicht in Worte fassen lässt */
    private ?string $taktLesbar;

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
        $this->taktLesbar = null === $takt ? null : self::taktLesbar($intervall);
    }

    /**
     * Start des nächsten regulären Laufs nach jetzt; null, wenn sich das Intervall nicht lesen lässt.
     */
    public function zeitpunkt(): ?\DateTimeImmutable
    {
        return $this->nach($this->uhr->now());
    }

    /**
     * Der Takt lesbar, z. B. „alle 4 Stunden“ oder „jeden Tag“; null, wenn sich das Intervall nicht lesen lässt oder
     * Kalender- und Zeitangaben mischt (`1 day 12 hours`).
     *
     * Der Text kommt aus dem konfigurierten Intervall, nicht aus dem Abstand zweier Termine: `1 day` hat am Tag der
     * Zeitumstellung 23 oder 25 Stunden, `1 month` 28 bis 31 Tage.
     */
    public function intervall(): ?string
    {
        return null === $this->zeitpunkt() ? null : $this->taktLesbar;
    }

    /**
     * Abstand zwischen den nächsten beiden regulären Läufen in Sekunden, für den Vergleich mit der Laufzeit in der
     * Auslastung (Konzept § 4.7); null, wenn sich das Intervall nicht lesen lässt.
     */
    public function taktSekunden(): ?int
    {
        $naechster = $this->zeitpunkt();
        $uebernaechster = null === $naechster ? null : $this->nach($naechster);

        return null === $naechster || null === $uebernaechster ? null : $uebernaechster->getTimestamp() - $naechster->getTimestamp();
    }

    public static function intervallLesbar(int $sekunden): string
    {
        [$anzahl, $einzahl, $mehrzahl] = match (true) {
            0 === $sekunden % 3600 => [intdiv($sekunden, 3600), 'jede Stunde', 'Stunden'],
            0 === $sekunden % 60 => [intdiv($sekunden, 60), 'jede Minute', 'Minuten'],
            default => [$sekunden, 'jede Sekunde', 'Sekunden'],
        };

        return 1 === $anzahl ? $einzahl : \sprintf('alle %d %s', $anzahl, $mehrzahl);
    }

    /**
     * Liest das Intervall wie Symfonys PeriodicalTrigger: Sekunden, ISO 8601 und einzelne Zeiteinheiten (`4 hours`)
     * sind eine feste Zahl Sekunden, alles andere eine Kalenderangabe wie `1 day`, `2 weeks` oder `1 month`.
     */
    private static function taktLesbar(string $intervall): ?string
    {
        try {
            if (ctype_digit($intervall)) {
                return self::intervallLesbar((int) $intervall);
            }
            if (str_starts_with($intervall, 'P')) {
                return self::intervallLesbar(self::sekunden(new \DateInterval($intervall)));
            }
            $angabe = \DateInterval::createFromDateString($intervall);
        } catch (\Exception) {
            // seit PHP 8.3 DateMalformedIntervalStringException statt false
            return null;
        }

        $uhrzeit = $angabe->h * 3600 + $angabe->i * 60 + $angabe->s;
        $kalender = array_filter(['Jahr' => $angabe->y, 'Monat' => $angabe->m, 'Tag' => $angabe->d]);
        if ([] === $kalender) {
            return $uhrzeit > 0 ? self::intervallLesbar($uhrzeit) : null;
        }
        if (0 !== $uhrzeit || 1 !== \count($kalender)) {
            return null;
        }

        $einheit = array_key_first($kalender);
        $anzahl = $kalender[$einheit];
        if ($anzahl <= 0) {
            return null;
        }

        return match ($einheit) {
            'Jahr' => 1 === $anzahl ? 'jedes Jahr' : \sprintf('alle %d Jahre', $anzahl),
            'Monat' => 1 === $anzahl ? 'jeden Monat' : \sprintf('alle %d Monate', $anzahl),
            'Tag' => match (true) {
                7 === $anzahl => 'jede Woche',
                0 === $anzahl % 7 => \sprintf('alle %d Wochen', intdiv($anzahl, 7)),
                1 === $anzahl => 'jeden Tag',
                default => \sprintf('alle %d Tage', $anzahl),
            },
        };
    }

    /** Sekunden eines Intervalls, gerechnet wie im PeriodicalTrigger (ab 01.01.1970, ein Monat also 31 Tage) */
    private static function sekunden(\DateInterval $intervall): int
    {
        return (new \DateTimeImmutable('@0'))->add($intervall)->getTimestamp();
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
