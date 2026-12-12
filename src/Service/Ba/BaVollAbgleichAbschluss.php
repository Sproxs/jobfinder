<?php

declare(strict_types=1);

namespace App\Service\Ba;

use App\Entity\QuellenLauf;
use App\Entity\QuellenLaufArt;
use App\Repository\AnzeigeRepository;
use App\Repository\QuellenLaufRepository;
use App\Service\Zuordnung\VerschwundeneAnzeigen;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Abschluss eines BA-Voll-Abgleichs (Konzept § 4.3): BA-Anzeigen, deren Abfragen alle nicht mehr laufen,
 * gelten als verschwunden. Sonst hielten sie ihre Stelle dauerhaft ausgeschrieben, denn kein Lauf gleicht
 * sie mehr ab.
 *
 * Eine Abfrage läuft, wenn ein aktives Suchprofil sie ergibt (BaAbfragen) oder dieser Voll-Abgleich sie
 * abgeglichen hat. Nicht mehr laufen also die Abfragen aus gelöschten, geänderten und deaktivierten
 * Suchprofilen und alle, die BaAbfragen aus anderen Gründen nicht mehr liefert. Auch eine BA-Anzeige,
 * die zu gar keiner Abfrage gehört (kein Eintrag in AbfrageAnzeige), hat keine laufende Abfrage.
 *
 * Die Regel greift nur, wenn
 * - alle Abfragen dieses Voll-Abgleichs beendet und vollständig sind (kein Seitenlimit, keine 10.000er-Grenze,
 *   kein Fehler) und
 * - seit seinem Start kein Lauf die Anzeige gesehen hat (`zuletzt_gesehen` davor).
 *
 * Für Anzeigen, die noch zu einer laufenden Abfrage gehören, bleibt es bei der Regel in BaLauf. Manuelle
 * Anzeigen und die anderer Quellen sind nicht betroffen.
 */
final readonly class BaVollAbgleichAbschluss
{
    public function __construct(
        private BaAbfragen $abfragen,
        private QuellenLaufRepository $laeufe,
        private AnzeigeRepository $anzeigen,
        private VerschwundeneAnzeigen $verschwundeneAnzeigen,
        private ClockInterface $uhr,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * Aufzurufen, nachdem eine Abfrage zugeordnet wurde. Wirkt erst, wenn es die letzte ihres Voll-Abgleichs war;
     * ein wiederholter Aufruf findet nichts mehr.
     *
     * @return int|null Zahl der Anzeigen, die verschwunden sind, weil ihre Abfragen alle nicht mehr laufen; null,
     *                  wenn die Regel nicht angewendet wurde: kein Voll-Abgleich, noch offene Abfragen oder
     *                  ein unvollständiger Voll-Abgleich
     */
    public function nachLauf(int $quellenLaufId): ?int
    {
        $lauf = $this->laeufe->find($quellenLaufId);
        if (!$lauf instanceof QuellenLauf || QuellenLaufArt::VollAbgleich !== $lauf->getArt() || BaNormalisierung::QUELLE !== $lauf->getQuelle()) {
            return null;
        }

        $alle = $this->laeufe->desVollAbgleichs(BaNormalisierung::QUELLE, $lauf->getGestartet());
        $schluessel = [];
        $unvollstaendig = 0;
        foreach ($alle as $einer) {
            if (!$einer->istBeendet()) {
                return null;
            }
            if (!$einer->istVollstaendig()) {
                ++$unvollstaendig;
            }
            if (null !== $einer->getAbfrageSchluessel()) {
                $schluessel[] = $einer->getAbfrageSchluessel();
            }
        }
        if ($unvollstaendig > 0) {
            $this->logger->info(
                'BA-Voll-Abgleich unvollständig ({unvollstaendig} von {abfragen} Abfragen): Anzeigen, deren Abfragen nicht mehr laufen, bleiben unverändert',
                ['unvollstaendig' => $unvollstaendig, 'abfragen' => \count($alle)],
            );

            return null;
        }

        return $this->markieren($lauf->getGestartet(), $schluessel);
    }

    /**
     * Voll-Abgleich ohne eine einzige Abfrage (kein aktives Suchprofil): Es gibt nichts abzugleichen, also ist
     * er vollständig, und keine Abfrage läuft mehr.
     *
     * @return int Zahl der Anzeigen, die verschwunden sind
     */
    public function ohneAbfragen(): int
    {
        return $this->markieren($this->uhr->now(), []);
    }

    /**
     * @param list<string> $abgeglichen Schlüssel der Abfragen dieses Voll-Abgleichs
     */
    private function markieren(\DateTimeImmutable $gestartet, array $abgeglichen): int
    {
        // Auch eine Abfrage, die erst seit dem Start läuft (neues oder wieder aktives Suchprofil), läuft.
        $laufend = $abgeglichen;
        foreach ($this->abfragen->fuerAktiveSuchprofile() as $abfrage) {
            $laufend[] = $abfrage->schluessel();
        }

        $anzeigen = $this->anzeigen->aktiveOhneLaufendeAbfrageNichtGesehenSeit(BaNormalisierung::QUELLE, array_values(array_unique($laufend)), $gestartet);
        if ([] === $anzeigen) {
            return 0;
        }

        $this->verschwundeneAnzeigen->markieren($anzeigen);
        $this->logger->info('BA-Voll-Abgleich: {anzahl} Anzeigen verschwunden, Abfrage läuft nicht mehr', ['anzahl' => \count($anzeigen)]);

        return \count($anzeigen);
    }
}
