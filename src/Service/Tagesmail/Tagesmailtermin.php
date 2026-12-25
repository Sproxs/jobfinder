<?php

declare(strict_types=1);

namespace App\Service\Tagesmail;

/**
 * Der heutige Termin der Tagesmail (Konzept § 4.8, #260): 7 Uhr in Europe/Berlin, an allen Tagen. Uhrzeit und
 * Wochentage wählt jeder erst mit #261; bis dahin sind sie fest.
 *
 * Fällig ist ein Konto, wenn die Uhrzeit heute erreicht ist, es heute noch keinen Durchlauf hatte (gezählt ab 00:00)
 * und die Tagesmail vor dem heutigen Termin eingeschaltet war. Der Scheduler prüft stündlich; lief er zur Uhrzeit
 * nicht, holt ihn eine spätere Stunde desselben Tages nach. Wer nach der Uhrzeit einschaltet, ist erst am nächsten
 * Tag fällig.
 */
final readonly class Tagesmailtermin
{
    public const int STUNDE = 7;

    public const string ZEITZONE = 'Europe/Berlin';

    private function __construct(
        /** Beginn des heutigen Tages, 00:00 in Europe/Berlin */
        public \DateTimeImmutable $tagesbeginn,
        /** Heutiger Termin, STUNDE:00 in Europe/Berlin */
        public \DateTimeImmutable $termin,
    ) {
    }

    public static function fuer(\DateTimeImmutable $jetzt): self
    {
        $tagesbeginn = $jetzt->setTimezone(new \DateTimeZone(self::ZEITZONE))->setTime(0, 0);

        return new self($tagesbeginn, $tagesbeginn->setTime(self::STUNDE, 0));
    }

    public function istErreicht(\DateTimeImmutable $jetzt): bool
    {
        return $jetzt >= $this->termin;
    }

    /**
     * @param \DateTimeImmutable|null $eingeschaltetAm seit wann die Tagesmail eingeschaltet ist; null = aus
     * @param \DateTimeImmutable|null $eingeplantAm    letzter Durchlauf; null = noch keiner
     */
    public function istFaellig(?\DateTimeImmutable $eingeschaltetAm, ?\DateTimeImmutable $eingeplantAm, \DateTimeImmutable $jetzt): bool
    {
        return null !== $eingeschaltetAm
            && $this->istErreicht($jetzt)
            && $eingeschaltetAm < $this->termin
            && (null === $eingeplantAm || $eingeplantAm < $this->tagesbeginn);
    }
}
