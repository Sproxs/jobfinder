<?php

declare(strict_types=1);

namespace App\Service\Arbeitnow;

use App\Entity\Arbeitsmodell;
use App\Entity\QuellenLauf;
use App\Entity\QuellenLaufArt;
use App\Message\ArbeitnowAnzeigenAbrufen;
use App\Message\StellenSichten;
use App\Repository\QuellenLaufRepository;
use App\Repository\SuchprofilRepository;
use App\Service\Geocoding\Geocoder;
use App\Service\Zuordnung\NormalisierteAnzeige;
use App\Service\Zuordnung\NormalisierterOrt;
use App\Service\Zuordnung\Zuordnung;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Arbeitnow-Lauf (Konzept § 3 Schritte 1–3, § 4.3 „Arbeitnow“) in zwei Schritten, die als eigene Messages laufen:
 *
 * 1. starten(): einen offenen QuellenLauf ohne Abfrage anlegen; ein Lauf ist nicht an Suchprofile gebunden
 * 2. abrufen(): den Feed blättern, jede Anzeige normalisieren, nur die übernehmen, die ein Keyword eines aktiven
 *    Suchprofils treffen (ArbeitnowAuswahl), ihre Orte weltweit geocodieren, Stellen zuordnen und den Lauf
 *    abschließen; die angelegten oder geänderten Stellen gehen zum Sichten weiter (StellenSichten)
 *
 * Geblättert wird bis zu einer Seite, deren Anzeigen alle älter sind (`created_at`) als der Start des letzten
 * erfolgreichen Laufs minus 1 Tag (diese Seite wird noch übernommen), bis zu einer leeren Seite oder bis zum
 * Seitenlimit (ARBEITNOW_SEITENLIMIT); ohne erfolgreichen Lauf bis zum Seitenlimit. Vollständig ist ein Lauf, der an
 * einer solchen Seite oder einer leeren Seite endet. Ein Fehler bricht das Blättern ab, die gelesenen Anzeigen bleiben.
 *
 * Scheitert das Geocoding eines Orts technisch (Drossel, Timeout, Nominatim nicht erreichbar), wird eine Anzeige, die
 * nicht remote ist, zurückgestellt: Ohne Koordinaten gälte ihr Ort als im Umkreis (ADR 0003), eine Stelle in London
 * würde so Treffer. Der Lauf übernimmt sie nicht und endet mit Fehler; damit zählt er nicht als erfolgreich, und der
 * nächste Lauf blättert wieder bis zum letzten erfolgreichen zurück und liest sie erneut. Remote-Anzeigen kommen ohne
 * Koordinaten genauso durch (Ortsregel) und werden übernommen.
 *
 * Der Lauf zählt: abgerufen (alle gelesenen Anzeigen), neu, aktualisiert, übersprungen (ohne Ort und nicht remote,
 * ohne `slug`, Firma oder Titel, zurückgestellt); der Rest passt zu keinem Keyword (QuellenLauf::getNichtPassend()).
 */
final readonly class ArbeitnowLauf
{
    /** Puffer für die nicht strenge Sortierung des Feeds */
    public const string PUFFER = '-1 day';

    public function __construct(
        private ArbeitnowFeed $feed,
        private ArbeitnowNormalisierung $normalisierung,
        private Geocoder $geocoder,
        private Zuordnung $zuordnung,
        private SuchprofilRepository $suchprofile,
        private QuellenLaufRepository $laeufe,
        private EntityManagerInterface $entityManager,
        private ClockInterface $uhr,
        #[Autowire(env: 'int:ARBEITNOW_SEITENLIMIT')]
        private int $seitenlimit,
        private LoggerInterface $logger = new NullLogger(),
    ) {
        if ($seitenlimit < 1) {
            throw new \InvalidArgumentException(\sprintf('ARBEITNOW_SEITENLIMIT muss mindestens 1 sein, nicht %d.', $seitenlimit));
        }
    }

    public function starten(): ArbeitnowAnzeigenAbrufen
    {
        $lauf = new QuellenLauf(ArbeitnowNormalisierung::QUELLE, QuellenLaufArt::Regulaer, null, $this->uhr->now());
        $this->entityManager->persist($lauf);
        $this->entityManager->flush();

        return new ArbeitnowAnzeigenAbrufen((int) $lauf->getId());
    }

    /**
     * @return StellenSichten|null die Stellen, die die Zuordnung angelegt oder geändert hat; null, wenn es keine gibt
     *                             oder der Lauf nicht (mehr) offen ist, z. B. bei einer erneut zugestellten Message
     */
    public function abrufen(ArbeitnowAnzeigenAbrufen $auftrag): ?StellenSichten
    {
        $lauf = $this->laeufe->find($auftrag->quellenLaufId);
        if (!$lauf instanceof QuellenLauf || $lauf->istBeendet()) {
            return null;
        }

        $grenze = $this->laeufe->letzterErfolgreicherOhneAbfrage(ArbeitnowNormalisierung::QUELLE, QuellenLaufArt::Regulaer)
            ?->getGestartet()->modify(self::PUFFER);
        $auswahl = ArbeitnowAuswahl::ausSuchprofilen($this->suchprofile->aktive());

        $abgerufen = 0;
        $neu = 0;
        $aktualisiert = 0;
        $uebersprungen = 0;
        $zurueckgestellt = 0;
        $vollstaendig = false;
        $fehler = null;
        $geaenderteStellen = [];
        for ($nummer = 1; $nummer <= $this->seitenlimit; ++$nummer) {
            try {
                $seite = $this->feed->seite($nummer);
            } catch (ArbeitnowFeedFehler $e) {
                $fehler = $e->getMessage();
                $this->logger->warning('Arbeitnow-Lauf abgebrochen: {fehler}', ['fehler' => $fehler]);
                break;
            }
            if ([] === $seite) {
                $vollstaendig = true;
                break;
            }

            foreach ($seite as $eintrag) {
                ++$abgerufen;
                try {
                    $anzeige = $this->normalisierung->normalisieren($eintrag);
                } catch (UnbrauchbareArbeitnowAnzeige $e) {
                    ++$uebersprungen;
                    $this->logger->info('Arbeitnow-Anzeige übersprungen: {grund}', ['grund' => $e->getMessage()]);
                    continue;
                }
                if (!$auswahl->passt($anzeige)) {
                    continue;
                }

                $geocodiert = $this->geocodiert($anzeige);
                if (null === $geocodiert) {
                    ++$zurueckgestellt;
                    $this->logger->warning('Arbeitnow-Anzeige zurückgestellt, Geocoding technisch gescheitert: {slug}', ['slug' => $anzeige->externeId]);
                    continue;
                }

                $ergebnis = $this->zuordnung->zuordnen($geocodiert);
                if ($ergebnis->stelleGeaendert) {
                    $geaenderteStellen[(int) $ergebnis->stelle()->getId()] = true;
                }
                if ($ergebnis->istNeueAnzeige()) {
                    ++$neu;
                } else {
                    ++$aktualisiert;
                }
            }

            if (null !== $grenze && self::alleAelterAls($seite, $grenze)) {
                $vollstaendig = true;
                break;
            }
        }

        if ($zurueckgestellt > 0) {
            $vollstaendig = false;
            $fehler ??= \sprintf('%d %s zurückgestellt: Geocoding technisch gescheitert', $zurueckgestellt, 1 === $zurueckgestellt ? 'Anzeige' : 'Anzeigen');
        }

        $lauf->beenden($this->uhr->now(), $abgerufen, $neu, $aktualisiert, $vollstaendig, $fehler, uebersprungen: $uebersprungen + $zurueckgestellt);
        $this->entityManager->flush();

        return [] === $geaenderteStellen ? null : new StellenSichten(array_keys($geaenderteStellen));
    }

    /**
     * Schließt einen noch offenen Lauf mit Fehler ab, wenn das Abrufen außerhalb des Workers gescheitert ist (im Worker
     * übernimmt das QuellenLaufAbbrechen).
     */
    public function abbrechen(int $quellenLaufId, string $fehler): void
    {
        $lauf = $this->laeufe->find($quellenLaufId);
        if (!$lauf instanceof QuellenLauf || $lauf->istBeendet()) {
            return;
        }
        $lauf->beenden($this->uhr->now(), 0, 0, 0, false, 'Abgebrochen: '.$fehler);
        $this->entityManager->flush();
    }

    /**
     * Die Orte der Anzeige mit Koordinaten, weltweit gesucht (Konzept § 4.3); ohne Treffer bleibt ein Ort ohne
     * Koordinaten. Null, wenn die Anzeige zurückgestellt wird: nicht remote und das Geocoding eines Orts ist technisch
     * gescheitert.
     */
    private function geocodiert(NormalisierteAnzeige $anzeige): ?NormalisierteAnzeige
    {
        if ([] === $anzeige->orte) {
            return $anzeige;
        }

        $orte = [];
        foreach ($anzeige->orte as $ort) {
            $geocodierung = $this->geocoder->geocode($ort->label, weltweit: true);
            if ($geocodierung->istFehler && Arbeitsmodell::Remote !== $anzeige->arbeitsmodell) {
                return null;
            }
            $orte[] = new NormalisierterOrt($ort->label, $ort->plz, $geocodierung->lat, $geocodierung->lon);
        }

        return new NormalisierteAnzeige(
            quelle: $anzeige->quelle,
            externeId: $anzeige->externeId,
            firma: $anzeige->firma,
            titel: $anzeige->titel,
            orte: $orte,
            url: $anzeige->url,
            rohdaten: $anzeige->rohdaten,
            veroeffentlichtAm: $anzeige->veroeffentlichtAm,
            beschreibung: $anzeige->beschreibung,
            branche: $anzeige->branche,
            arbeitsmodell: $anzeige->arbeitsmodell,
            gehaltMin: $anzeige->gehaltMin,
            gehaltMax: $anzeige->gehaltMax,
            gehaltHochgerechnet: $anzeige->gehaltHochgerechnet,
            istVermittlerstelle: $anzeige->istVermittlerstelle,
            hinzugefuegtVon: $anzeige->hinzugefuegtVon,
        );
    }

    /**
     * Ob jede Anzeige der Seite vor der Grenze erstellt wurde. Eine ohne lesbares `created_at` gilt als nicht älter.
     *
     * @param list<array<mixed>> $seite
     */
    private static function alleAelterAls(array $seite, \DateTimeImmutable $grenze): bool
    {
        foreach ($seite as $eintrag) {
            $erstellt = ArbeitnowNormalisierung::erstelltAm($eintrag);
            if (null === $erstellt || $erstellt >= $grenze) {
                return false;
            }
        }

        return true;
    }
}
