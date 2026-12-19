<?php

declare(strict_types=1);

namespace App\Service\Adzuna;

use App\Repository\StelleRepository;
use App\Repository\SuchprofilRepository;
use App\Service\Ba\BaAbfragen;
use App\Service\Zuordnung\Normalisierung;
use App\Service\Zuordnung\Zuordnung;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * Misst, wie viele Anzeigen Adzuna für die aktiven Suchprofile zusätzlich zur BA brächte (Konzept § 4.3, #235).
 *
 * Fragt dieselben Abfragen wie der BA-Lauf ab (höchstens `$maxCalls`) und gleicht jede Anzeige über den Fingerprint
 * mit den vorhandenen Stellen ab, nach der Regel der Zuordnung (§ 4.4 Punkt 2: zuletzt vor höchstens 90 Tagen
 * gesehen). Speichert nichts: keine Anzeige, keine Stelle, keinen Quellenlauf. Fehlermeldungen des HTTP-Clients nennen
 * die volle URL samt app_id und app_key; sie gehen deshalb nur maskiert in das Ergebnis.
 */
final readonly class AdzunaMessung
{
    private Normalisierung $normalisierung;

    public function __construct(
        private AdzunaSuche $suche,
        private SuchprofilRepository $suchprofile,
        private StelleRepository $stellen,
        private ClockInterface $uhr,
        private AdzunaZugangMaskierer $maskierer,
    ) {
        $this->normalisierung = new Normalisierung();
    }

    public function messen(int $maxCalls): AdzunaMessergebnis
    {
        if ($maxCalls < 1) {
            throw new \InvalidArgumentException(\sprintf('maxCalls muss mindestens 1 sein, nicht %d.', $maxCalls));
        }

        $abfragen = AdzunaAbfragen::ausBaAbfragen(BaAbfragen::ausSuchprofilen($this->suchprofile->aktive()));
        $gesehenSeit = $this->uhr->now()->modify(\sprintf('-%d days', Zuordnung::TAGE_WIEDERVEROEFFENTLICHUNG));

        $zeilen = [];
        /** @var array<string, array{vorhanden: bool, geschaetzt: bool}> $gesamt nach Adzuna-ID */
        $gesamt = [];
        $vorhandenNachFingerprint = [];
        $trefferzahlSumme = 0;
        $abgebrochen = false;

        foreach (\array_slice($abfragen, 0, $maxCalls) as $abfrage) {
            try {
                $antwort = $this->suche->suche($abfrage);
            } catch (TransportExceptionInterface $e) {
                $zeilen[] = AdzunaMesszeile::gescheitert($abfrage->bezeichnung(), 'nicht erreichbar: '.$this->maskierer->maskieren($e->getMessage()));
                continue;
            }

            try {
                $ergebnis = AdzunaErgebnis::ausAntwort($antwort);
            } catch (UngueltigeAdzunaAntwort $e) {
                $zeilen[] = AdzunaMesszeile::gescheitert($abfrage->bezeichnung(), $e->getMessage());
                if ($antwort->istZugangAbgelehnt()) {
                    $abgebrochen = true;
                    break;
                }
                continue;
            }

            $vorhanden = 0;
            $geschaetzt = 0;
            foreach ($ergebnis->anzeigen as $anzeige) {
                $fingerprint = $this->normalisierung->fingerprint($anzeige->firma, $anzeige->titel);
                $istVorhanden = $vorhandenNachFingerprint[$fingerprint]
                    ??= null !== $this->stellen->zuletztGeseheneMitFingerprint($fingerprint, $gesehenSeit);
                $vorhanden += $istVorhanden ? 1 : 0;
                $geschaetzt += $anzeige->gehaltGeschaetzt ? 1 : 0;
                $gesamt[$anzeige->id] ??= ['vorhanden' => $istVorhanden, 'geschaetzt' => $anzeige->gehaltGeschaetzt];
            }
            $trefferzahlSumme += $ergebnis->trefferzahl;
            $gelesen = \count($ergebnis->anzeigen);
            $zeilen[] = new AdzunaMesszeile($abfrage->bezeichnung(), $ergebnis->trefferzahl, $gelesen, $vorhanden, $gelesen - $vorhanden, $geschaetzt);
        }

        $vorhandenGesamt = \count(array_filter($gesamt, static fn (array $a): bool => $a['vorhanden']));

        return new AdzunaMessergebnis(
            $zeilen,
            \count($abfragen),
            array_sum(array_map(static fn (AdzunaMesszeile $z): int => $z->calls, $zeilen)),
            $trefferzahlSumme,
            \count($gesamt),
            $vorhandenGesamt,
            \count($gesamt) - $vorhandenGesamt,
            \count(array_filter($gesamt, static fn (array $a): bool => $a['geschaetzt'])),
            $abgebrochen,
        );
    }
}
