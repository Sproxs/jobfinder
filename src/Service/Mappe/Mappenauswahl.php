<?php

declare(strict_types=1);

namespace App\Service\Mappe;

use App\Service\Dokument\Dokumenteintrag;

/**
 * Welche Dokumente in der Bewerbungsmappe eines Treffers zur Wahl stehen, in welcher Reihenfolge und welche
 * vorausgewählt sind (Glossar „Bewerbungsmappe“, Konzept § 4.11, #217).
 *
 * - Zur Wahl: die allgemeinen Dokumente und die Dokumente dieses Treffers, nicht die anderer Treffer.
 * - Reihenfolge: Anschreiben, Lebenslauf, Zeugnisse, Sonstiges; innerhalb einer Art nach Titel (deutsche Sortierung,
 *   ohne Groß/klein), bei gleichem Titel in der Reihenfolge des Hochladens. Nicht entschlüsselbare Dokumente stehen am
 *   Ende ihrer Art.
 * - Vorausgewählt: alle Dokumente dieses Treffers und die als Standard markierten allgemeinen.
 */
final class Mappenauswahl
{
    /**
     * @param list<Dokumenteintrag> $dokumente die Dokumente des Jobsuchenden
     *
     * @return list<Mappendokument>
     */
    public static function aus(array $dokumente, int $sichtungId): array
    {
        $zurWahl = array_values(array_filter(
            $dokumente,
            static fn (Dokumenteintrag $dokument): bool => null === $dokument->sichtungId || $sichtungId === $dokument->sichtungId,
        ));

        $collator = new \Collator('de_DE');
        $collator->setStrength(\Collator::SECONDARY);
        usort($zurWahl, static function (Dokumenteintrag $a, Dokumenteintrag $b) use ($collator): int {
            $nachArt = $a->art->rang() <=> $b->art->rang();
            if (0 !== $nachArt) {
                return $nachArt;
            }
            if (null === $a->name || null === $b->name) {
                $nachEntschluesselbar = (null === $a->name) <=> (null === $b->name);
                if (0 !== $nachEntschluesselbar) {
                    return $nachEntschluesselbar;
                }
            } else {
                $nachTitel = (int) $collator->compare($a->name, $b->name);
                if (0 !== $nachTitel) {
                    return $nachTitel;
                }
            }

            return [$a->hochgeladenAm, $a->id] <=> [$b->hochgeladenAm, $b->id];
        });

        return array_map(
            static fn (Dokumenteintrag $dokument): Mappendokument => new Mappendokument($dokument, $dokument->standard || null !== $dokument->sichtungId),
            $zurWahl,
        );
    }
}
