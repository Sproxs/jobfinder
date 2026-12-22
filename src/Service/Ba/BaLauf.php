<?php

declare(strict_types=1);

namespace App\Service\Ba;

use App\Entity\Anzeige;
use App\Entity\QuellenLauf;
use App\Entity\QuellenLaufArt;
use App\Message\BaAbfrageSuchen;
use App\Message\BaAnzeigenZuordnen;
use App\Message\StellenSichten;
use App\Repository\AbfrageAnzeigeRepository;
use App\Repository\AbfrageHerkunftRepository;
use App\Repository\AnzeigeRepository;
use App\Repository\QuellenLaufRepository;
use App\Service\Zuordnung\VerschwundeneAnzeigen;
use App\Service\Zuordnung\Zuordnung;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * BA-Lauf (Konzept § 3 Schritte 1–3, § 4.3) in drei Schritten, die als eigene Messages laufen:
 *
 * 1. starten(): Abfragen aus den aktiven Suchprofilen bauen, pro Abfrage einen offenen QuellenLauf anlegen und
 *    sich merken, aus den Suchprofilen welcher Jobsuchenden sie stammt (AbfrageHerkunft, für die endgültige
 *    Löschung eines Kontos, Konzept § 4.1)
 * 2. suchen(): eine Abfrage durchblättern, regulär mit `veroeffentlichtseit`, im Voll-Abgleich ohne Datumsgrenze
 *    und bei mehr als 10.000 Treffern in Teilabfragen zerlegt (BaAufteilung)
 * 3. zuordnen(): Details holen, normalisieren, Orte ohne Koordinaten in Deutschland geocodieren (BaOrte, #245),
 *    Stellen zuordnen, merken, welche Anzeigen zur Abfrage gehören, im Voll-Abgleich fehlende Anzeigen
 *    verschwinden lassen, QuellenLauf abschließen; die angelegten oder geänderten Stellen gehen zum Sichten weiter
 *    (StellenSichten, Konzept § 3)
 *
 * `app:ba:lauf --sofort` und `app:ba:voll-abgleich --sofort` rufen dieselben Schritte direkt nacheinander auf.
 *
 * Voll-Abgleich: Eine Anzeige verschwindet, wenn
 * - der Abgleich ihrer Abfrage vollständig war (kein Seitenlimit, keine 10.000er-Grenze, kein Fehler; bei einer
 *   aufgeteilten Abfrage jede Teilabfrage vollständig und zusammen alle Treffer),
 * - sie zu dieser Abfrage gehört (ein früherer Lauf dieser Abfrage hat sie gefunden, siehe AbfrageAnzeige),
 * - die Suche sie jetzt nicht geliefert hat und
 * - auch sonst kein Lauf sie seit dem Start des Voll-Abgleichs gesehen hat (`zuletzt_gesehen` davor).
 *
 * Anzeigen, deren Abfragen alle nicht mehr laufen, verschwinden nach der letzten Abfrage eines vollständigen
 * Voll-Abgleichs (BaVollAbgleichAbschluss).
 */
final readonly class BaLauf
{
    public function __construct(
        private BaAbfragen $abfragen,
        private BaSuche $suche,
        private BaAufteilung $aufteilung,
        private BaDetails $details,
        private BaOrte $orte,
        private Zuordnung $zuordnung,
        private VerschwundeneAnzeigen $verschwundeneAnzeigen,
        private QuellenLaufRepository $laeufe,
        private AnzeigeRepository $anzeigen,
        private AbfrageAnzeigeRepository $abfrageAnzeigen,
        private AbfrageHerkunftRepository $herkunft,
        private EntityManagerInterface $entityManager,
        private ClockInterface $uhr,
        /** `veroeffentlichtseit` für eine Abfrage ohne erfolgreichen regulären Lauf */
        #[Autowire(env: 'int:BA_VEROEFFENTLICHTSEIT_START')]
        private int $startwert,
        /** Seitenlimit im Voll-Abgleich; der reguläre Lauf nimmt BA_SEITENLIMIT */
        #[Autowire(env: 'int:BA_VOLL_ABGLEICH_SEITENLIMIT')]
        private int $vollAbgleichSeitenlimit,
        private LoggerInterface $logger = new NullLogger(),
    ) {
        if ($startwert < 1) {
            throw new \InvalidArgumentException(\sprintf('BA_VEROEFFENTLICHTSEIT_START muss mindestens 1 sein, nicht %d.', $startwert));
        }
        if ($vollAbgleichSeitenlimit < 1) {
            throw new \InvalidArgumentException(\sprintf('BA_VOLL_ABGLEICH_SEITENLIMIT muss mindestens 1 sein, nicht %d.', $vollAbgleichSeitenlimit));
        }
    }

    /**
     * Legt pro Abfrage einen offenen QuellenLauf an und liefert die Aufträge für die Suche. Alle Läufe
     * bekommen denselben Startzeitpunkt; der Voll-Abgleich misst daran, ob eine Anzeige noch gesehen wurde.
     *
     * @return list<BaAbfrageSuchen>
     */
    public function starten(QuellenLaufArt $art = QuellenLaufArt::Regulaer): array
    {
        $jetzt = $this->uhr->now();

        $auftraege = [];
        $herkunft = [];
        foreach ($this->abfragen->fuerAktiveSuchprofileMitHerkunft() as ['abfrage' => $abfrage, 'jobsuchende' => $jobsuchende]) {
            $herkunft[$abfrage->schluessel()] = $jobsuchende;
            $veroeffentlichtseit = null;
            if (QuellenLaufArt::Regulaer === $art) {
                $letzterErfolg = $this->laeufe->letzterErfolgreicher(BaNormalisierung::QUELLE, QuellenLaufArt::Regulaer, $abfrage->schluessel());
                $veroeffentlichtseit = Veroeffentlichtseit::berechnen($letzterErfolg?->getGestartet(), $jetzt, $this->startwert);
            }

            $lauf = new QuellenLauf(BaNormalisierung::QUELLE, $art, $abfrage->bezeichnung(), $jetzt, $abfrage->schluessel());
            $this->entityManager->persist($lauf);
            $auftraege[] = [$lauf, $abfrage, $veroeffentlichtseit];
        }
        $this->entityManager->wrapInTransaction(function () use ($herkunft): void {
            $this->herkunft->merken(BaNormalisierung::QUELLE, $herkunft);
            $this->entityManager->flush();
        });

        return array_map(
            static fn (array $auftrag): BaAbfrageSuchen => new BaAbfrageSuchen((int) $auftrag[0]->getId(), $auftrag[1], $auftrag[2]),
            $auftraege,
        );
    }

    /**
     * Blättert die Abfrage durch. Null, wenn der Lauf nicht (mehr) offen ist, z. B. bei einer erneut zugestellten Message.
     */
    public function suchen(BaAbfrageSuchen $auftrag): ?BaAnzeigenZuordnen
    {
        $lauf = $this->offenerLauf($auftrag->quellenLaufId);
        if (!$lauf instanceof QuellenLauf) {
            return null;
        }

        $ergebnis = QuellenLaufArt::VollAbgleich === $lauf->getArt()
            ? $this->aufteilung->suchen($auftrag->abfrage, $this->vollAbgleichSeitenlimit)
            : $this->suche->suchen($auftrag->abfrage, $auftrag->veroeffentlichtseit);
        $grund = $ergebnis->unvollstaendigWeil();
        if (null !== $grund && null === $ergebnis->fehler) {
            $this->logger->info('BA-Abfrage {abfrage} unvollständig: {grund}', ['abfrage' => $auftrag->abfrage->bezeichnung(), 'grund' => $grund]);
        }

        return new BaAnzeigenZuordnen($auftrag->quellenLaufId, $ergebnis->anzeigen, $ergebnis->vollstaendig, $ergebnis->fehler, $ergebnis->teilabfragen);
    }

    /**
     * Holt Details für neue Anzeigen, ordnet alle Anzeigen zu, merkt sich, dass sie zur Abfrage gehören,
     * lässt im Voll-Abgleich fehlende Anzeigen verschwinden und schließt den Lauf ab.
     *
     * @return StellenSichten|null die Stellen, die die Zuordnung angelegt oder geändert hat; null, wenn es keine
     *                             gibt oder der Lauf nicht (mehr) offen ist
     */
    public function zuordnen(BaAnzeigenZuordnen $auftrag): ?StellenSichten
    {
        $lauf = $this->offenerLauf($auftrag->quellenLaufId);
        if (!$lauf instanceof QuellenLauf) {
            return null;
        }

        $detailergebnis = $this->details->holen($auftrag->eintraege);
        $neu = 0;
        $aktualisiert = 0;
        $anzeigeIds = [];
        $geaenderteStellen = [];
        foreach ($detailergebnis->anzeigen as $anzeige) {
            $ergebnis = $this->zuordnung->zuordnen($this->orte->geocodiert($anzeige));
            $anzeigeIds[] = (int) $ergebnis->anzeige->getId();
            if ($ergebnis->stelleGeaendert) {
                $geaenderteStellen[(int) $ergebnis->stelle()->getId()] = true;
            }
            if ($ergebnis->istNeueAnzeige()) {
                ++$neu;
            } else {
                ++$aktualisiert;
            }
        }

        $verschwunden = 0;
        $schluessel = $lauf->getAbfrageSchluessel();
        if (null !== $schluessel) {
            $this->abfrageAnzeigen->merken($schluessel, $anzeigeIds, $this->uhr->now());
            if (QuellenLaufArt::VollAbgleich === $lauf->getArt() && $auftrag->vollstaendig && null === $auftrag->fehler) {
                $verschwunden = $this->verschwundeneMarkieren($lauf, $schluessel, $auftrag->eintraege);
            }
        }

        $lauf->beenden($this->uhr->now(), \count($auftrag->eintraege), $neu, $aktualisiert, $auftrag->vollstaendig, $auftrag->fehler, $verschwunden, $auftrag->teilabfragen);
        $this->entityManager->flush();

        return [] === $geaenderteStellen ? null : new StellenSichten(array_keys($geaenderteStellen));
    }

    /**
     * Schließt einen noch offenen Lauf mit Fehler ab, wenn ein Schritt endgültig gescheitert ist.
     */
    public function abbrechen(int $quellenLaufId, string $fehler): void
    {
        $lauf = $this->offenerLauf($quellenLaufId);
        if (!$lauf instanceof QuellenLauf) {
            return;
        }
        $lauf->beenden($this->uhr->now(), $lauf->getAbgerufen(), $lauf->getNeu(), $lauf->getAktualisiert(), false, 'Abgebrochen: '.$fehler);
        $this->entityManager->flush();
    }

    /**
     * Lässt die Anzeigen der Abfrage verschwinden, die der vollständige Abgleich nicht mehr geliefert hat und
     * die seit seinem Start auch kein anderer Lauf gesehen hat.
     *
     * @param list<array<mixed>> $eintraege Einträge der Suche
     *
     * @return int Zahl der als verschwunden markierten Anzeigen
     */
    private function verschwundeneMarkieren(QuellenLauf $lauf, string $schluessel, array $eintraege): int
    {
        // Alles, was die Suche geliefert hat, gibt es noch, auch wenn es nicht zugeordnet wurde
        // (z. B. weil Firma oder Titel fehlten).
        $gefunden = [];
        foreach ($eintraege as $eintrag) {
            $nummer = $eintrag['referenznummer'] ?? null;
            if (\is_string($nummer)) {
                $gefunden[$nummer] = true;
            }
        }

        $fehlend = array_values(array_filter(
            $this->anzeigen->aktiveDerAbfrageNichtGesehenSeit(BaNormalisierung::QUELLE, $schluessel, $lauf->getGestartet()),
            static fn (Anzeige $anzeige): bool => !isset($gefunden[$anzeige->getExterneId()]),
        ));
        if ([] === $fehlend) {
            return 0;
        }

        $this->verschwundeneAnzeigen->markieren($fehlend);
        $this->logger->info('BA-Voll-Abgleich {abfrage}: {anzahl} Anzeigen verschwunden', ['abfrage' => $lauf->getAbfrage(), 'anzahl' => \count($fehlend)]);

        return \count($fehlend);
    }

    private function offenerLauf(int $id): ?QuellenLauf
    {
        $lauf = $this->laeufe->find($id);
        if (!$lauf instanceof QuellenLauf || $lauf->istBeendet()) {
            return null;
        }

        return $lauf;
    }
}
