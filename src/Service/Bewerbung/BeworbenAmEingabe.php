<?php

declare(strict_types=1);

namespace App\Service\Bewerbung;

/**
 * Liest das eigene Datum „Beworben am“ aus dem Formular der Detailansicht (#330, Konzept § 4.11): ein Tag als
 * `JJJJ-MM-TT`, wie ihn ein Datumsfeld schickt, frühestens {@see self::FRUEHESTENS} und höchstens heute nach
 * Europe/Berlin. Leer heißt „automatisch“ (null).
 */
final class BeworbenAmEingabe
{
    public const string ZEITZONE = 'Europe/Berlin';

    /** Untergrenze gegen Tippfehler wie `0000-01-01`, die PostgreSQL ablehnt (500 beim Speichern). */
    public const string FRUEHESTENS = '2000-01-01';

    /**
     * @return ?\DateTimeImmutable der Tag um Mitternacht in Europe/Berlin; null bei leerer Eingabe
     *
     * @throws \InvalidArgumentException mit einem Hinweis für den Jobsuchenden, wenn das Datum ungültig ist oder in
     *                                   der Zukunft liegt
     */
    public static function lesen(string $eingabe, \DateTimeImmutable $jetzt): ?\DateTimeImmutable
    {
        $eingabe = trim($eingabe);
        if ('' === $eingabe) {
            return null;
        }

        $zone = new \DateTimeZone(self::ZEITZONE);
        $tag = 1 === preg_match('/^\d{4}-\d{2}-\d{2}$/', $eingabe)
            ? \DateTimeImmutable::createFromFormat('!Y-m-d', $eingabe, $zone)
            : false;
        if (false === $tag || $tag->format('Y-m-d') !== $eingabe) {
            throw new \InvalidArgumentException('„Beworben am“ ist kein gültiges Datum. Das Datum ist unverändert.');
        }

        if ($eingabe < self::FRUEHESTENS) {
            throw new \InvalidArgumentException('„Beworben am“ ist kein gültiges Datum: frühestens 01.01.2000. Das Datum ist unverändert.');
        }

        if ($eingabe > $jetzt->setTimezone($zone)->format('Y-m-d')) {
            throw new \InvalidArgumentException('Das Datum liegt in der Zukunft. „Beworben am“ ist höchstens heute; das Datum ist unverändert.');
        }

        return $tag;
    }
}
