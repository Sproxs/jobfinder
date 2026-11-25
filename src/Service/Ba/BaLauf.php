<?php

declare(strict_types=1);

namespace App\Service\Ba;

use App\Entity\QuellenLauf;
use App\Entity\QuellenLaufArt;
use App\Message\BaAbfrageSuchen;
use App\Message\BaAnzeigenZuordnen;
use App\Repository\QuellenLaufRepository;
use App\Service\Zuordnung\Zuordnung;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Regulärer BA-Lauf (Konzept § 3 Schritte 1–3, § 4.3) in drei Schritten, die als eigene Messages laufen:
 *
 * 1. starten(): Abfragen aus den aktiven Suchprofilen bauen, pro Abfrage einen offenen QuellenLauf anlegen
 * 2. suchen(): eine Abfrage mit `veroeffentlichtseit` durchblättern
 * 3. zuordnen(): Details holen, normalisieren, Stellen zuordnen, QuellenLauf abschließen
 *
 * `app:ba:lauf --sofort` ruft dieselben Schritte direkt nacheinander auf.
 */
final readonly class BaLauf
{
    public function __construct(
        private BaAbfragen $abfragen,
        private BaSuche $suche,
        private BaDetails $details,
        private Zuordnung $zuordnung,
        private QuellenLaufRepository $laeufe,
        private EntityManagerInterface $entityManager,
        private ClockInterface $uhr,
        /** `veroeffentlichtseit` für eine Abfrage ohne erfolgreichen regulären Lauf */
        #[Autowire(env: 'int:BA_VEROEFFENTLICHTSEIT_START')]
        private int $startwert,
        private LoggerInterface $logger = new NullLogger(),
    ) {
        if ($startwert < 1) {
            throw new \InvalidArgumentException(\sprintf('BA_VEROEFFENTLICHTSEIT_START muss mindestens 1 sein, nicht %d.', $startwert));
        }
    }

    /**
     * Legt pro Abfrage einen offenen QuellenLauf an und liefert die Aufträge für die Suche.
     *
     * @return list<BaAbfrageSuchen>
     */
    public function starten(): array
    {
        $jetzt = $this->uhr->now();

        $auftraege = [];
        foreach ($this->abfragen->fuerAktiveSuchprofile() as $abfrage) {
            $letzterErfolg = $this->laeufe->letzterErfolgreicher(BaNormalisierung::QUELLE, QuellenLaufArt::Regulaer, $abfrage->schluessel());
            $veroeffentlichtseit = Veroeffentlichtseit::berechnen($letzterErfolg?->getGestartet(), $jetzt, $this->startwert);

            $lauf = new QuellenLauf(BaNormalisierung::QUELLE, QuellenLaufArt::Regulaer, $abfrage->bezeichnung(), $jetzt, $abfrage->schluessel());
            $this->entityManager->persist($lauf);
            $auftraege[] = [$lauf, $abfrage, $veroeffentlichtseit];
        }
        $this->entityManager->flush();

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
        if (!$this->offenerLauf($auftrag->quellenLaufId) instanceof QuellenLauf) {
            return null;
        }

        $ergebnis = $this->suche->suchen($auftrag->abfrage, $auftrag->veroeffentlichtseit);
        $grund = $ergebnis->unvollstaendigWeil();
        if (null !== $grund && null === $ergebnis->fehler) {
            $this->logger->info('BA-Abfrage {abfrage} unvollständig: {grund}', ['abfrage' => $auftrag->abfrage->bezeichnung(), 'grund' => $grund]);
        }

        return new BaAnzeigenZuordnen($auftrag->quellenLaufId, $ergebnis->anzeigen, $ergebnis->vollstaendig, $ergebnis->fehler);
    }

    /**
     * Holt Details für neue Anzeigen, ordnet alle Anzeigen zu und schließt den Lauf ab.
     */
    public function zuordnen(BaAnzeigenZuordnen $auftrag): void
    {
        $lauf = $this->offenerLauf($auftrag->quellenLaufId);
        if (!$lauf instanceof QuellenLauf) {
            return;
        }

        $detailergebnis = $this->details->holen($auftrag->eintraege);
        $neu = 0;
        $aktualisiert = 0;
        foreach ($detailergebnis->anzeigen as $anzeige) {
            if ($this->zuordnung->zuordnen($anzeige)->istNeueAnzeige()) {
                ++$neu;
            } else {
                ++$aktualisiert;
            }
        }

        $lauf->beenden($this->uhr->now(), \count($auftrag->eintraege), $neu, $aktualisiert, $auftrag->vollstaendig, $auftrag->fehler);
        $this->entityManager->flush();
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

    private function offenerLauf(int $id): ?QuellenLauf
    {
        $lauf = $this->laeufe->find($id);
        if (!$lauf instanceof QuellenLauf || $lauf->istBeendet()) {
            return null;
        }

        return $lauf;
    }
}
