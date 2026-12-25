<?php

declare(strict_types=1);

namespace App\Service\Tagesmail;

/**
 * Der heutige Termin der Tagesmail (Konzept § 4.8, #260, #261): die gewählte Stunde (Standard 7 Uhr) in
 * Europe/Berlin, an den gewählten Wochentagen (Standard alle).
 *
 * Fällig ist ein Konto, wenn heute ein gewählter Wochentag ist, die Stunde heute erreicht ist, es heute noch keinen
 * Durchlauf hatte (gezählt ab 00:00) und die Tagesmail vor dem heutigen Termin eingeschaltet war. Der Scheduler prüft
 * stündlich; lief er zur Stunde nicht, holt ihn eine spätere Stunde desselben Tages nach. Wer nach der Stunde
 * einschaltet, ist erst am nächsten gewählten Tag fällig. Wer nach dem heutigen Durchlauf eine andere Stunde wählt,
 * bekommt heute keinen zweiten.
 */
final readonly class Tagesmailtermin
{
    public const int STANDARD_STUNDE = 7;

    /** ISO-Wochentage, 1 = Montag bis 7 = Sonntag */
    public const array ALLE_WOCHENTAGE = [1, 2, 3, 4, 5, 6, 7];

    /** Namen der ISO-Wochentage */
    public const array WOCHENTAGE = [1 => 'Montag', 2 => 'Dienstag', 3 => 'Mittwoch', 4 => 'Donnerstag', 5 => 'Freitag', 6 => 'Samstag', 7 => 'Sonntag'];

    public const string ZEITZONE = 'Europe/Berlin';

    private function __construct(
        /** Beginn des heutigen Tages, 00:00 in Europe/Berlin */
        public \DateTimeImmutable $tagesbeginn,
        /** Heutiger Termin, Stunde:00 in Europe/Berlin (auch an einem abgewählten Tag) */
        public \DateTimeImmutable $termin,
        /** Ob heute ein gewählter Wochentag ist */
        public bool $heuteGewaehlt,
    ) {
    }

    /**
     * @param int       $stunde     0 bis 23
     * @param list<int> $wochentage ISO-Wochentage
     */
    public static function fuer(\DateTimeImmutable $jetzt, int $stunde = self::STANDARD_STUNDE, array $wochentage = self::ALLE_WOCHENTAGE): self
    {
        $tagesbeginn = $jetzt->setTimezone(new \DateTimeZone(self::ZEITZONE))->setTime(0, 0);

        return new self($tagesbeginn, $tagesbeginn->setTime($stunde, 0), \in_array((int) $tagesbeginn->format('N'), $wochentage, true));
    }

    /**
     * Der erste Termin nach $zeitpunkt an einem gewählten Wochentag, etwa für die erste Mail nach dem Einschalten.
     *
     * @param int       $stunde     0 bis 23
     * @param list<int> $wochentage ISO-Wochentage, mindestens einer
     */
    public static function naechsterNach(\DateTimeImmutable $zeitpunkt, int $stunde, array $wochentage): \DateTimeImmutable
    {
        $tag = $zeitpunkt->setTimezone(new \DateTimeZone(self::ZEITZONE))->setTime(0, 0);
        // Heute und die nächsten 7 Tage: Ist nur der heutige Wochentag gewählt und die Stunde vorbei, kommt er in einer Woche
        for ($i = 0; $i <= 7; ++$i) {
            $termin = self::fuer($tag->modify(\sprintf('+%d days', $i)), $stunde, $wochentage);
            if ($termin->heuteGewaehlt && $termin->termin > $zeitpunkt) {
                return $termin->termin;
            }
        }

        throw new \InvalidArgumentException('Die Tagesmail braucht mindestens einen Wochentag.');
    }

    /**
     * Der Tag der nächsten Mail nach heute (00:00 in Europe/Berlin), gleich zu welcher Stunde: der nächste gewählte
     * Wochentag nach dem heutigen, bei nur einem gewählten Wochentag derselbe Tag in einer Woche. Bis zu diesem Tag
     * stehen die Termine in der heutigen Mail (#263).
     *
     * @param list<int> $wochentage ISO-Wochentage, mindestens einer
     */
    public static function naechsterMailtag(\DateTimeImmutable $jetzt, array $wochentage): \DateTimeImmutable
    {
        $heute = self::fuer($jetzt)->tagesbeginn;
        for ($i = 1; $i <= 7; ++$i) {
            $tag = $heute->modify(\sprintf('+%d days', $i));
            if (\in_array((int) $tag->format('N'), $wochentage, true)) {
                return $tag;
            }
        }

        throw new \InvalidArgumentException('Die Tagesmail braucht mindestens einen Wochentag.');
    }

    /**
     * Ob heute ein gewählter Wochentag ist und die Stunde erreicht ist.
     */
    public function istErreicht(\DateTimeImmutable $jetzt): bool
    {
        return $this->heuteGewaehlt && $jetzt >= $this->termin;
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
