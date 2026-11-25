<?php

declare(strict_types=1);

namespace App\Service\Ba;

/**
 * Datumsgrenze `veroeffentlichtseit` einer BA-Abfrage im regulären Lauf (Konzept § 4.3):
 * Tage seit dem letzten erfolgreichen regulären Lauf + 1, beim allerersten Lauf ein Startwert.
 *
 * Gezählt werden Kalendertage in der Zeitzone von `$jetzt`, damit ein Lauf von gestern Abend
 * auch heute früh noch zwei Tage abdeckt.
 */
final class Veroeffentlichtseit
{
    public static function berechnen(?\DateTimeImmutable $letzterErfolg, \DateTimeImmutable $jetzt, int $startwert): int
    {
        if ($startwert < 1) {
            throw new \InvalidArgumentException(\sprintf('Der Startwert für veroeffentlichtseit muss mindestens 1 Tag sein, nicht %d.', $startwert));
        }
        if (null === $letzterErfolg) {
            return $startwert;
        }

        $heute = $jetzt->setTime(0, 0);
        $tagDesLaufs = $letzterErfolg->setTimezone($jetzt->getTimezone())->setTime(0, 0);
        if ($tagDesLaufs >= $heute) {
            return 1;
        }

        return (int) $tagDesLaufs->diff($heute)->days + 1;
    }
}
