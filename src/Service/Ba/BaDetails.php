<?php

declare(strict_types=1);

namespace App\Service\Ba;

use App\Repository\AnzeigeRepository;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * Holt für neue BA-Anzeigen die Details und normalisiert alle Anzeigen eines Suchergebnisses
 * (Konzept § 3 Schritt 1–2, § 4.3).
 *
 * Details gibt es nur für Anzeigen, deren Referenznummer noch nicht als Anzeige der Quelle `ba`
 * gespeichert ist; bekannte Anzeigen werden nur aus der Suche normalisiert. Die Abrufe laufen über
 * BaJobsuche und sind dort gedrosselt (BA_ABSTAND_SEKUNDEN, wie die Suche).
 *
 * Liefern die Details einen Fehler (z. B. 404, weil die Anzeige nicht mehr existiert), wird die
 * Anzeige übersprungen und gezählt; der Rest läuft weiter.
 */
final readonly class BaDetails
{
    public function __construct(
        private BaJobsuche $jobsuche,
        private BaNormalisierung $normalisierung,
        private AnzeigeRepository $anzeigen,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * @param list<array<mixed>> $eintraege Einträge aus `ergebnisliste` der Suche (BaSuchergebnis::$anzeigen)
     */
    public function holen(array $eintraege): BaDetailergebnis
    {
        $gruende = [];
        $nachNummer = [];
        foreach ($eintraege as $eintrag) {
            $nummer = $eintrag['referenznummer'] ?? null;
            if (!\is_string($nummer) || '' === trim($nummer)) {
                $gruende[] = 'Anzeige ohne Referenznummer';
                continue;
            }
            // Verschieben sich Anzeigen beim Blättern, kann eine doppelt kommen; die erste zählt.
            $nachNummer[$nummer] ??= $eintrag;
        }

        $bekannteNummern = array_flip($this->anzeigen->vorhandeneExterneIds(BaNormalisierung::QUELLE, array_map(strval(...), array_keys($nachNummer))));

        $anzeigen = [];
        $detailsGeholt = 0;
        $bekannt = 0;
        foreach ($nachNummer as $nummer => $eintrag) {
            $nummer = (string) $nummer;
            $istBekannt = isset($bekannteNummern[$nummer]);
            $details = null;
            if (!$istBekannt) {
                $details = $this->details($nummer);
                if (\is_string($details)) {
                    $gruende[] = $nummer.': '.$details;
                    continue;
                }
            }

            try {
                $anzeigen[] = $this->normalisierung->normalisieren($eintrag, $details);
            } catch (UnbrauchbareBaAnzeige $e) {
                $gruende[] = $e->getMessage();
                continue;
            }
            if ($istBekannt) {
                ++$bekannt;
            } else {
                ++$detailsGeholt;
            }
        }

        foreach ($gruende as $grund) {
            $this->logger->info('BA-Anzeige übersprungen: {grund}', ['grund' => $grund]);
        }

        return new BaDetailergebnis($anzeigen, $detailsGeholt, $bekannt, \count($gruende), $gruende);
    }

    /**
     * @return array<mixed>|string die Details oder ein Fehlertext
     */
    private function details(string $referenznummer): array|string
    {
        try {
            $antwort = $this->jobsuche->details($referenznummer);
        } catch (TransportExceptionInterface $e) {
            return \sprintf('Details nicht abrufbar (%s)', $e->getMessage());
        }

        if (200 !== $antwort->status) {
            return \sprintf('Details HTTP %d', $antwort->status).self::fehlercode($antwort);
        }

        try {
            $details = json_decode($antwort->inhalt, true, flags: \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return 'Details sind kein gültiges JSON';
        }
        if (!\is_array($details) || array_is_list($details)) {
            return 'Details sind keine Anzeige';
        }

        return $details;
    }

    /**
     * Fehlercode einer JSON-Fehlerantwort der BA, z. B. „ (STELLENANGEBOT_NICHT_GEFUNDEN)“.
     */
    private static function fehlercode(BaAntwort $antwort): string
    {
        if (!$antwort->istJson()) {
            return '';
        }
        $daten = json_decode($antwort->inhalt, true);
        $meldungen = \is_array($daten) ? ($daten['messages'] ?? null) : null;
        $meldung = \is_array($meldungen) ? ($meldungen[0] ?? null) : null;
        $code = \is_array($meldung) ? ($meldung['code'] ?? null) : null;

        return \is_string($code) ? ' ('.$code.')' : '';
    }
}
