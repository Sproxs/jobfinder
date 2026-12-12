<?php

declare(strict_types=1);

namespace App\Service\StelleHinzufuegen;

use App\Entity\Anzeige;
use App\Entity\Jobsuchender;
use App\Entity\Sichtung;
use App\Message\StellenSichten;
use App\Service\Geocoding\Geocoder;
use App\Service\Sichtung\ManuellAufnehmen;
use App\Service\Sichtung\Sichten;
use App\Service\Zuordnung\NormalisierteAnzeige;
use App\Service\Zuordnung\NormalisierterOrt;
use App\Service\Zuordnung\Zuordnung;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Bestätigen auf der Seite „Stelle hinzufügen“ (Konzept § 4.3 „Manuell“, F8): Aus den Angaben wird eine Anzeige mit
 * Quelle „manuell“, die wie jede andere zugeordnet wird (§ 4.4, Fingerprint Firma + Titel). Gibt es die Stelle schon,
 * z. B. aus der BA, hängt die Anzeige dort an; sonst entsteht eine neue Stelle. Die Orte werden geocodiert.
 *
 * Danach wird die Stelle für den Jobsuchenden gesichtet und seine Sichtung dauerhaft Treffer bei „Neu“, wie bei
 * „trotzdem aufnehmen“; ein neuer Treffer geht zum Bewerten an den Worker (Konzept § 3). Für alle anderen
 * Jobsuchenden gilt das Sichten nach dem Zuordnen wie bei jeder Zuordnung (Message StellenSichten).
 *
 * Die Anzeige ist privat (ADR 0007, E6): Sie gehört dem Jobsuchenden („hinzugefügt von“), nur er sieht sie und ihre
 * Angaben. Andere sichten die Stelle nur, wenn sie eine aktive Anzeige einer anderen Quelle hat (Sichten).
 *
 * Eine manuelle Anzeige verschwindet nie von selbst: Kein Abgleich kennt die Quelle „manuell“.
 */
final readonly class StelleHinzufuegen
{
    /** Kennung der Quelle für Anzeigen, die der Jobsuchende selbst erfasst (Glossar „Quelle“) */
    public const string QUELLE = Anzeige::QUELLE_MANUELL;

    public function __construct(
        private Geocoder $geocoder,
        private Zuordnung $zuordnung,
        private Sichten $sichten,
        private ManuellAufnehmen $manuellAufnehmen,
        private MessageBusInterface $bus,
    ) {
    }

    /**
     * @return Sichtung die Sichtung des Jobsuchenden zur Stelle, jetzt ein Treffer
     */
    public function hinzufuegen(Jobsuchender $jobsuchender, StellenAngaben $angaben): Sichtung
    {
        $url = null === $angaben->url ? '' : trim($angaben->url);
        $beschreibung = trim($angaben->beschreibung);

        $ergebnis = $this->zuordnung->zuordnen(new NormalisierteAnzeige(
            quelle: self::QUELLE,
            // Jede bestätigte Stelle ist eine eigene Anzeige; eine ID bei der Quelle gibt es nicht.
            externeId: bin2hex(random_bytes(16)),
            firma: trim($angaben->firma),
            titel: trim($angaben->titel),
            orte: array_map($this->ort(...), $angaben->orte),
            url: '' === $url ? null : $url,
            rohdaten: [
                'firma' => trim($angaben->firma),
                'titel' => trim($angaben->titel),
                'orte' => $angaben->orte,
                'beschreibung' => $beschreibung,
                'url' => '' === $url ? null : $url,
            ],
            beschreibung: '' === $beschreibung ? null : $beschreibung,
            hinzugefuegtVon: $jobsuchender,
        ));
        $stelle = $ergebnis->stelle();

        $sichtung = $this->sichten->stelleSichtenFuer($jobsuchender, $stelle);
        $this->manuellAufnehmen->aufnehmen($sichtung);

        if ($ergebnis->stelleGeaendert) {
            $this->bus->dispatch(new StellenSichten([$stelle->getId() ?? throw new \LogicException('Die Stelle ist gespeichert.')]));
        }

        return $sichtung;
    }

    /**
     * „82377 Penzberg“ wird zu PLZ und Label, damit der Ort mit demselben Ort aus einer anderen Quelle übereinstimmt;
     * geocodiert wird die ganze Angabe. Ohne Treffer bleibt der Ort ohne Koordinaten.
     */
    private function ort(string $angabe): NormalisierterOrt
    {
        $angabe = trim((string) preg_replace('/\s+/u', ' ', $angabe));
        $plz = null;
        $label = $angabe;
        if (1 === preg_match('/^(\d{5}) (.+)$/u', $angabe, $teile)) {
            $plz = $teile[1];
            $label = $teile[2];
        }

        $geocodierung = $this->geocoder->geocode($angabe);

        return new NormalisierterOrt($label, $plz, $geocodierung->lat, $geocodierung->lon);
    }
}
