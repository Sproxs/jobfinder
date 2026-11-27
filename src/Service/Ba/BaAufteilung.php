<?php

declare(strict_types=1);

namespace App\Service\Ba;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Suche im Voll-Abgleich: Abfragen mit mehr als 10.000 Treffern werden in Teilabfragen zerlegt, die zusammen
 * alle Treffer abdecken (Konzept § 4.3, docs/quellen.md „Facetten zum Aufteilen“).
 *
 * Ablauf pro (Teil-)Abfrage:
 * 1. Erste Seite lesen. Meldet sie höchstens 10.000 Treffer, wird normal weitergeblättert.
 * 2. Sonst nach der ersten Facette aus FACETTEN zerlegen, die auf der ersten Seite mindestens zwei Werte mit
 *    Treffern hat: eine Teilabfrage pro Wert (`<facette>=<wert>` als zusätzlicher Parameter). Ist eine
 *    Teilabfrage selbst zu groß, wird sie nach einer weiteren Facette zerlegt.
 * 3. Gibt es keine passende Facette mehr, wird wie bisher bis zur 10.000er-Grenze geblättert; das Ergebnis
 *    bleibt unvollständig.
 *
 * Vollständig ist das Ergebnis nur, wenn jede Teilabfrage vollständig war und die Trefferzahlen der Teilabfragen
 * zusammen die Trefferzahl der zerlegten Abfrage erreichen; sonst wäre eine Anzeige womöglich in keiner
 * Teilabfrage enthalten und würde fälschlich verschwinden. Anzeigen, die mehrere Teilabfragen liefern, kommen nur einmal.
 * Das Ergebnis gehört immer zur ursprünglichen Abfrage (gleicher Abfrage-Schlüssel).
 */
final readonly class BaAufteilung
{
    /**
     * Facetten, nach denen zerlegt wird, in dieser Reihenfolge. Ihre Zählungen ergeben zusammen genau `maxErgebnisse`,
     * und `<facette>=<wert>` filtert genau wie die Facette; live geprüft am 27.11.2026 mit `was=Mitarbeiter`
     * deutschlandweit (docs/quellen.md, tests/Fixtures/ba/aufteilung/).
     */
    public const array FACETTEN = ['befristung', 'berufsfeld'];

    public function __construct(
        private BaSuche $suche,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * @param int $seitenlimit höchstens so viele Seiten pro (Teil-)Abfrage
     */
    public function suchen(BaAbfrage $abfrage, int $seitenlimit): BaSuchergebnis
    {
        return $this->teil($abfrage, [], self::FACETTEN, $seitenlimit);
    }

    /**
     * @param array<string, string> $filter   Filter dieser Teilabfrage (leer = ganze Abfrage)
     * @param list<string>          $facetten Facetten, nach denen noch zerlegt werden darf
     */
    private function teil(BaAbfrage $abfrage, array $filter, array $facetten, int $seitenlimit): BaSuchergebnis
    {
        $erste = $this->suche->suchen($abfrage, null, 1, $filter);
        // Entscheidend ist die Trefferzahl, auch wenn die erste Seite (widersprüchlich) leer war.
        if (null !== $erste->fehler || null === $erste->maxErgebnisse || $erste->maxErgebnisse <= BaSuche::MAX_ANZEIGEN_PRO_ABFRAGE) {
            return $this->suche->fortsetzen($erste, $seitenlimit);
        }

        foreach ($facetten as $i => $facette) {
            $werte = array_values(array_filter($erste->facetten[$facette] ?? [], static fn (array $wert): bool => $wert['anzahl'] > 0));
            if (\count($werte) < 2) {
                continue;
            }

            $uebrige = \array_slice($facetten, $i + 1);
            $teile = [];
            foreach ($werte as $wert) {
                $teile[] = $this->teil($abfrage, $filter + [$facette => $wert['wert']], $uebrige, $seitenlimit);
            }

            return $this->zusammenfuehren($erste, $facette, $teile);
        }

        // Nicht weiter zerlegbar: wenigstens bis zur 10.000er-Grenze lesen, damit die Anzeigen gesehen werden.
        $this->logger->warning('BA-Abfrage {abfrage} {filter}: {treffer} Treffer, lässt sich nicht weiter aufteilen', [
            'abfrage' => $abfrage->bezeichnung(),
            'filter' => self::filterText($filter),
            'treffer' => $erste->maxErgebnisse,
        ]);
        $gelesen = $this->suche->fortsetzen($erste, $seitenlimit);

        return new BaSuchergebnis(
            $abfrage,
            $gelesen->anzeigen,
            $erste->maxErgebnisse,
            $gelesen->abgerufeneSeiten,
            false,
            $gelesen->fehler,
            \sprintf('mehr als 10.000 Treffer (%d), lässt sich nicht weiter aufteilen', $erste->maxErgebnisse),
            $filter,
            $erste->facetten,
        );
    }

    /**
     * @param list<BaSuchergebnis> $teile
     */
    private function zusammenfuehren(BaSuchergebnis $erste, string $facette, array $teile): BaSuchergebnis
    {
        $anzeigen = [];
        $gesehen = [];
        $seiten = $erste->abgerufeneSeiten;
        $treffer = 0;
        $teilabfragen = 0;
        $fehler = null;
        $grund = null;
        foreach ($teile as $teil) {
            foreach ($teil->anzeigen as $anzeige) {
                $nummer = $anzeige['referenznummer'] ?? null;
                if (\is_string($nummer)) {
                    if (isset($gesehen[$nummer])) {
                        continue;
                    }
                    $gesehen[$nummer] = true;
                }
                $anzeigen[] = $anzeige;
            }
            $seiten += $teil->abgerufeneSeiten;
            $treffer += $teil->maxErgebnisse ?? 0;
            $teilabfragen += 1 + $teil->teilabfragen;
            $weil = $teil->unvollstaendigWeil();
            if (null !== $teil->fehler) {
                $fehler ??= self::mitFilter($teil, $teil->fehler);
            } elseif (null !== $weil) {
                $grund ??= self::mitFilter($teil, $weil);
            }
        }

        $maxErgebnisse = (int) $erste->maxErgebnisse;
        if (null === $fehler && null === $grund && $treffer < $maxErgebnisse) {
            $grund = \sprintf('Die Teilabfragen nach %s decken nur %d von %d Treffern ab', $facette, $treffer, $maxErgebnisse);
        }

        return new BaSuchergebnis(
            $erste->abfrage,
            $anzeigen,
            $maxErgebnisse,
            $seiten,
            null === $fehler && null === $grund,
            $fehler,
            $grund,
            $erste->filter,
            $erste->facetten,
            $teilabfragen,
        );
    }

    /**
     * Stellt dem Fehler oder Grund einer Teilabfrage ihren Filter voran, sofern er noch nicht dasteht.
     */
    private static function mitFilter(BaSuchergebnis $teil, string $text): string
    {
        $praefix = 'Teilabfrage '.self::filterText($teil->filter).': ';

        return str_starts_with($text, 'Teilabfrage ') ? $text : $praefix.$text;
    }

    /**
     * @param array<string, string> $filter
     */
    private static function filterText(array $filter): string
    {
        return implode('&', array_map(static fn (string $name, string $wert): string => $name.'='.$wert, array_keys($filter), $filter));
    }
}
