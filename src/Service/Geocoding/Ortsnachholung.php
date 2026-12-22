<?php

declare(strict_types=1);

namespace App\Service\Geocoding;

use App\Entity\Anzeige;
use App\Entity\Ortscache;
use App\Entity\Stelle;
use App\Entity\StellenOrt;
use App\Message\StellenSichten;
use App\Repository\OrtscacheRepository;
use App\Service\Ba\BaNormalisierung;
use App\Service\Ba\UnbrauchbareBaAnzeige;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Nachholen: geocodiert gespeicherte Orte ohne Koordinaten (#245, Konzept § 3, § 4.5; ADR 0003; vom PO am 21.12.2026
 * entschieden). Läuft täglich im Worker (OrteNachholen) und sofort per `app:orte:nachholen`.
 *
 * - Orte von Stellen und Orte manueller Anzeigen werden in Deutschland nach der Reihenfolge aus Ortssuche gesucht
 *   („PLZ Ort“, PLZ, Ortsname). Orte, die nur Arbeitnow-Anzeigen nennen, werden wie beim Arbeitnow-Abruf weltweit
 *   gesucht (Konzept § 4.3).
 * - Alle Anfragen gehen über Ortscache und Drossel. Ein Ort, dessen Anfragen der Ortscache alle mit „kein Treffer“
 *   beantwortet, wird übersprungen; ein technisch gescheiterter ist nicht gecacht und kommt beim nächsten Lauf wieder.
 * - Je Lauf werden höchstens GEOCODING_NACHHOLEN_LIMIT Orte angefragt (bei 1 Anfrage/s und Standard 500 etwa
 *   8 Minuten); der Rest kommt beim nächsten Lauf. Orte, die der Ortscache ganz beantwortet, zählen nicht mit.
 * - Bekommt ein Ort Koordinaten, zählt das als Änderung der Stelle (Ort ergänzt, § 3): Sie geht zum Sichten nach den
 *   Regeln beim neuen Sichten (StellenSichten), beim Ort einer manuellen Anzeige nur für deren Ersteller (E6).
 */
final readonly class Ortsnachholung
{
    /** Standard für GEOCODING_NACHHOLEN_LIMIT */
    public const int LIMIT = 500;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private Ortssuche $ortssuche,
        private OrtscacheRepository $ortscache,
        private BaNormalisierung $baNormalisierung,
        private MessageBusInterface $bus,
        private LoggerInterface $logger,
        #[Autowire(env: 'int:GEOCODING_NACHHOLEN_LIMIT')]
        private int $limit,
    ) {
        if ($limit < 1) {
            throw new \InvalidArgumentException(\sprintf('GEOCODING_NACHHOLEN_LIMIT muss mindestens 1 sein, nicht %d.', $limit));
        }
    }

    /**
     * @param int|null $limit höchstens so viele Orte anfragen; null = GEOCODING_NACHHOLEN_LIMIT
     */
    public function nachholen(?int $limit = null): Ortsnachholergebnis
    {
        $limit ??= $this->limit;
        if ($limit < 1) {
            throw new \InvalidArgumentException(\sprintf('Das Limit muss mindestens 1 sein, nicht %d.', $limit));
        }

        $versucht = $mitKoordinaten = $ohneTreffer = $gescheitert = $verschoben = 0;
        /** @var array<int, true> $fuerAlle Stellen-IDs */
        $fuerAlle = [];
        /** @var array<int, array<int, true>> $fuerErsteller Jobsuchender-ID → Stellen-IDs */
        $fuerErsteller = [];

        try {
            foreach ($this->gruppen() as ['label' => $label, 'plz' => $plz, 'weltweit' => $weltweit, 'orte' => $orte]) {
                $ergebnis = $this->ausCache($label, $plz, $weltweit);
                if (null === $ergebnis) {
                    if ($versucht >= $limit) {
                        ++$verschoben;
                        continue;
                    }
                    ++$versucht;
                    $ergebnis = $this->ortssuche->suchen($label, $plz, $weltweit);
                    if ($ergebnis->istFehler) {
                        ++$gescheitert;
                    } elseif (!$ergebnis->istBekannt()) {
                        ++$ohneTreffer;
                    }
                }
                if (null === $ergebnis->lat || null === $ergebnis->lon) {
                    continue;
                }

                ++$mitKoordinaten;
                foreach ($orte as $ort) {
                    $ort->koordinatenErgaenzen($ergebnis->lat, $ergebnis->lon);
                    $stelleId = $ort->getStelle()->getId() ?? throw new \LogicException('Die Stelle ist gespeichert.');
                    $ersteller = $ort->getAnzeige()?->getHinzugefuegtVon()?->getId();
                    if (null === $ort->getAnzeige()) {
                        $fuerAlle[$stelleId] = true;
                    } elseif (null !== $ersteller) {
                        $fuerErsteller[$ersteller][$stelleId] = true;
                    }
                }
                // Gleich speichern: Bricht ein langer Lauf ab, bleibt das bisher Gefundene.
                $this->entityManager->flush();
            }
        } finally {
            // Auch nach einem Abbruch: Gespeicherte Koordinaten sollen nicht ungesichtet bleiben.
            if ([] !== $fuerAlle) {
                $this->bus->dispatch(new StellenSichten(array_keys($fuerAlle)));
            }
            foreach ($fuerErsteller as $jobsuchenderId => $stellen) {
                $this->bus->dispatch(new StellenSichten(array_keys($stellen), $jobsuchenderId));
            }
        }

        $this->logger->info(
            'Orte ohne Koordinaten nachgeholt: {versucht} versucht, {mitKoordinaten} mit Koordinaten, {ohneTreffer} ohne Treffer, {gescheitert} technisch gescheitert, {verschoben} auf den nächsten Lauf verschoben',
            ['versucht' => $versucht, 'mitKoordinaten' => $mitKoordinaten, 'ohneTreffer' => $ohneTreffer, 'gescheitert' => $gescheitert, 'verschoben' => $verschoben],
        );

        return new Ortsnachholergebnis($versucht, $mitKoordinaten, $ohneTreffer, $gescheitert, $verschoben);
    }

    /**
     * Alle Orte ohne Koordinaten, zusammengefasst nach Label (ohne Groß/klein und überzähligen Leerraum), PLZ und
     * Suche (Deutschland oder weltweit), in der Reihenfolge ihres ersten Orts.
     *
     * @return list<array{label: string, plz: ?string, weltweit: bool, orte: non-empty-list<StellenOrt>}>
     */
    private function gruppen(): array
    {
        /** @var list<StellenOrt> $orte */
        $orte = $this->entityManager->createQueryBuilder()
            ->select('o', 's', 'a', 'an')
            ->from(StellenOrt::class, 'o')
            ->join('o.stelle', 's')
            ->leftJoin('o.anzeige', 'a')
            ->leftJoin('s.anzeigen', 'an')
            ->where('o.lat IS NULL OR o.lon IS NULL')
            ->orderBy('o.id')
            ->getQuery()
            ->getResult();

        $gruppen = [];
        foreach ($orte as $ort) {
            $plz = null === $ort->getPlz() || '' === trim($ort->getPlz()) ? null : trim($ort->getPlz());
            $weltweit = null === $ort->getAnzeige() && $this->nennenNurArbeitnowAnzeigen($ort);
            $schluessel = ($weltweit ? 'weltweit' : 'de')."\n".mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $ort->getLabel())))."\n".$plz;
            if (!isset($gruppen[$schluessel])) {
                $gruppen[$schluessel] = ['label' => $ort->getLabel(), 'plz' => $plz, 'weltweit' => $weltweit, 'orte' => []];
            }
            $gruppen[$schluessel]['orte'][] = $ort;
        }

        return array_values($gruppen);
    }

    /**
     * Ob den Ort einer Stelle (für alle) nur Arbeitnow-Anzeigen nennen: Die Stelle hat eine Arbeitnow-Anzeige, und
     * keine Anzeige einer anderen Quelle außer „manuell“ nennt den Ort. Bei einer BA-Anzeige zählen die Orte aus ihren
     * Rohdaten (wie beim Einsammeln normalisiert); bei jeder anderen Quelle gilt der Ort als genannt, gesucht wird dann
     * in Deutschland.
     */
    private function nennenNurArbeitnowAnzeigen(StellenOrt $ort): bool
    {
        $stelle = $ort->getStelle();
        $arbeitnow = false;
        foreach ($stelle->getAnzeigen() as $anzeige) {
            if ($anzeige->istManuell()) {
                continue;
            }
            if (Anzeige::QUELLE_ARBEITNOW === $anzeige->getQuelle()) {
                $arbeitnow = true;
                continue;
            }
            if ($this->nenntOrt($anzeige, $ort)) {
                return false;
            }
        }

        return $arbeitnow;
    }

    private function nenntOrt(Anzeige $anzeige, StellenOrt $ort): bool
    {
        if (BaNormalisierung::QUELLE !== $anzeige->getQuelle()) {
            return true;
        }

        $rohdaten = $anzeige->getRohdaten();
        $suche = $rohdaten['suche'] ?? null;
        $details = $rohdaten['details'] ?? null;
        if (!\is_array($suche) || (null !== $details && !\is_array($details))) {
            return true;
        }
        try {
            $gelesen = $this->baNormalisierung->normalisieren($suche, $details);
        } catch (UnbrauchbareBaAnzeige) {
            return true;
        }
        foreach ($gelesen->orte as $genannt) {
            if ($ort->istGleicherOrt($genannt->label, $genannt->plz)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Das Ergebnis, wenn der Ortscache die Suche ganz beantwortet: die Koordinaten der ersten Anfrage mit Treffer,
     * wenn alle davor ohne Treffer gecacht sind, oder „kein Treffer“, wenn alle Anfragen ohne Treffer gecacht sind.
     * Null, wenn für eine Anfrage noch nichts im Cache steht und Nominatim gefragt werden muss.
     */
    private function ausCache(string $label, ?string $plz, bool $weltweit): ?Geocodierung
    {
        foreach (Ortssuche::anfragen($label, $plz, $weltweit) as $anfrage) {
            $eintrag = $this->ortscache->find(GecachterGeocoder::schluessel($anfrage, $weltweit));
            if (!$eintrag instanceof Ortscache) {
                return null;
            }
            $lat = $eintrag->getLat();
            $lon = $eintrag->getLon();
            if (null !== $lat && null !== $lon) {
                return Geocodierung::gefunden($lat, $lon);
            }
        }

        return Geocodierung::keinTreffer();
    }
}
