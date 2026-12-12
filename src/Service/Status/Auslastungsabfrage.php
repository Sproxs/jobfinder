<?php

declare(strict_types=1);

namespace App\Service\Status;

use App\Entity\QuellenLaufArt;
use App\Repository\AnzeigeRepository;
use App\Repository\JobsuchenderRepository;
use App\Repository\QuellenLaufRepository;
use App\Repository\SuchprofilRepository;
use App\Service\Ba\BaAbfragen;
use App\Service\Ba\BaNormalisierung;
use App\Service\Ba\NaechsterRegulaererLauf;
use Doctrine\DBAL\Connection;
use Symfony\Component\Clock\ClockInterface;

/**
 * Sammelt die Auslastung für die Statusseite (Konzept § 4.7, #136) und stuft sie ein (Auslastungsampel).
 */
final readonly class Auslastungsabfrage
{
    public function __construct(
        private Warteschlangenabfrage $warteschlangen,
        private QuellenLaufRepository $quellenlaeufe,
        private NaechsterRegulaererLauf $takt,
        private JobsuchenderRepository $jobsuchende,
        private SuchprofilRepository $suchprofile,
        private BaAbfragen $baAbfragen,
        private AnzeigeRepository $anzeigen,
        private Speicherplatz $speicherplatz,
        private Connection $verbindung,
        private ClockInterface $uhr,
    ) {
    }

    public function abfragen(bool $heartbeatUeberfaellig): Auslastung
    {
        $jetzt = $this->uhr->now();
        $warteschlangen = $this->warteschlangen->abfragen();
        $taktSekunden = $this->takt->taktSekunden();
        $frei = $this->speicherplatz->freiAufBackupVolume();

        [$regulaer, $offenerRegulaerer] = $this->laeufe(QuellenLaufArt::Regulaer);
        [$vollAbgleich, $offenerVollAbgleich] = $this->laeufe(QuellenLaufArt::VollAbgleich);

        $alter = array_filter(array_map(static fn (Warteschlange $w): ?int => $w->aeltesteWartetSekunden, $warteschlangen), is_int(...));
        $laufzeiten = array_map(
            static fn (Laufzeit $lauf): int => $lauf->sekunden($jetzt),
            array_values(array_filter([$regulaer, $offenerRegulaerer])),
        );

        return new Auslastung(
            Auslastungsampel::einstufen(
                [] === $alter ? null : max($alter),
                [] === $laufzeiten ? null : max($laufzeiten),
                $taktSekunden,
                $heartbeatUeberfaellig,
                $frei,
            ),
            $warteschlangen,
            $regulaer,
            $offenerRegulaerer,
            $taktSekunden,
            $vollAbgleich,
            $offenerVollAbgleich,
            new Umfang(
                $this->jobsuchende->anzahlBestaetigter(),
                $this->suchprofile->count(['aktiv' => true]),
                \count($this->baAbfragen->fuerAktiveSuchprofile()),
                $this->anzeigen->anzahlStellenMitAktiverAnzeige(),
            ),
            $frei,
            $this->datenbankBytes(),
            $jetzt,
        );
    }

    /**
     * @return array{?Laufzeit, ?Laufzeit} der letzte abgeschlossene Lauf und der neueste, falls er noch offen ist
     */
    private function laeufe(QuellenLaufArt $art): array
    {
        $neuester = $this->quellenlaeufe->letzterLauf(BaNormalisierung::QUELLE, $art);
        if (null === $neuester || $neuester->istAbgeschlossen()) {
            return [$neuester, null];
        }

        return [$this->quellenlaeufe->letzterAbgeschlossenerLauf(BaNormalisierung::QUELLE, $art), $neuester];
    }

    private function datenbankBytes(): int
    {
        $bytes = $this->verbindung->fetchOne('SELECT pg_database_size(current_database())');

        return is_numeric($bytes) ? (int) $bytes : 0;
    }
}
