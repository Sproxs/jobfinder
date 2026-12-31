<?php

declare(strict_types=1);

namespace App\Service\Bewerbung;

use App\Entity\Bewerbungsstand;

/**
 * „Beworben am“ in der Tabelle der Bewerbungen (#329, F2, Konzept § 4.11): der Zeitpunkt, an dem der Treffer zuletzt
 * von „Neu“ oder „Interessant“ zu einer laufenden Bewerbung (Beworben, Gespräch, Angebot) wurde, sonst der erste
 * Wechsel zu einer laufenden Bewerbung. Ein versehentlicher Klick mit Rückweg über „Neu“ zählt so nicht, ein Wechsel
 * zwischen laufenden Ständen (Beworben → Gespräch → Beworben) auch nicht.
 */
final class BeworbenAm
{
    /** Laufende Bewerbung */
    public const array LAUFEND = [Bewerbungsstand::Beworben, Bewerbungsstand::Gespraech, Bewerbungsstand::Angebot];

    /** Stände vor einer Bewerbung */
    public const array VORHER = [Bewerbungsstand::Neu, Bewerbungsstand::Interessant];

    /**
     * @param list<array{?Bewerbungsstand, Bewerbungsstand, \DateTimeImmutable}> $verlauf Wechsel als [von, nach, am],
     *                                                                                    in beliebiger Reihenfolge
     *
     * @return ?\DateTimeImmutable null, wenn der Treffer nie eine laufende Bewerbung war
     */
    public static function aus(array $verlauf): ?\DateTimeImmutable
    {
        // Stabil nach Zeitpunkt; bei gleichem Zeitpunkt bleibt die übergebene Reihenfolge (aufsteigende IDs)
        usort($verlauf, static fn (array $a, array $b): int => $a[2] <=> $b[2]);

        $erster = null;
        $letzterAusVorher = null;
        foreach ($verlauf as [$von, $nach, $am]) {
            if (!\in_array($nach, self::LAUFEND, true)) {
                continue;
            }
            $erster ??= $am;
            if (\in_array($von, self::VORHER, true)) {
                $letzterAusVorher = $am;
            }
        }

        return $letzterAusVorher ?? $erster;
    }
}
