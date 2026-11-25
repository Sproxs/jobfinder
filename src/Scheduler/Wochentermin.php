<?php

declare(strict_types=1);

namespace App\Scheduler;

use Symfony\Component\Scheduler\Trigger\TriggerInterface;

/**
 * Einmal pro Woche an einem festen Wochentag zu einer festen Uhrzeit, z. B. `sunday 03:00`.
 *
 * Gerechnet wird in Ortszeit, damit die Uhrzeit über die Zeitumstellung gleich bleibt.
 * (Symfonys `every('1 week')` rechnet in festen Sekunden und verschiebt sich dabei um eine Stunde;
 * Cron-Ausdrücke bräuchten eine zusätzliche Abhängigkeit.)
 */
final readonly class Wochentermin implements TriggerInterface
{
    private const string MUSTER = '/^(monday|tuesday|wednesday|thursday|friday|saturday|sunday) ([01]\d|2[0-3]):([0-5]\d)$/i';

    private string $wochentag;
    private int $stunde;
    private int $minute;
    private \DateTimeZone $zeitzone;

    /**
     * @param string $termin englischer Wochentag und Uhrzeit (HH:MM), z. B. `sunday 03:00`
     */
    public function __construct(
        private string $termin,
        ?\DateTimeZone $zeitzone = null,
    ) {
        if (1 !== preg_match(self::MUSTER, $termin, $teile)) {
            throw new \InvalidArgumentException(\sprintf('Ungültiger Wochentermin „%s“, erwartet z. B. „sunday 03:00“ (englischer Wochentag, Uhrzeit HH:MM).', $termin));
        }

        $this->wochentag = strtolower($teile[1]);
        $this->stunde = (int) $teile[2];
        $this->minute = (int) $teile[3];
        $this->zeitzone = $zeitzone ?? new \DateTimeZone(date_default_timezone_get());
    }

    public function getNextRunDate(\DateTimeImmutable $run): \DateTimeImmutable
    {
        $ortszeit = $run->setTimezone($this->zeitzone);

        // Wochentag ab heute (heute zählt mit), dann die Uhrzeit setzen
        $termin = $ortszeit->modify($this->wochentag)->setTime($this->stunde, $this->minute);
        if ($termin <= $run) {
            $termin = $termin->modify('+7 days')->setTime($this->stunde, $this->minute);
        }

        return $termin;
    }

    public function __toString(): string
    {
        return 'wöchentlich, '.$this->termin;
    }
}
